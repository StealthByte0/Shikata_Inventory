/* Shikata · menú lateral: secciones plegables (recuerda cuáles cerraste), buscador con resaltado
   (Alt+M para enfocarlo, Enter abre la primera coincidencia, Esc limpia) y botón para plegar todo. */
(() => {
  'use strict';
  const LS = 'shk-menu-cerrado';
  const norm = t => t.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
  const esc = t => t.replace(/[&<>"]/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;'}[c]));

  function iniciar() {
    const menu = document.getElementById('navigation'); if (!menu) return;
    const grupos = [...menu.querySelectorAll('.mn-grp')];
    const items = [...menu.querySelectorAll('.mn-it')];
    const nada = menu.querySelector('.mn-nada');
    const buscar = document.getElementById('mnBuscar');
    let cerrados = new Set(); try { cerrados = new Set(JSON.parse(localStorage.getItem(LS) || '[]')); } catch (e) {}

    // ---------- plegar / desplegar ----------
    const de = g => items.filter(i => i.dataset.g === g.dataset.g);
    function pintar(g) {
      const c = cerrados.has(g.dataset.g) && !g.classList.contains('mn-act');
      g.classList.toggle('mn-cerrado', c);
      g.querySelector('.mn-grp-b').setAttribute('aria-expanded', String(!c));
      de(g).forEach(i => { i.classList.toggle('mn-oculto', c); const a = i.querySelector('a'); if (a) a.tabIndex = c ? -1 : 0; });
    }
    const guardar = () => { try { localStorage.setItem(LS, JSON.stringify([...cerrados])); } catch (e) {} };
    grupos.forEach(g => {
      pintar(g);
      g.querySelector('.mn-grp-b').addEventListener('click', e => {
        e.preventDefault(); e.stopPropagation();
        if (buscar && buscar.value) return;            // mientras se busca, todo queda abierto
        const k = g.dataset.g;
        if (g.classList.contains('mn-act')) { cerrados.delete(k); pintar(g); return; }   // la sección de la página actual no se pliega
        cerrados.has(k) ? cerrados.delete(k) : cerrados.add(k);
        pintar(g); guardar();
      });
    });
    const plegar = document.getElementById('mnPlegar');
    if (plegar) plegar.addEventListener('click', () => {
      const otros = grupos.filter(g => !g.classList.contains('mn-act'));
      const todoCerrado = otros.every(g => cerrados.has(g.dataset.g));
      otros.forEach(g => todoCerrado ? cerrados.delete(g.dataset.g) : cerrados.add(g.dataset.g));
      grupos.forEach(pintar); guardar();
      plegar.querySelector('i').className = 'bi bi-' + (todoCerrado ? 'arrows-collapse' : 'arrows-expand');
    });

    // ---------- buscador ----------
    items.forEach(i => { const p = i.querySelector('p'); if (p) p.dataset.t = p.textContent; });
    function filtrar() {
      const q = norm(buscar.value.trim());
      let primero = null;
      items.forEach(i => {
        const p = i.querySelector('p'), t = p.dataset.t, n = norm(t), at = n.indexOf(q);
        const ok = !q || at >= 0;
        i.classList.toggle('mn-filtro', !ok);
        i.classList.remove('mn-primero');
        if (q && ok) { i.classList.remove('mn-oculto'); p.innerHTML = esc(t.slice(0, at)) + '<mark>' + esc(t.slice(at, at + q.length)) + '</mark>' + esc(t.slice(at + q.length)); primero = primero || i; }
        else p.textContent = t;
      });
      if (primero) primero.classList.add('mn-primero');
      grupos.forEach(g => {
        const vis = de(g).some(i => !i.classList.contains('mn-filtro'));
        g.style.display = q && !vis ? 'none' : '';
        if (!q) pintar(g);
      });
      if (nada) nada.hidden = !(q && !primero);
      return primero;
    }
    if (buscar) {
      buscar.addEventListener('input', filtrar);
      buscar.addEventListener('keydown', e => {
        if (e.key === 'Enter') { const p = filtrar(); if (p) { e.preventDefault(); location.href = p.querySelector('a').href; } }
        if (e.key === 'Escape') { buscar.value = ''; filtrar(); buscar.blur(); }
        if (e.key === 'ArrowDown') { const p = items.find(i => !i.classList.contains('mn-filtro') && !i.classList.contains('mn-oculto')); if (p) { e.preventDefault(); p.querySelector('a').focus(); } }
      });
      document.addEventListener('keydown', e => {
        if (e.altKey && !e.ctrlKey && !e.metaKey && (e.key === 'm' || e.key === 'M' || e.code === 'KeyM')) {
          e.preventDefault();
          if (document.body.classList.contains('sidebar-collapse')) document.querySelector('[data-lte-toggle="sidebar"]')?.click();
          buscar.focus(); buscar.select();
        }
      });
    }

    // ---------- la página actual siempre a la vista ----------
    const act = menu.querySelector('.nav-link.active');
    if (act) setTimeout(() => {
      const caja = act.closest('[data-overlayscrollbars-viewport]') || document.querySelector('.sidebar-wrapper');
      if (!caja) return;
      const r = act.getBoundingClientRect(), c = caja.getBoundingClientRect();
      if (r.bottom > c.bottom - 8 || r.top < c.top) caja.scrollTop += r.top - c.top - c.height / 3;
    }, 60);
  }
  document.readyState === 'loading' ? document.addEventListener('DOMContentLoaded', iniciar) : iniciar();
})();
