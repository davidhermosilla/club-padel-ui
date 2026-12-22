"""Offline browser contract test. No network, real bookings, payments or email."""
import argparse
import json
from pathlib import Path
from urllib.parse import urlparse, parse_qs

from playwright.sync_api import sync_playwright


class Fixture:
    def __init__(self, mode, root, jquery):
        self.mode = mode
        self.root = root
        self.jquery = jquery
        self.user = {"socio": "socio-fixture", "entrenador": "entrenador-fixture",
                     "admin": "admin-fixture"}.get(mode, "")
        self.calls = []
        self.errors = []
        self.agenda = [
            {"reservaId": 10, "pistaId": 1, "pistaNombre": "Pista 1", "userName": self.user or "socio-fixture",
             "slotTime": "09:00 - 10:30", "horaInicio": "09:00", "concepto": "", "creadaPorRol": "socio propietario"},
            {"reservaId": 11, "pistaId": 1, "pistaNombre": "Pista 1", "userName": "otro-fixture",
             "slotTime": "10:30 - 12:00", "horaInicio": "10:30", "concepto": "", "creadaPorRol": "socio propietario"},
        ]
        self.next_id = 20

    def send(self, route, data, status=200):
        route.fulfill(status=status, content_type="application/json", body=json.dumps(data))

    def route(self, route):
        req = route.request
        u = urlparse(req.url)
        if u.hostname == "ajax.googleapis.com" and u.path.endswith("jquery.min.js"):
            route.fulfill(content_type="application/javascript", body=self.jquery.read_bytes())
            return
        if u.hostname != "fixture.invalid":
            route.abort(); return
        if u.path in ("/reservas", "/cierre"):
            page = "reservas.html" if u.path == "/reservas" else "cerrar-liberar-pistas.html"
            html = (self.root / "public" / page).read_text()
            config = {"booking":"https://fixture.invalid/wp-json/club-padel/v1/booking",
                      "session":"https://fixture.invalid/wp-admin/admin-ajax.php"}
            injection = "<script>window.clubPadelApiConfig="+json.dumps(config)+";</script><script src='/club-api.js'></script>"
            if "</head>" in html: html=html.replace("</head>",injection+"</head>",1)
            else: html=injection+html
            route.fulfill(content_type="text/html; charset=utf-8",body=html); return
        if u.path == "/club-api.js":
            route.fulfill(content_type="application/javascript",body=(self.root/"plugins/club-padel-plugin/club-api.js").read_bytes());return
        if u.path == "/wp-admin/admin-ajax.php":
            self.calls.append(("session",req.method,{},None))
            self.send(route,{"success":bool(self.user),"data":{"nonce":"fixture-nonce"}},200 if self.user else 401);return
        if not u.path.startswith("/wp-json/club-padel/v1/booking/"):
            route.abort();return
        op=u.path.rsplit("/",1)[1]
        q=parse_qs(u.query)
        body=req.post_data_json if req.method in ("POST","PUT") else None
        self.calls.append((op,req.method,q,body))
        assert not req.headers.get("authorization"),"Browser must never send an API credential"
        if op not in ("pistas","dias","agenda"):
            if not self.user or req.headers.get("x-wp-nonce")!="fixture-nonce":self.send(route,{"message":"Denied"},403);return
        if op=="contexto":
            self.send(route,{"username":self.user,"userId":1,
                "rolName":"entrenador" if self.mode=="entrenador" else "socio propietario",
                "canManageReservations":self.mode=="admin","canBulkReservations":self.mode in ("admin","entrenador"),
                "isTrainer":self.mode=="entrenador"});return
        if op.startswith("pistas"):
            courts=[{"id":1,"nombre":"Pista 1","ubicacion":"INTERNA","orden":1}]
            if op=="pistas-admin":courts.append({"id":2,"nombre":"BAR","ubicacion":"INTERNA","orden":2})
            self.send(route,courts);return
        if op=="dias":self.send(route,[{"fecha":"21/12/2099"}]);return
        if op.startswith("agenda"):self.send(route,self.agenda);return
        if op=="usuarios":self.send(route,[{"userId":1,"username":self.user},{"userId":2,"username":"otro-fixture"}]);return
        if op in ("crear","cerrar"):
            assert self.mode=="admin" or body["username"]==self.user,"Foreign booking identity"
            rid=self.next_id;self.next_id+=1
            r={"reservaId":rid,"id":rid,"pistaId":int(body["pistaId"]),"pistaNombre":"Pista 1","userName":body["username"],
                "slotTime":body["horaInicio"]+" - "+body["horaFin"],"horaInicio":body["horaInicio"],
                "horaFin":body["horaFin"],"concepto":body.get("concepto",""),"creadaPorRol":"socio propietario",
                "notification_sent":True}
            self.agenda.append(r);self.send(route,r);return
        if op=="detalle":
            r=next((x for x in self.agenda if x["reservaId"]==int(q["id"][0])),None)
            self.send(route,r or {},200 if r else 404);return
        if op in ("cancelar","liberar"):
            rid=int(q["id"][0])
            r=next((x for x in self.agenda if x["reservaId"]==rid),None)
            if not r or (self.mode!="admin" and r["userName"]!=self.user):self.send(route,{"message":"Forbidden"},403);return
            self.agenda=[x for x in self.agenda if x["reservaId"]!=rid]
            self.send(route,{"ok":True,"notification_sent":True});return
        if op in ("pagos","gastos"):self.send(route,{op:[]});return
        if op in ("pago-crear","gasto-crear","pago-eliminar","gasto-eliminar"):self.send(route,{"ok":True});return
        raise AssertionError("Unexpected local fixture request: "+op)


def slot(page,time):
    return page.locator(f'[data-pista="1"][data-time="{time}"]')


def test_mode(browser,mode,root,jquery):
    fixture=Fixture(mode,root,jquery)
    context=browser.new_context(timezone_id="Europe/Madrid")
    context.route("**/*",fixture.route)
    page=context.new_page()
    page.on("pageerror",lambda error:fixture.errors.append(str(error)))
    page.on("dialog",lambda dialog:dialog.accept())  # Test-only confirmations; all routes mocked.
    page.goto("https://fixture.invalid/reservas")
    page.locator('#schedule-container [data-pista]').first.wait_for(timeout=10000)
    page.locator("#reservation-date").fill("2099-12-21")
    slot(page,"12:00 - 13:30").wait_for(timeout=10000)
    if mode=="guest":
        slot(page,"12:00 - 13:30").click(force=True)
        assert not any(c[0] in ("crear","cancelar") for c in fixture.calls)
    elif mode=="admin":
        slot(page,"12:00 - 13:30").click()
        page.locator("#modal-reserva-admin").wait_for()
        assert page.locator("#user-select-modal").input_value()==fixture.user
        page.locator("#user-select-modal").fill("otro-fixture")
        page.locator("#confirmar-reserva-admin").click()
        page.wait_for_function("document.querySelector('[data-pista=\"1\"][data-time=\"12:00 - 13:30\"]').dataset.estado==='Reservada'")
        assert any(c[0]=="crear" and c[3]["username"]=="otro-fixture" for c in fixture.calls)
        page.locator("#payment-total").wait_for()
        page.wait_for_function("document.querySelector('#payment-total').textContent.includes('0')")
        with page.expect_response(lambda res: urlparse(res.url).path.endswith("/booking/pago-crear")):
            page.locator("#socio-propietario-contado-btn").click()
        assert any(c[0]=="pago-crear" and c[3]["metodoPago"]=="CONTADO" for c in fixture.calls)
    else:
        slot(page,"12:00 - 13:30").click()
        page.wait_for_function("document.querySelector('[data-pista=\"1\"][data-time=\"12:00 - 13:30\"]').dataset.estado==='Reservada'")
        assert any(c[0]=="crear" and c[3]["username"]==fixture.user for c in fixture.calls)
        before=len([c for c in fixture.calls if c[0]=="cancelar"])
        slot(page,"10:30 - 12:00").click()
        assert len([c for c in fixture.calls if c[0]=="cancelar"])==before
        slot(page,"09:00 - 10:30").click()
        page.wait_for_function("document.querySelector('[data-pista=\"1\"][data-time=\"09:00 - 10:30\"]').dataset.estado==='Disponible'")
        assert any(c[0]=="cancelar" and c[2].get("id")==["10"] for c in fixture.calls)
    assert not fixture.errors,fixture.errors
    context.close()
    print("PASS offline reservation UI:",mode)


def test_bulk_trainer(browser,root,jquery):
    fixture=Fixture("entrenador",root,jquery)
    context=browser.new_context(timezone_id="Europe/Madrid")
    context.route("**/*",fixture.route)
    page=context.new_page()
    page.on("pageerror",lambda error:fixture.errors.append(str(error)))
    page.on("dialog",lambda dialog:dialog.accept())
    page.goto("https://fixture.invalid/cierre")
    page.locator("#pistas-grid input").first.wait_for(timeout=10000)
    page.locator("#fecha").fill("2099-12-21")
    page.locator('input[name="accion"][value="liberar"]').check()
    page.locator('#slots-grid input[data-slot="09:00 - 10:30"]').check(timeout=10000)
    page.locator('#slots-grid input[data-slot="10:30 - 12:00"]').check()
    page.locator("#btn-ejecutar").click()
    page.locator("#summary").wait_for(timeout=10000)
    assert [c[2].get("id") for c in fixture.calls if c[0]=="liberar"]==[["10"]]
    assert not fixture.errors,fixture.errors
    context.close()
    print("PASS offline bulk release: trainer cannot release another member's slot")


if __name__=="__main__":
    parser=argparse.ArgumentParser()
    parser.add_argument("--root",type=Path,required=True)
    parser.add_argument("--jquery",type=Path,required=True)
    parser.add_argument("--chromium",default=None)
    args=parser.parse_args()
    with sync_playwright() as pw:
        browser=pw.chromium.launch(headless=True,args=["--no-sandbox"],**({"executable_path":args.chromium} if args.chromium else {}))
        for mode in ("guest","socio","admin","entrenador"):test_mode(browser,mode,args.root,args.jquery)
        test_bulk_trainer(browser,args.root,args.jquery)
        browser.close()
