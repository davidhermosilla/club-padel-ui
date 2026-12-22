(function ($) {
  'use strict';
  $(function () {
    const cfg = window.clubPadelResultsPilot;
    const tableElement = $('#tabla-resultados');
    const status = $('#cp-results-status');
    const retry = $('#cp-results-retry');
    const ligaSelect = $('#filtro-liga');
    const divisionSelect = $('#filtro-division');
    if (!tableElement.length || !cfg) return;

    const divisionMap = {};
    let ligaActualId = null;
    let lastResults = [];
    let requestSequence = 0;
    let pending = null;
    let initialized = false;
    const excluded = ['retirados', 'nuevasparejas'];
    const table = tableElement.DataTable({
      language: {
        url: 'https://cdn.datatables.net/plug-ins/1.13.8/i18n/es-ES.json',
        emptyTable: 'No se encontraron resultados'
      },
      responsive: { breakpoints: [
        { name: 'desktop', width: Infinity }, { name: 'tablet', width: 992 }, { name: 'phone', width: 768 }
      ], details: false },
      autoWidth: false, pageLength: 10, lengthMenu: [10, 25, 50, 100],
      columnDefs: [
        { targets: 0, className: 'control', orderable: false },
        { targets: 1, className: 'col-division', render: $.fn.dataTable.render.text() },
        { targets: 2, className: 'col-p1', render: $.fn.dataTable.render.text() },
        { targets: 3, className: 'col-p2', render: $.fn.dataTable.render.text() },
        { targets: [4, 5, 6], className: 'col-set', render: $.fn.dataTable.render.text() },
        { responsivePriority: 1, targets: 1 }, { responsivePriority: 2, targets: 2 },
        { responsivePriority: 3, targets: 3 }, { responsivePriority: 10, targets: 4 },
        { responsivePriority: 11, targets: 5 }, { responsivePriority: 12, targets: 6 }
      ], order: [[1, 'asc'], [2, 'asc']]
    });

    function info(message, failed = false) {
      status.text(message);
      retry.prop('hidden', !failed);
    }
    function error(xhr) {
      info(xhr.status === 401 || xhr.status === 403 ?
        'Sesión caducada o sin permisos. Recarga la página e inicia sesión si es necesario.' :
        'No se pudieron cargar los datos. Inténtalo de nuevo.', true);
    }
    function get(url, data) {
      return $.ajax({
        url, data, method: 'GET', dataType: 'json', cache: false,
        headers: { 'X-WP-Nonce': cfg.nonce }, timeout: 15000
      }).done(function (_, __, xhr) {
        const updated = xhr.getResponseHeader('X-WP-Nonce');
        if (updated) cfg.nonce = updated;
      });
    }
    function render() {
      const division = divisionSelect.val();
      const rows = lastResults.filter(r => !division || String(r.division.id) === String(division)).map(r => [
        '', divisionMap[r.division.id] || 'División ' + r.division.id,
        r.pareja1.jugador1.nombre + ' / ' + r.pareja1.jugador2.nombre,
        r.pareja2.jugador1.nombre + ' / ' + r.pareja2.jugador2.nombre,
        r.set1P1 + ' - ' + r.set1P2,
        r.set2P1 + ' - ' + r.set2P2,
        (r.set3P1 ?? '-') + ' - ' + (r.set3P2 ?? '-')
      ]);
      table.clear().rows.add(rows).draw();
    }
    function cargarResultados(ligaId) {
      const seq = ++requestSequence;
      if (pending) pending.abort();
      pending = null;
      lastResults = [];
      render();
      if (!ligaId) { info('No hay ligas disponibles.'); return; }
      info('Cargando resultados…');
      pending = get(cfg.resultados, { liga_id: ligaId })
        .done(function (resultados) {
          if (seq !== requestSequence) return;
          lastResults = resultados;
          render();
          info('');
        })
        .fail(function (xhr, reason) {
          if (seq === requestSequence && reason !== 'abort') error(xhr);
        })
        .always(function () {
          if (seq === requestSequence) pending = null;
        });
    }
    function cargarTodo() {
      initialized = false;
      ligaSelect.prop('disabled', true);
      divisionSelect.prop('disabled', true);
      info('Cargando ligas y divisiones…');
      get(cfg.ligas).done(function (ligas) {
        ligaSelect.empty();
        ligas.forEach(l => ligaSelect.append($('<option>').val(l.id).text(l.nombre)));
        const current = ligas.find(l => l.current) || ligas[0];
        ligaActualId = current ? String(current.id) : null;
        if (ligaActualId) ligaSelect.val(ligaActualId);
        get(cfg.divisiones).done(function (divisiones) {
          divisionSelect.empty().append($('<option>').val('').text('Todas'));
          Object.keys(divisionMap).forEach(key => delete divisionMap[key]);
          divisiones.forEach(d => {
            divisionMap[d.id] = d.nombre;
            if (!excluded.includes(d.nombre.toLowerCase().trim())) {
              divisionSelect.append($('<option>').val(d.id).text(d.nombre));
            }
          });
          initialized = true;
          ligaSelect.prop('disabled', !ligaActualId);
          divisionSelect.prop('disabled', !ligaActualId);
          cargarResultados(ligaActualId);
        }).fail(error);
      }).fail(error);
    }
    ligaSelect.on('change', function () {
      ligaActualId = $(this).val();
      cargarResultados(ligaActualId);
    });
    divisionSelect.on('change', render);
    retry.on('click', function () { if (initialized) cargarResultados(ligaActualId); else cargarTodo(); });
    tableElement.find('tbody').on('click', 'td.control', function (e) {
      e.preventDefault();
      const tr = $(this).closest('tr');
      const row = table.row(tr);
      if (row.child.isShown()) {
        row.child.hide(); tr.removeClass('parent'); return;
      }
      const data = row.data();
      if (!data) return;
      const detail = $('<div>').addClass('sets-detail');
      [4, 5, 6].forEach((index, i) => detail.append(
        $('<div>').addClass('set-box').append($('<span>').addClass('label').text('Set ' + (i + 1)),
          $('<div>').text(data[index] ?? '-'))
      ));
      row.child(detail).show();
      tr.addClass('parent');
    });
    cargarTodo();
  });
})(jQuery);
