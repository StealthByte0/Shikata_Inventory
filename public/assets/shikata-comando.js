/* Shikata · centro de comando (Ctrl+K, "/" o clic en el buscador de arriba)
   Busca en: servidores de la cuenta (/servidores/sugerir), pantallas del menú, acciones (tema, cuenta, idioma,
   recorrido, perfil) y las últimas pantallas visitadas. Todo sale del HTML ya traducido; no trae textos propios. */
(() => {
  'use strict';
  const tpl = document.getElementById('cmdTxt'); if (!tpl) return;
  const T = {}; tpl.content.querySelectorAll('[data-k]').forEach(s => T[s.dataset.k] = s.textContent.trim());
  const norm = t => String(t || '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
  const esc = t => String(t ?? '').replace(/[&<>"]/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;'}[c]));
  const RK = 'shk-recientes';

  // ---------- pantallas visitadas hace poco (solo en este navegador) ----------
  const titulo = (document.querySelector('.atl-titulo')?.textContent || document.title.split(' · ')[0]).trim();
  const icoPag = document.querySelector('.atl-ph-i i')?.className.replace(/^bi /, '') || 'bi-grid';
  let recientes = []; try { recientes = JSON.parse(localStorage.getItem(RK) || '[]'); } catch (e) {}
  if (titulo && document.querySelector('.app-main')) {
    const u = location.pathname + location.search;
    recientes = [{u, t: titulo, i: icoPag}, ...recientes.filter(r => r.u !== u)].slice(0, 6);
    try { localStorage.setItem(RK, JSON.stringify(recientes)); } catch (e) {}
  }

  // ---------- fuentes del HTML ----------
  const pantallas = () => [...document.querySelectorAll('#navigation .mn-it > a')].map(a => {
    const g = a.closest('.mn-it'), h = document.querySelector('.mn-grp[data-g="' + g.dataset.g + '"] .mn-grp-b span');
    return {tipo: 'ir', t: a.querySelector('p')?.dataset.t || a.textContent.trim(), sub: h ? h.textContent.trim() : '', ico: a.querySelector('.nav-icon')?.className.match(/bi-[\w-]+/)?.[0] || 'bi-dot',
      col: g.style.getPropertyValue('--g'), href: a.getAttribute('href'), act: a.classList.contains('active')};
  });
  function acciones() {
    const l = [];
    document.querySelectorAll('.atl-modo [data-modo]').forEach(b => l.push({tipo: 'acc', t: T.tema + ': ' + b.childNodes[1]?.textContent.trim(), ico: b.querySelector('i')?.className.match(/bi-[\w-]+/)?.[0], run: () => b.click(), act: b.classList.contains('active')}));
    document.querySelectorAll('.atl-cuenta + .dropdown-menu form button.dropdown-item').forEach(b => { if (!b.classList.contains('active')) l.push({tipo: 'acc', t: T.cuenta + ' ' + b.textContent.trim(), ico: 'bi-buildings', run: () => b.form.requestSubmit ? b.form.requestSubmit(b) : b.form.submit()}); });
    document.querySelectorAll('a.dropdown-item[href^="/idioma"]').forEach(a => { if (!a.classList.contains('active')) l.push({tipo: 'acc', t: T.idioma + ': ' + a.textContent.trim(), ico: 'bi-translate', href: a.getAttribute('href')}); });
    if (document.getElementById('atlTourBtn')) l.push({tipo: 'acc', t: T.tour, ico: 'bi-question-circle', run: () => document.getElementById('atlTourBtn').click()});
    l.push({tipo: 'acc', t: T.perfil, ico: 'bi-person-gear', href: '/perfil'});
    return l;
  }

  // ---------- caja ----------
  const capa = document.createElement('div');
  capa.className = 'cmd-capa'; capa.hidden = true;
  capa.innerHTML = '<div class="cmd-caja" role="dialog" aria-modal="true" aria-label="' + esc(T.titulo) + '">' +
    '<div class="cmd-in"><i class="bi bi-search"></i><input type="text" role="combobox" aria-expanded="true" aria-controls="cmdLista" aria-autocomplete="list" autocomplete="off" spellcheck="false" placeholder="' + esc(T.ph) + '"><kbd>Esc</kbd></div>' +
    '<div class="cmd-lista" id="cmdLista" role="listbox"></div>' +
    '<div class="cmd-pie"><span><kbd>↑</kbd><kbd>↓</kbd> ' + esc(T.nav) + '</span><span><kbd>Enter</kbd> ' + esc(T.abrir) + '</span><span><kbd>Esc</kbd> ' + esc(T.cerrar) + '</span><b><i class="bi bi-command"></i> ' + esc(T.titulo) + '</b></div></div>';
  document.body.appendChild(capa);
  const inp = capa.querySelector('input'), lista = capa.querySelector('.cmd-lista');
  let items = [], sel = 0, srv = [], cargando = false, ctl = null, tmr = null, previo = null;

  function puntaje(t, q) { const n = norm(t); if (!q) return 1; const i = n.indexOf(q); if (i < 0) return 0; return (i === 0 ? 3 : /\s/.test(n[i - 1] || '') ? 2 : 1); }
  const marca = (t, q) => { if (!q) return esc(t); const i = norm(t).indexOf(q); return i < 0 ? esc(t) : esc(t.slice(0, i)) + '<mark>' + esc(t.slice(i, i + q.length)) + '</mark>' + esc(t.slice(i + q.length)); };

  function pintar() {
    const qRaw = inp.value.trim(), q = norm(qRaw);
    const sec = [];
    if (!q) {
      if (recientes.length) sec.push([T.rec, recientes.filter(r => r.u !== location.pathname + location.search).map(r => ({tipo: 'rec', t: r.t, sub: r.u.split('?')[0], ico: r.i?.match(/bi-[\w-]+/)?.[0] || 'bi-clock-history', href: r.u}))]);
      sec.push([T.ir, pantallas().slice(0, 6)]);
    } else {
      if (srv.length || cargando) sec.push([T.srv, srv.map(s => ({tipo: 'srv', t: s.h, s, href: '/servidores/ver?id=' + s.id}))]);
      const p = pantallas().map(x => [x, puntaje(x.t, q) * 2 + (puntaje(x.sub, q) ? 1 : 0)]).filter(x => x[1]).sort((a, b) => b[1] - a[1]).map(x => x[0]).slice(0, 7);
      if (p.length) sec.push([T.ir, p]);
      const a = acciones().filter(x => puntaje(x.t, q)).slice(0, 6);
      if (a.length) sec.push([T.acc, a]);
      sec.push(['', [{tipo: 'todo', t: T.todos, sub: '«' + qRaw + '»', ico: 'bi-list-ul', href: '/servidores?q=' + encodeURIComponent(qRaw)}]]);
    }
    items = []; let h = '';
    sec.forEach(([nom, l]) => {
      if (!l.length && !(nom === T.srv && cargando)) return;
      if (nom) h += '<div class="cmd-sec">' + esc(nom) + (nom === T.srv && cargando ? ' <span class="cmd-cargando">' + esc(T.buscando) + '</span>' : '') + '</div>';
      l.forEach(x => {
        const k = items.length; items.push(x);
        if (x.tipo === 'srv') {
          const s = x.s, chips = [s.si, s.am].filter(Boolean).map(c => '<span class="cmd-chip">' + esc(c) + '</span>').join('');
          h += '<div class="cmd-it cmd-srv' + (s.ac ? '' : ' cmd-off') + '" role="option" id="cmdO' + k + '" data-k="' + k + '"><span class="cmd-ico" style="--g:#3b82f6"><i class="bi bi-hdd-rack"></i></span>' +
            '<span class="cmd-t"><b>' + marca(s.h, q) + '</b><small>' + (s.ip ? '<code>' + marca(s.ip, q) + '</code>' : '') + (s.ap ? ' · ' + marca(s.ap, q) : '') + (s.so ? ' · ' + esc(s.so.replace(/ release| Enterprise Linux( Server)?|\(.*\)/g, '').trim()) : '') + (s.ac ? '' : ' · ' + esc(T.inactivo)) + '</small></span>' + chips + '<i class="bi bi-arrow-return-left cmd-ent"></i></div>';
        } else {
          h += '<div class="cmd-it' + (x.act ? ' cmd-actual' : '') + '" role="option" id="cmdO' + k + '" data-k="' + k + '"><span class="cmd-ico"' + (x.col ? ' style="--g:' + esc(x.col) + '"' : '') + '><i class="bi ' + esc(x.ico || 'bi-dot') + '"></i></span>' +
            '<span class="cmd-t"><b>' + marca(x.t, q) + '</b>' + (x.sub ? '<small>' + esc(x.sub) + '</small>' : '') + '</span><i class="bi bi-arrow-return-left cmd-ent"></i></div>';
        }
      });
    });
    if (!items.length) h = '<div class="cmd-nada"><i class="bi bi-search"></i>' + esc(T.nada) + '</div>';
    lista.innerHTML = h;
    sel = Math.min(sel, Math.max(0, items.length - 1));
    marcar();
  }
  function marcar() {
    lista.querySelectorAll('.cmd-it').forEach(e => e.classList.toggle('cmd-sel', +e.dataset.k === sel));
    const e = lista.querySelector('.cmd-sel');
    if (e) { e.scrollIntoView({block: 'nearest'}); inp.setAttribute('aria-activedescendant', e.id); }
  }
  function ejecutar(x, nueva) {
    if (!x) return;
    if (x.run) { cerrar(); x.run(); return; }
    if (nueva) { window.open(x.href, '_blank', 'noopener'); return; }
    cerrar(); location.href = x.href;
  }
  function buscarSrv() {
    const q = inp.value.trim();
    clearTimeout(tmr); if (ctl) ctl.abort();
    if (q.length < 2) { srv = []; cargando = false; pintar(); return; }
    cargando = true; pintar();
    tmr = setTimeout(() => {
      ctl = new AbortController();
      fetch('/servidores/sugerir?q=' + encodeURIComponent(q), {headers: {Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest'}, signal: ctl.signal, credentials: 'same-origin'})
        .then(r => r.ok ? r.json() : []).then(d => { if (inp.value.trim() === q) { srv = Array.isArray(d) ? d : []; cargando = false; sel = 0; pintar(); } })
        .catch(e => { if (e.name !== 'AbortError') { cargando = false; srv = []; pintar(); } });
    }, 140);
  }

  function abrir(texto) {
    if (!capa.hidden) return;
    previo = document.activeElement;
    capa.hidden = false; document.documentElement.classList.add('cmd-abierto');
    requestAnimationFrame(() => capa.classList.add('cmd-vis'));
    inp.value = texto || ''; sel = 0; srv = [];
    texto ? buscarSrv() : pintar();
    setTimeout(() => { inp.focus(); inp.setSelectionRange(inp.value.length, inp.value.length); }, 10);
  }
  function cerrar() {
    capa.classList.remove('cmd-vis'); document.documentElement.classList.remove('cmd-abierto');
    setTimeout(() => { capa.hidden = true; }, 150);
    if (ctl) ctl.abort();
    if (previo && previo.focus && !previo.matches('[data-cmd]')) previo.focus();
  }

  inp.addEventListener('input', () => { sel = 0; buscarSrv(); });
  inp.addEventListener('keydown', e => {
    if (e.key === 'ArrowDown') { e.preventDefault(); sel = (sel + 1) % Math.max(1, items.length); marcar(); }
    else if (e.key === 'ArrowUp') { e.preventDefault(); sel = (sel - 1 + items.length) % Math.max(1, items.length); marcar(); }
    else if (e.key === 'Enter') { e.preventDefault(); ejecutar(items[sel], e.ctrlKey || e.metaKey); }
    else if (e.key === 'Escape') { e.preventDefault(); cerrar(); }
    else if (e.key === 'Tab') { e.preventDefault(); }
  });
  lista.addEventListener('mousemove', e => { const it = e.target.closest('.cmd-it'); if (it && +it.dataset.k !== sel) { sel = +it.dataset.k; marcar(); } });
  lista.addEventListener('click', e => { const it = e.target.closest('.cmd-it'); if (it) ejecutar(items[+it.dataset.k], e.ctrlKey || e.metaKey); });
  capa.addEventListener('mousedown', e => { if (e.target === capa) cerrar(); });

  document.addEventListener('keydown', e => {
    if ((e.ctrlKey || e.metaKey) && !e.altKey && (e.key === 'k' || e.key === 'K')) { e.preventDefault(); capa.hidden ? abrir() : cerrar(); return; }
    if (e.key === '/' && capa.hidden && !/input|textarea|select/i.test(document.activeElement.tagName) && !document.activeElement.isContentEditable) { e.preventDefault(); e.stopImmediatePropagation(); abrir(); }
  }, true);
  // el buscador de arriba abre el centro de comando (sin JS sigue funcionando como búsqueda normal)
  document.querySelectorAll('[data-cmd]').forEach(i => {
    const ir = ev => { ev.preventDefault(); const v = i.value; i.blur(); abrir(v); };
    i.addEventListener('focus', ir); i.addEventListener('mousedown', ir);
  });
  window.ShikataComando = {abrir, cerrar};
})();
