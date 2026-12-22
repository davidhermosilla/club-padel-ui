(() => {
  'use strict';
  function init() {
    const cfg = window.clubPadelResultsPilot;
    const table = document.querySelector('#tabla-resultados');
    if (!table || !cfg) return;
    const $ = id => document.getElementById(id);
    const tbody = table.querySelector('tbody');
    const liga = $('filtro-liga'), division = $('filtro-division');
    const status = $('cp-results-status'), retry = $('cp-results-retry');
    const size = $('cp-results-size'), search = $('cp-results-search');
    const prev = $('cp-results-prev'), next = $('cp-results-next'), pageLabel = $('cp-results-page');
    const divisions = new Map(), excluded = ['retirados','nuevasparejas'];
    let rows = [], initialized = false, loading = true, failed = false, page = 0, seq = 0, controller;
    let sortCol = 0, sortDir = 1;
    const el = (tag, cls, text) => {
      const n = document.createElement(tag); if (cls) n.className = cls;
      if (text !== undefined) n.textContent = text; return n;
    };
    const option = (id,name) => {const o=el('option','',name);o.value=id;return o;};
    function info(message, error=false) { status.textContent=message; retry.hidden=!error; }
    async function get(url, data={}, signal) {
      const u=new URL(url, location.href);
      if(u.origin!==location.origin) throw new Error('Invalid REST origin');
      Object.entries(data).forEach(([k,v])=>u.searchParams.set(k,v));
      const response=await fetch(u,{method:'GET',credentials:'same-origin',cache:'no-store',headers:{'X-WP-Nonce':cfg.nonce},signal});
      const nonce=response.headers.get('X-WP-Nonce'); if(nonce) cfg.nonce=nonce;
      if(!response.ok) {const error=new Error('REST error');error.status=response.status;throw error;}
      const value=await response.json();if(!Array.isArray(value))throw new Error('Invalid response');return value;
    }
    function fail(error) {
      loading=false;failed=true;info(error.status===401||error.status===403 ?
        'Sesión caducada o sin permisos. Recarga la página e inicia sesión si es necesario.' :
        'No se pudieron cargar los datos. Inténtalo de nuevo.',true);
      render();
    }
    function rowData(r) { return [
      divisions.get(String(r.division.id)) || 'División '+r.division.id,
      r.pareja1.jugador1.nombre+' / '+r.pareja1.jugador2.nombre,
      r.pareja2.jugador1.nombre+' / '+r.pareja2.jugador2.nombre,
      r.set1P1+' - '+r.set1P2, r.set2P1+' - '+r.set2P2,
      (r.set3P1 ?? '-')+' - '+(r.set3P2 ?? '-')
    ]; }
    function render() {
      const q=search.value.trim().toLocaleLowerCase('es'), div=division.value;
      const data=rows.filter(r=>!div||String(r.division.id)===div).map(rowData)
        .filter(r=>!q||r.join(' ').toLocaleLowerCase('es').includes(q))
        .sort((a,b)=>sortDir*(a[sortCol].localeCompare(b[sortCol],'es',{numeric:true})||a[1].localeCompare(b[1],'es')));
      const n=Number(size.value), pages=Math.max(1,Math.ceil(data.length/n));
      page=Math.max(0,Math.min(page,pages-1)); tbody.replaceChildren();
      prev.disabled=page===0;next.disabled=page>=pages-1;pageLabel.textContent=data.length?'Página '+(page+1)+' de '+pages+' ('+data.length+')':'0 resultados';
      if(!data.length) {
        const tr=el('tr'),td=el('td','dataTables_empty',loading?'Cargando…':failed?'Datos no disponibles':'No se encontraron resultados');td.colSpan=7;tr.append(td);tbody.append(tr);return;
      }
      data.slice(page*n,(page+1)*n).forEach(row=>{
        const tr=el('tr'),control=el('td','control'),toggle=el('button','cp-expand');
        toggle.type='button';toggle.setAttribute('aria-label','Ver sets');toggle.setAttribute('aria-expanded','false');
        control.append(toggle);tr.append(control);
        row.forEach((value,i)=>tr.append(el('td',['col-division','col-p1','col-p2','col-set','col-set','col-set'][i],value)));
        let detail;
        function expand() {
          if(detail){detail.remove();detail=null;tr.classList.remove('parent');toggle.setAttribute('aria-expanded','false');return;}
          detail=el('tr','child');const td=el('td','child');td.colSpan=7;const box=el('div','sets-detail');
          row.slice(3).forEach((value,i)=>{const set=el('div','set-box');set.append(el('span','label','Set '+(i+1)),el('div','',value));box.append(set);});
          td.append(box);detail.append(td);tr.after(detail);tr.classList.add('parent');toggle.setAttribute('aria-expanded','true');
        }
        control.addEventListener('click',expand);tbody.append(tr);
      });
    }
    async function loadResults() {
      const current=++seq;if(controller)controller.abort();
      controller=new AbortController();rows=[];page=0;loading=true;failed=false;render();
      if(!liga.value){loading=false;info('No hay ligas disponibles.');render();return;}
      info('Cargando resultados…');
      try{const response=await get(cfg.resultados,{liga_id:liga.value},controller.signal);if(current!==seq)return;
        rows=response;loading=false;render();info('');}
      catch(e){if(current===seq&&e.name!=='AbortError')fail(e);}
    }
    async function loadAll() {
      initialized=false;loading=true;failed=false;liga.disabled=true;division.disabled=true;info('Cargando ligas y divisiones…');render();
      try{
        const ligas=await get(cfg.ligas);liga.replaceChildren();
        ligas.forEach(l=>liga.append(option(l.id,l.nombre)));const current=ligas.find(l=>l.current)||ligas[0];if(current)liga.value=String(current.id);
        const ds=await get(cfg.divisiones);divisions.clear();division.replaceChildren(option('','Todas'));
        ds.forEach(d=>{divisions.set(String(d.id),d.nombre);if(!excluded.includes(d.nombre.toLowerCase().trim()))division.append(option(d.id,d.nombre));});
        initialized=true;liga.disabled=!current;division.disabled=!current;await loadResults();
      }catch(e){fail(e);}
    }
    liga.addEventListener('change',loadResults);division.addEventListener('change',()=>{page=0;render();});
    size.addEventListener('change',()=>{page=0;render();});search.addEventListener('input',()=>{page=0;render();});
    prev.addEventListener('click',()=>{page--;render();});next.addEventListener('click',()=>{page++;render();});
    table.querySelectorAll('th button[data-sort]').forEach(button=>button.addEventListener('click',()=>{
      const c=Number(button.dataset.sort);sortDir=c===sortCol?-sortDir:1;sortCol=c;page=0;
      table.querySelectorAll('th[aria-sort]').forEach(th=>th.removeAttribute('aria-sort'));
      button.closest('th').setAttribute('aria-sort',sortDir===1?'ascending':'descending');render();
    }));
    retry.addEventListener('click',()=>{if(initialized)loadResults();else loadAll();});
    loadAll();
  }
  if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',init,{once:true});else init();
})();
