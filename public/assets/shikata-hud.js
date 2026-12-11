/* Shikata · marco HUD del mapa en modo futuro y botón para cambiar de estilo (se recuerda en el navegador) */
window.ShikataHud = (box, mapa, opc) => {
  const KEY = 'shk-mapa-futuro', btn = document.getElementById(opc.boton);
  let hud = null, reloj = null;
  const poner = on => {
    mapa.futuro(on); box.classList.toggle('sg-lienzo-futuro', on);
    btn.classList.toggle('active', on); btn.setAttribute('aria-pressed', on);
    btn.innerHTML = on ? '<i class="bi bi-stars me-1"></i>Futuro' : '<i class="bi bi-circle-half me-1"></i>Clásico';
    try { localStorage.setItem(KEY, on ? '1' : '0'); } catch (e) {}
    if (on && !hud) {
      hud = document.createElement('div'); hud.className = 'sg-hud'; hud.setAttribute('aria-hidden', 'true');
      hud.innerHTML = `<i class="c c1"></i><i class="c c2"></i><i class="c c3"></i><i class="c c4"></i>
        <div class="t">SHIKATA // ${opc.titulo}<br><b>${opc.nodos}</b> nodos · <b>${opc.ligas}</b> enlaces</div>
        <div class="r"><span class="vivo"></span>en vivo<br><span class="hora"></span></div><div class="b">${opc.pie || ''}</div>`;
      box.appendChild(hud);
      const h = hud.querySelector('.hora'), tic = () => { h.textContent = new Date().toLocaleTimeString('es-MX', {hour12: false}); };
      tic(); reloj = setInterval(tic, 1000);
    } else if (!on && hud) { hud.remove(); hud = null; clearInterval(reloj); }
  };
  btn.addEventListener('click', () => poner(!btn.classList.contains('active')));
  let guardado = null; try { guardado = localStorage.getItem(KEY); } catch (e) {}
  poner(guardado === null ? true : guardado === '1');
};

/* Pantalla completa del diagrama: se lleva el mapa con su barra, la leyenda y el panel de detalle. Esc o el mismo botón regresan.
   Si el navegador no deja (API no disponible), ocupa toda la ventana con CSS. */
window.ShikataPantalla = (zona, boton, alCambiar) => {
  const btn = document.getElementById(boton); if (!zona || !btn) return;
  const api = !!(zona.requestFullscreen && document.fullscreenEnabled);
  const dentro = () => document.fullscreenElement === zona || zona.classList.contains('sg-pantalla-fija');
  const pinta = () => {
    const on = dentro();
    btn.innerHTML = `<i class="bi bi-${on ? 'fullscreen-exit' : 'fullscreen'}"></i>`;
    btn.title = on ? 'Salir de pantalla completa (Esc)' : 'Pantalla completa';
    btn.setAttribute('aria-pressed', on); btn.classList.toggle('active', on);
    document.body.classList.toggle('overflow-hidden', zona.classList.contains('sg-pantalla-fija'));
    if (alCambiar) [180, 900].forEach(t => setTimeout(() => alCambiar(on), t));   // cuando el lienzo ya tiene su nuevo tamaño, y otra vez cuando se acomodan los puntos
  };
  btn.addEventListener('click', () => {
    if (dentro()) { if (document.fullscreenElement) document.exitFullscreen(); else { zona.classList.remove('sg-pantalla-fija'); pinta(); } return; }
    if (api) zona.requestFullscreen().catch(() => { zona.classList.add('sg-pantalla-fija'); pinta(); });
    else { zona.classList.add('sg-pantalla-fija'); pinta(); }
  });
  document.addEventListener('fullscreenchange', pinta);
  document.addEventListener('keydown', ev => { if (ev.key === 'Escape' && zona.classList.contains('sg-pantalla-fija')) { zona.classList.remove('sg-pantalla-fija'); pinta(); } });
  pinta();
};
