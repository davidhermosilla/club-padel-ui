const assert=require('node:assert/strict'),vm=require('node:vm'),fs=require('node:fs');
const origin='https://club.example.invalid';const calls=[];let failOnce=true,nonceNum=0;
const config={routes:{ligas:origin+'/ligas',resultados:origin+'/resultados',clasificacion:origin+'/clasificacion','mis-reservas':origin+'/mis-reservas',bad:'https://other.invalid/private'},session:origin+'/wp-admin/admin-ajax.php'};
const context={window:{clubPadelApiConfig:config},location:{href:origin+'/',origin},URL,console,fetch:async(url,opts)=>{
 const u=new URL(String(url));calls.push({url:u.href,opts});
 if(u.pathname.endsWith('admin-ajax.php'))return {ok:true,json:async()=>({success:true,data:{nonce:'fixture-'+(++nonceNum)}})};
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
 let value;await api.ajax('ligas',{success:r=>value=r[0].id});assert.equal(value,1);
 console.log('PASS: shared client, named routes, invalid routes/IDs, same origin, nonce refresh, no browser auth header.');
})().catch(e=>{console.error(e);process.exit(1)});
