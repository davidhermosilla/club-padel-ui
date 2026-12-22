const assert=require('node:assert/strict'),vm=require('node:vm'),fs=require('node:fs');
const origin='https://club.example.invalid';const calls=[];let failOnce=true,nonceNum=0;
const config={routes:{ligas:origin+'/ligas',resultados:origin+'/resultados',clasificacion:origin+'/clasificacion','mis-reservas':origin+'/mis-reservas','buscar-reserva':origin+'/buscar-reserva','informe-fechas':origin+'/informe-fechas',bad:'https://other.invalid/private'},session:origin+'/wp-admin/admin-ajax.php',management:origin+'/gestion'};
const context={window:{clubPadelApiConfig:config},location:{href:origin+'/',origin},URL,console,fetch:async(url,opts)=>{
 const u=new URL(String(url));calls.push({url:u.href,opts});
 if(u.pathname.endsWith('admin-ajax.php'))return {ok:true,json:async()=>({success:true,data:{nonce:'fixture-'+(++nonceNum)}})};
 if(u.pathname==='/gestion/resultado-eliminar')return {ok:false,status:401,json:async()=>({message:'fixture denied'})};
 if(u.pathname==='/mis-reservas'&&failOnce){failOnce=false;return {ok:false,status:403,json:async()=>({})};}
 return {ok:true,status:200,json:async()=>[{id:1}]};
}};
vm.createContext(context);vm.runInContext(fs.readFileSync(__dirname+'/../club-api.js','utf8'),context);
const api=context.window.ClubPadelApi;
(async()=>{
 assert.equal((await api.get('ligas'))[0].id,1);assert.deepEqual(Object.keys(calls[0].opts.headers),[]);
 await api.get('resultados',{liga_id:15});assert.ok(calls[1].url.endsWith('liga_id=15'));
 await assert.rejects(api.get('clasificacion',{liga_id:'7&admin=1'}));
 await assert.rejects(api.get('unknown'));
 await assert.rejects(api.get('bad'));
 await api.get('mis-reservas',{username:'other'});const personal=calls.filter(x=>x.url.endsWith('/mis-reservas'));
 assert.equal(personal.length,2);assert.equal(personal[0].opts.headers['X-WP-Nonce'],'fixture-1');assert.equal(personal[1].opts.headers['X-WP-Nonce'],'fixture-2');
 assert.equal(calls.filter(x=>x.url.includes('admin-ajax.php')).length,2);
 assert.ok(calls.every(x=>x.opts.method===undefined||x.opts.method==='GET'));
 assert.ok(calls.every(x=>!Object.keys(x.opts.headers||{}).some(k=>k.toLowerCase()==='authorization')));
 await api.get('buscar-reserva',{fecha:'22/12/2026'}); assert.ok(calls[calls.length-1].url.includes('fecha=22%2F12%2F2026')); assert.equal(calls[calls.length-1].opts.headers['X-WP-Nonce'],'fixture-2'); await assert.rejects(api.get('informe-fechas',{fecha:'wrong'})); let value;await api.ajax('ligas',{success:r=>value=r[0].id});assert.equal(value,1);
 const jq={Deferred:()=>{let resolve,reject;const p=new Promise((a,b)=>{resolve=a;reject=b});return {resolve,reject,promise:()=>p}}};
let n=calls.length;await api.manageAjax(jq,{url:'/ligas',type:'GET'});assert.equal(calls[calls.length-1].url,origin+'/gestion/ligas-listar');
await api.manageAjax(jq,{url:'/parejas/7',type:'PUT',data:JSON.stringify({divisionId:1,jugador1Id:2,jugador2Id:3})});let last=calls[calls.length-1];assert.equal(last.url,origin+'/gestion/pareja-editar?id=7');assert.equal(last.opts.method,'PUT');assert.equal(JSON.parse(last.opts.body).jugador2Id,3);
await api.manageAjax(jq,{url:'/clasificaciones?ligaId=15'});assert.ok(calls[calls.length-1].url.endsWith('clasificacion-listar?liga_id=15'));
await api.manageAjax(jq,{url:'/ligas/1/parejas/2',type:'DELETE'});assert.ok(calls[calls.length-1].url.endsWith('liga-pareja-eliminar?liga_id=1&pareja_id=2'));
n=calls.length;await assert.rejects(api.manageAjax(jq,{url:'/resultados/20',type:'DELETE'}),e=>e.status===401);assert.equal(calls.length,n+1,'No automatic replay of DELETE');
await api.manageAjax(jq,{url:'/pistas/5',type:'PUT',data:{nombre:'Pista 5',ubicacion:'INTERNA',orden:5}});assert.ok(calls[calls.length-1].url.endsWith('pista-editar?id=5'));
await api.manageAjax(jq,{url:'/usuarios/buscar-por-roles?roles=socio%20propietario'});assert.ok(calls[calls.length-1].url.endsWith('cuotas-listar?roles=socio+propietario'));
await api.manageAjax(jq,{url:'/usuarios/7/cuotas/21',type:'DELETE'});assert.ok(calls[calls.length-1].url.endsWith('cuota-eliminar?user_id=7&cuota_id=21'));
await api.manageAjax(jq,{url:'/dias-extraordinarios',type:'GET'});assert.ok(calls[calls.length-1].url.endsWith('dias-listar'));
n=calls.length;await assert.rejects(api.manageAjax(jq,{url:'/usuarios',type:'DELETE'}));await assert.rejects(api.manageAjax(jq,{url:'https://other.invalid/ligas',type:'GET'}));assert.equal(calls.length,n,'Unlisted or external routes never requested');
assert.equal(api.escapeHtml('<x "a" \'b\'>'),'&lt;x &quot;a&quot; &#39;b&#39;&gt;');
assert.ok(calls.every(x=>!Object.keys(x.opts.headers||{}).some(k=>k.toLowerCase()==='authorization')));
console.log('PASS: shared client plus named management operations, strict origin, no replay of mutations and HTML escaping.');
})().catch(e=>{console.error(e);process.exit(1)});
