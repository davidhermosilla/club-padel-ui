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
    const secure=operation==='mis-reservas';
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
  function escapeHtml(value) {
    const div=document.createElement('div');div.textContent=value??'';return div.innerHTML;
  }
  window.ClubPadelApi=Object.freeze({get,response,ajax,escapeHtml});
})();
