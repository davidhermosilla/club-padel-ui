/* Shared same-origin client. No Spring URL, credentials or JWT. */
(function () {
  'use strict';
  const cfg = window.clubPadelApiConfig;
  if (!cfg || window.ClubPadelApi) return;
  const routes = cfg.routes || {};
  let noncePromise = null;
  function localUrl(url) {
    const u = new URL(url, location.href);
    if (u.origin !== location.origin) throw new Error('Invalid API origin');
    return u;
  }
  async function getNonce() {
    if (!noncePromise) {
      noncePromise = (async () => {
        const u = localUrl(cfg.session);
        u.searchParams.set('action','cp_api_session');
        const res = await fetch(u,{credentials:'same-origin',cache:'no-store'});
        if(!res.ok) throw new Error('WordPress session unavailable');
        const j=await res.json();
        if(!j.success||typeof j.data?.nonce!=='string')throw new Error('WordPress session unavailable');
        return j.data.nonce;
      })().catch(e=>{noncePromise=null;throw e;});
    }
    return noncePromise;
  }
  async function response(operation,params={},options={}) {
    if(!Object.prototype.hasOwnProperty.call(routes,operation))throw new Error('Unknown club API operation');
    const u=localUrl(routes[operation]);
    // The operation registry in WordPress is the trust boundary; only declared query parameters are forwarded.
    if(operation==='resultados'||operation==='clasificacion') {
      if(!/^\d+$/.test(String(params.liga_id))||Number(params.liga_id)<=0)throw new Error('Invalid league id');
      u.searchParams.set('liga_id',String(params.liga_id));
    }
    if(operation==='buscar-reserva'||operation==='informe-fechas') {
      if(!/^\d{2}\/\d{2}\/\d{4}$/.test(String(params.fecha)))throw new Error('Invalid date');
      u.searchParams.set('fecha',String(params.fecha));
    }
    const secure=['mis-reservas','buscar-reserva','informe-fechas'].includes(operation);
    const send=async()=>fetch(u,{method:'GET',credentials:'same-origin',cache:'no-store',signal:options.signal,
      headers:secure?{'X-WP-Nonce':await getNonce()}:{}}); 
    let res=await send();
    if(secure&&res.status===403){noncePromise=null;res=await send();}
    return res;
  }
  async function get(operation,params={},options={}) {
    const res=await response(operation,params,options);
    if(!res.ok){const e=new Error('No se pudieron cargar los datos de la API');e.status=res.status;throw e;}
    return res.json();
  }
  function ajax(operation,options={}) {
    const p=get(operation,options.params||{}).then(data=>{if(options.success)options.success(data);return data;});
    // Legacy jQuery-style callbacks, but still explicit named operations and GET only.
    return p.catch(e=>{if(options.error)options.error(e);else console.error(e.message);});
  }
  function managementAction(path, method) {
    const u = new URL(path, location.origin);
    if(u.origin!==location.origin)throw new Error('Invalid management origin');
    const p=u.pathname.replace(/\/$/,'');
    const verb=String(method||'GET').toUpperCase();
    const id=/^\d+$/;
    let m,op,params={};
    const roots={'/ligas':['ligas-listar','liga-crear','liga-editar','liga-eliminar'],
      '/divisiones':['divisiones-listar','division-crear','division-editar','division-eliminar'],
      '/jugadores':['jugadores-listar','jugador-crear','jugador-editar','jugador-eliminar'],
      '/parejas':['parejas-listar','pareja-crear','pareja-editar','pareja-eliminar'],
      '/pistas':['pistas-listar','pista-crear','pista-editar','pista-eliminar'],
      '/dias-extraordinarios':['dias-listar','dia-crear','dia-editar','dia-eliminar'],
      '/usuarios':['usuarios-listar','usuario-crear','usuario-editar','usuario-eliminar'],
      '/roles':['roles-listar','rol-crear',null,'rol-eliminar']};
    if(Object.prototype.hasOwnProperty.call(roots,p)) {
      if(verb==='GET')op=roots[p][0];else if(verb==='POST')op=roots[p][1];
    } else if((m=p.match(/^\/(ligas|divisiones|jugadores|parejas|pistas|dias-extraordinarios|usuarios|roles)\/(\d+)$/))) {
      const root=roots['/'+m[1]];params.id=m[2];if(verb==='PUT')op=root[2];else if(verb==='DELETE')op=root[3];
    } else if(p==='/usuarios/buscar-por-roles'&&verb==='GET'&&u.searchParams.get('roles')){
      op='cuotas-listar';params.roles=u.searchParams.get('roles');
    } else if((m=p.match(/^\/usuarios\/(\d+)\/cuotas$/))&&verb==='PUT'){
      op='cuota-pagar';params.user_id=m[1];
    } else if((m=p.match(/^\/usuarios\/(\d+)\/cuotas\/(\d+)$/))&&verb==='DELETE'){
      op='cuota-eliminar';params.user_id=m[1];params.cuota_id=m[2];
    } else if(p==='/clasificaciones'&&verb==='GET'&&id.test(u.searchParams.get('ligaId')||'')) {
      op='clasificacion-listar';params.liga_id=u.searchParams.get('ligaId');
    } else if((m=p.match(/^\/clasificaciones\/(\d+)$/))&&verb==='PUT') {
      op='clasificacion-editar';params.id=m[1];
    } else if((m=p.match(/^\/ligas\/(\d+)\/parejas\/(\d+)$/))&&verb==='DELETE'){
      op='liga-pareja-eliminar';params.liga_id=m[1];params.pareja_id=m[2];
    } else if((m=p.match(/^\/resultados\/liga\/(\d+)$/))&&verb==='GET'){
      op='resultados-listar';params.liga_id=m[1];
    } else if((m=p.match(/^\/resultados\/(\d+)$/))&&verb==='DELETE'){
      op='resultado-eliminar';params.id=m[1];
    }
    if(!op)throw new Error('Operación de gestión no permitida');
    return {op,params,verb};
  }
  async function manageResponse(options) {
    const {op,params,verb}=managementAction(options.url,options.type||options.method||'GET');
    const root=localUrl(cfg.management);
    // REST permalink may use a query parameter (plain permalinks).
    if(root.searchParams.has('rest_route'))root.searchParams.set('rest_route',root.searchParams.get('rest_route').replace(/\/$/,'')+'/'+op);
    else root.pathname=root.pathname.replace(/\/$/,'')+'/'+op;
    Object.entries(params).forEach(([k,v])=>root.searchParams.set(k,v));
    let body;
    if(verb==='PUT'||verb==='POST')body=typeof options.data==='string'?JSON.stringify(JSON.parse(options.data)):JSON.stringify(options.data||{});
    const send=async()=>fetch(root,{method:verb,credentials:'same-origin',cache:'no-store',headers:{'X-WP-Nonce':await getNonce(),...(body?{'Content-Type':'application/json'}:{})},...(body?{body}:{})});
    let res=await send();
    // Refresh WordPress nonce only for reads. Never replay a mutation automatically.
    if(verb==='GET'&&res.status===403){noncePromise=null;res=await send();}
    let data=null;try{data=await res.json();}catch(_){}
    if(!res.ok){const e=new Error(data?.message||'No se pudo completar la operación');e.status=res.status;e.responseJSON=data;throw e;}
    return data;
  }
  function manageAjax(jq,options) {
    const d=jq.Deferred();
    manageResponse(options).then(data=>{
      if(options.success)options.success(data,'success');
      d.resolve(data,'success');
    }).catch(e=>{
      const xhr={status:e.status||0,statusText:e.message,responseText:e.responseJSON?.message||e.message,responseJSON:e.responseJSON};
      if(options.error)options.error(xhr,'error',e.message);
      d.reject(xhr,'error',e.message);
    });
    return d.promise();
  }
  const bookingOps = {
    pistas:['GET',false], dias:['GET',false], agenda:['GET',false],
    contexto:['GET',true], 'pistas-admin':['GET',true], 'agenda-admin':['GET',true], usuarios:['GET',true], detalle:['GET',true],
    crear:['POST',true], cerrar:['POST',true], cancelar:['DELETE',true], liberar:['DELETE',true],
    pagos:['GET',true], gastos:['GET',true], 'pago-crear':['PUT',true], 'gasto-crear':['PUT',true],
    'pago-eliminar':['DELETE',true], 'gasto-eliminar':['DELETE',true]
  };
  async function booking(operation,params={},body) {
    if(!Object.prototype.hasOwnProperty.call(bookingOps,operation)||!cfg.booking)throw new Error('Operación de reserva no permitida');
    const [verb,secure]=bookingOps[operation];
    const u=localUrl(cfg.booking);
    if(u.searchParams.has('rest_route'))u.searchParams.set('rest_route',u.searchParams.get('rest_route').replace(/\/$/,'')+'/'+operation);
    else u.pathname=u.pathname.replace(/\/$/,'')+'/'+operation;
    if(['agenda','agenda-admin'].includes(operation)){
      if(!/^\d{2}\/\d{2}\/\d{4}$/.test(String(params.fecha)))throw new Error('Fecha inválida');
      u.searchParams.set('fecha',params.fecha);
    }
    if(['detalle','cancelar','liberar','pagos','gastos','pago-crear','gasto-crear','pago-eliminar','gasto-eliminar'].includes(operation)){
      if(!/^\d+$/.test(String(params.id))||Number(params.id)<=0)throw new Error('Reserva inválida');
      u.searchParams.set('id',String(params.id));
    }
    if(['pago-eliminar','gasto-eliminar'].includes(operation)){
      if(!/^\d+$/.test(String(params.payment_id))||Number(params.payment_id)<=0)throw new Error('Registro inválido');
      u.searchParams.set('payment_id',String(params.payment_id));
    }
    const write=verb==='POST'||verb==='PUT';
    const payload=write?(typeof body==='string'?JSON.stringify(JSON.parse(body)):JSON.stringify(body||{})):undefined;
    const send=async()=>fetch(u,{method:verb,credentials:'same-origin',cache:'no-store',
      headers:{...(secure?{'X-WP-Nonce':await getNonce()}:{}),...(write?{'Content-Type':'application/json'}:{})},...(write?{body:payload}:{})});
    let res=await send();
    if(secure&&verb==='GET'&&res.status===403){noncePromise=null;res=await send();}
    let data=null;try{data=await res.json();}catch(_){}
    if(!res.ok){const e=new Error(data?.message||'No se pudo completar la operación de reserva');e.status=res.status;e.responseJSON=data;throw e;}
    return data;
  }
  function bookingAjax(jq,options){
    const d=jq.Deferred();
    booking(options.operation,options.params||{},options.data).then(data=>{
      if(options.success)options.success(data,'success');
      d.resolve(data,'success');
    }).catch(e=>{
      const xhr={status:e.status||0,statusText:e.message,responseText:e.responseJSON?.message||e.message,responseJSON:e.responseJSON||{message:e.message}};
      if(options.error)options.error(xhr,'error',e.message);
      d.reject(xhr,'error',e.message);
    });
    return d.promise();
  }
  const classOps={lista:'GET',usuarios:'GET',crear:'POST',apuntar:'PUT',baja:'DELETE',cancelar:'DELETE',pagos:'GET',pagar:'PUT',pendiente:'PUT'};
  async function classes(operation,params={},body){
    if(!Object.prototype.hasOwnProperty.call(classOps,operation)||!cfg.classes)throw new Error('Operación de clase no permitida');
    const verb=classOps[operation];const u=localUrl(cfg.classes);
    if(u.searchParams.has('rest_route'))u.searchParams.set('rest_route',u.searchParams.get('rest_route').replace(/\/$/,'')+'/'+operation);
    else u.pathname=u.pathname.replace(/\/$/,'')+'/'+operation;
    if(['apuntar','baja','cancelar','pagar','pendiente'].includes(operation)){
      if(!/^\d+$/.test(String(params.id))||Number(params.id)<=0)throw new Error('Clase inválida');
      u.searchParams.set('id',String(params.id));
    }
    if(['apuntar','baja','pagar','pendiente'].includes(operation)){
      if(!/^\d+$/.test(String(params.jugador_id))||Number(params.jugador_id)<=0)throw new Error('Jugador inválido');
      u.searchParams.set('jugador_id',String(params.jugador_id));
    }
    if(operation==='pagar'){
      if(!['CONTADO','TARJETA'].includes(params.modalidad))throw new Error('Modalidad inválida');
      u.searchParams.set('modalidad',params.modalidad);
    }
    const payload=operation==='crear'?(typeof body==='string'?JSON.stringify(JSON.parse(body)):JSON.stringify(body||{})):undefined;
    const send=async()=>fetch(u,{method:verb,credentials:'same-origin',cache:'no-store',headers:{'X-WP-Nonce':await getNonce(),...(payload?{'Content-Type':'application/json'}:{})},...(payload?{body:payload}:{})});
    let res=await send();
    if(verb==='GET'&&res.status===403){noncePromise=null;res=await send();}
    let data=null;try{data=await res.json();}catch(_){}
    if(!res.ok){const e=new Error(data?.message||'No se pudo completar la operación de clase');e.status=res.status;throw e;}
    return data;
  }
  const leagueOps={contexto:['GET',true],'sin-pareja':['GET',false],'sin-pareja-admin':['GET',true],
    'sin-pareja-crear':['POST',false],'sin-pareja-editar':['PUT',true],'sin-pareja-eliminar':['DELETE',true],
    master:['GET',false],'master-admin':['GET',true],'master-crear':['POST',false],'master-editar':['PUT',true],
    'master-eliminar':['DELETE',true],'parejas-partido':['GET',false],'resultado-crear':['POST',false]};
  async function league(operation,params={},body){
    if(!Object.prototype.hasOwnProperty.call(leagueOps,operation)||!cfg.league)throw new Error('Operación de liga no permitida');
    const [verb,secure]=leagueOps[operation];const u=localUrl(cfg.league);
    if(u.searchParams.has('rest_route'))u.searchParams.set('rest_route',u.searchParams.get('rest_route').replace(/\/$/,'')+'/'+operation);
    else u.pathname=u.pathname.replace(/\/$/,'')+'/'+operation;
    if(['sin-pareja-editar','sin-pareja-eliminar','master-editar','master-eliminar'].includes(operation)){
      if(!/^\d+$/.test(String(params.id))||Number(params.id)<=0)throw new Error('Inscripción inválida');
      u.searchParams.set('id',String(params.id));
    }
    if(operation==='parejas-partido'){
      for(const key of ['liga_id','division_id']){
        if(!/^\d+$/.test(String(params[key]))||Number(params[key])<=0)throw new Error('Liga o división inválida');
        u.searchParams.set(key,String(params[key]));
      }
    }
    const write=verb==='POST'||verb==='PUT';
    const payload=write?(typeof body==='string'?JSON.stringify(JSON.parse(body)):JSON.stringify(body||{})):undefined;
    const send=async()=>fetch(u,{method:verb,credentials:'same-origin',cache:'no-store',
      headers:{...(secure?{'X-WP-Nonce':await getNonce()}:{}),...(write?{'Content-Type':'application/json'}:{})},...(write?{body:payload}:{})});
    let res=await send();
    if(secure&&verb==='GET'&&res.status===403){noncePromise=null;res=await send();}
    let data=null;try{data=await res.json();}catch(_){}
    if(!res.ok){const e=new Error(data?.message||'No se pudo completar la operación de liga');e.status=res.status;throw e;}
    return data;
  }
  function escapeHtml(value) {
    return String(value??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  }
  window.ClubPadelApi=Object.freeze({get,response,ajax,escapeHtml,manageAjax,booking,bookingAjax,classes,league});
})();
