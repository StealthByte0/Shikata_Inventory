/* Barra «Alcance» para cualquier tabla .atl-dt que tenga casillas .selS y filas tr[data-sid]:
   filtra por en qué corre el servidor (VMware / Físicos / GCP…), datacenter o sitio y ambiente.
   «Marcar todas» de cada módulo marca lo filtrado, así que marca exactamente el alcance elegido.
   Los textos salen de #shkAlcTxt (en el HTML, para que el traductor los cambie de idioma). */
(() => {
  const tablas = [...document.querySelectorAll('table.atl-dt')].filter(t => t.querySelector('tr[data-sid] .selS') && !t.dataset.sinAlcance);
  if (!tablas.length || !window.jQuery) return;
  const T = k => document.querySelector(`#shkAlcTxt [data-k="${k}"]`)?.textContent || k;
  const esc = s => String(s ?? '').replace(/[&<>"]/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;'}[c]));
  const PLAT = {'VMware': ['hdd-stack', 'VMware'], 'Físico': ['pc-display', 'fisicos'], 'GCP': ['google', 'GCP'], 'Otra virtual': ['boxes', 'otra'], 'Sin dato': ['question-circle', 'sindato']};
  const NIVEL2 = {'VMware': 'datacenter', 'Físico': 'sitio', 'GCP': 'ambgcp', 'Otra virtual': 'sitio', 'Sin dato': 'sitio'};
  const SIN = {p: 'Sin dato', s: '', v: '', a: 'Sin ambiente', pr: 0};
  let MAPA = null;
  const datos = fetch('/alcance', {credentials: 'same-origin'}).then(r => r.ok ? r.json() : {}).catch(() => ({})).then(m => (MAPA = m || {}));

  tablas.forEach(t => {
    const dt = jQuery.fn.dataTable.isDataTable(t) ? jQuery(t).DataTable() : null;
    if (!dt) return;
    const clave = 'shk-alcance:' + location.pathname + ':' + t.id;
    let est = {p: '', s: [], a: [], v: ''};
    try { est = Object.assign(est, JSON.parse(sessionStorage.getItem(clave) || '{}')); } catch (e) { /* estado viejo: se ignora */ }
    const info = tr => MAPA?.[tr?.dataset.sid] || SIN;
    const pasa = (x, nivel) => (!est.p || x.p === est.p) && (nivel < 2 || !est.s.length || est.s.includes(x.s)) && (nivel < 2 || !est.v || (x.v || '—') === est.v) && (nivel < 3 || !est.a.length || est.a.includes(x.a));
    jQuery.fn.dataTable.ext.search.push((st, _d, i) => st.nTable !== t || !MAPA || pasa(info(st.aoData[i]?.nTr), 3));

    const bar = document.createElement('div');
    bar.className = 'shk-alcance px-3 py-2 border-bottom small';
    (t.closest('.dt-container') || t).before(bar);
    const filas = () => dt.rows().nodes().toArray().filter(tr => tr.dataset.sid);
    const chip = (grupo, val, txt, n, on, ico, titulo) => `<button type="button" class="btn btn-sm ${on ? 'btn-primary' : 'btn-outline-secondary'} shk-chip" data-g="${grupo}" data-v="${esc(val)}"${titulo ? ` title="${esc(titulo)}"` : ''}>`
      + (ico ? `<i class="bi bi-${ico} me-1"></i>` : '') + `${esc(txt)} <span class="badge ${on ? 'text-bg-light' : 'text-bg-secondary'} ms-1">${n}</span></button>`;
    const contar = (lst, f) => lst.reduce((m, x) => (m[f(x)] = (m[f(x)] || 0) + 1, m), {});

    const pintar = () => {
      const todas = filas().map(info);
      const n1 = contar(todas, x => x.p);
      const en1 = todas.filter(x => !est.p || x.p === est.p);
      let h = `<div class="d-flex flex-wrap align-items-center gap-1 mb-1"><span class="fw-semibold me-1" style="min-width:8.5rem"><i class="bi bi-bullseye me-1"></i>${esc(T('donde'))}</span>`
        + chip('p', '', T('todos'), todas.length, !est.p);
      Object.keys(PLAT).forEach(p => { if (n1[p]) h += chip('p', p, T(PLAT[p][1]), n1[p], est.p === p, PLAT[p][0]); });
      h += '</div>';
      if (est.p) {   // segundo nivel: datacenter (VMware), sitio (físicos) o ambiente de GCP + proyecto
        const vcs = {};
        en1.forEach(x => { if (x.v) (vcs[x.s] ??= new Set()).add(x.v); });
        const n2 = contar(en1, x => x.s);
        h += `<div class="d-flex flex-wrap align-items-center gap-1 mb-1"><span class="fw-semibold me-1" style="min-width:8.5rem">${esc(T(NIVEL2[est.p]))}</span>`;
        Object.keys(n2).sort((a, b) => a.localeCompare(b)).forEach(s => h += chip('s', s, s, n2[s], est.s.includes(s), '', est.p === 'VMware' && vcs[s] ? 'vCenter: ' + [...vcs[s]].join(', ') : ''));
        if (est.p === 'GCP') {
          const pr = contar(en1.filter(x => !est.s.length || est.s.includes(x.s)), x => x.v || '—');
          h += `<select class="form-select form-select-sm w-auto ms-2 shk-proy" aria-label="${esc(T('proyecto'))}"><option value="">${esc(T('proyectos'))} (${Object.keys(pr).length})</option>`
            + Object.keys(pr).sort().map(k => `<option value="${esc(k)}" ${est.v === k ? 'selected' : ''}>${esc(k)} (${pr[k]})</option>`).join('') + '</select>';
        }
        h += '</div>';
      }
      const en2 = todas.filter(x => pasa(x, 2));
      const n3 = contar(en2, x => x.a), prod = new Set(en2.filter(x => x.pr).map(x => x.a));
      if (Object.keys(n3).length > 1 || est.a.length) {
        h += `<div class="d-flex flex-wrap align-items-center gap-1 mb-1"><span class="fw-semibold me-1" style="min-width:8.5rem">${esc(T('ambiente'))}</span>`;
        Object.keys(n3).sort((a, b) => (prod.has(b) - prod.has(a)) || a.localeCompare(b)).forEach(a => h += chip('a', a, a, n3[a], est.a.includes(a), prod.has(a) ? 'shield-exclamation text-danger' : ''));
        h += '</div>';
      }
      const fin = todas.filter(x => pasa(x, 3)).length, filtrando = est.p || est.s.length || est.a.length || est.v;
      h += `<div class="d-flex flex-wrap align-items-center gap-2 mt-1"><span class="text-body-secondary">${fin} ${esc(T('enalcance'))}</span>`
        + (aviso ? `<span class="badge text-bg-warning fw-normal"><i class="bi bi-info-circle me-1"></i>${esc(aviso)}</span>` : '')
        + (filtrando ? `<button type="button" class="btn btn-sm btn-success shk-marcar" ${fin ? '' : 'disabled'}><i class="bi bi-check2-square me-1"></i>${esc(T('marcar'))} (${fin})</button>`
          + `<button type="button" class="btn btn-sm btn-link shk-limpiar">${esc(T('limpiar'))}</button>` : `<span class="text-body-tertiary">${esc(T('ayuda'))}</span>`) + '</div>';
      bar.innerHTML = h;
    };
    const aplicar = () => { sessionStorage.setItem(clave, JSON.stringify(est)); dt.draw(); pintar(); };
    const casillaTodas = () => t.querySelector('#selTodas') || document.getElementById('selTodas');
    // Al cambiar el alcance se quitan TODAS las marcas (también las que quedarían ocultas), para no lanzar sin querer
    // sobre servidores que ya no se ven. Se hace con la propia casilla «marcar todas» del módulo, sobre la tabla sin filtro.
    let aviso = '';
    const quitarMarcas = () => {
      const c = casillaTodas(), n = filas().filter(tr => tr.querySelector('.selS:checked')).length;
      if (!c || !n) return;
      const antes = est; est = {p: '', s: [], a: [], v: ''}; dt.draw(false);
      c.checked = false; c.indeterminate = false; c.dispatchEvent(new Event('change', {bubbles: true}));
      est = antes; aviso = n + ' ' + T('desmarcados');
    };

    bar.addEventListener('click', e => {
      const b = e.target.closest('button'); if (!b) return;
      if (b.classList.contains('shk-marcar')) {   // la casilla «marcar todas» del módulo marca las filas filtradas (todas las páginas)
        const c = casillaTodas();
        if (c) { c.checked = true; c.indeterminate = false; c.dispatchEvent(new Event('change', {bubbles: true})); }
        aviso = ''; return pintar();
      }
      aviso = ''; quitarMarcas();
      if (b.classList.contains('shk-limpiar')) { est = {p: '', s: [], a: [], v: ''}; return aplicar(); }
      const g = b.dataset.g, v = b.dataset.v;
      if (g === 'p') { est.p = est.p === v ? '' : v; est.s = []; est.v = ''; }
      else if (g === 's') { est.s = est.s.includes(v) ? est.s.filter(x => x !== v) : [...est.s, v]; est.v = ''; }
      else if (g === 'a') est.a = est.a.includes(v) ? est.a.filter(x => x !== v) : [...est.a, v];
      aplicar();
    });
    bar.addEventListener('change', e => { if (e.target.classList.contains('shk-proy')) { aviso = ''; quitarMarcas(); est.v = e.target.value; aplicar(); } });
    bar.innerHTML = `<span class="text-body-secondary"><span class="spinner-border spinner-border-sm me-1"></span>${esc(T('cargando'))}</span>`;
    datos.then(() => { dt.draw(false); pintar(); });
  });
})();
