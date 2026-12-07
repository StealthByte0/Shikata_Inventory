/* DataTables para cualquier <table class="atl-dt">: búsqueda, orden, paginación y columnas en español */
(() => {
  if (!window.DataTable) return;
  const es = {
    search: '', searchPlaceholder: 'Buscar en la tabla…', lengthMenu: '_MENU_ por página', info: '_START_–_END_ de _TOTAL_',
    infoEmpty: 'Sin registros', infoFiltered: '(filtrado de _MAX_)', zeroRecords: 'Nada coincide con la búsqueda', emptyTable: 'Sin datos',
    paginate: { first: '«', last: '»', next: '›', previous: '‹' }, loadingRecords: 'Cargando…', processing: 'Procesando…'
  };
  window.atlDT = (el, extra = {}) => new DataTable(el, Object.assign({
    language: es, pageLength: Number(el.dataset.pagina || 50), lengthMenu: [25, 50, 100, 250, { label: 'Todos', value: -1 }],
    order: [], autoWidth: false, stateSave: !!el.dataset.estado, stateDuration: 0,
    search: { search: el.dataset.buscar || '' },
    columnDefs: [{ targets: 'no-orden', orderable: false }],
    layout: { topStart: 'pageLength', topEnd: 'search', bottomStart: 'info', bottomEnd: 'paging' }
  }, extra));
  // Solo la tabla se desplaza a lo ancho; buscador y paginación se quedan fijos
  const envolver = t => { const w = document.createElement('div'); w.className = 'table-responsive'; t.parentNode.insertBefore(w, t); w.appendChild(t); };
  const iniciar = t => { t.dataset.dtListo = 1; atlDT(t); envolver(t); };
  document.querySelectorAll('table.atl-dt').forEach(t => {
    const r = t.parentElement; if (r.classList.contains('table-responsive')) { r.replaceWith(t); }
    // DataTables no admite colspan/rowspan en el cuerpo: las filas de "sin datos" se quitan antes
    t.querySelectorAll('tbody td[colspan]').forEach(td => td.parentElement.remove());
    // Una tabla dentro de una pestaña oculta se inicializa al mostrarse (para que mida bien las columnas)
    const panel = t.closest('.tab-pane');
    if (panel && !panel.classList.contains('active')) {
      const btn = document.querySelector(`[data-bs-target="#${panel.id}"]`);
      btn?.addEventListener('shown.bs.tab', () => { if (!t.dataset.dtListo) iniciar(t); }, { once: true });
    } else iniciar(t);
  });
})();
