// Shikata: modo de color (claro / oscuro / sistema / shikata = rojo cyberpunk / empresa = empresarial), atajo "/" para buscar
(function () {
  const root = document.documentElement, KEY = 'atalaya-modo';
  const TEMAS = { shikata: 'dark', empresa: 'light' };
  const real = m => TEMAS[m] ? TEMAS[m] : m === 'auto' ? (matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light') : m;
  function aplicar(m) {
    const d = real(m);
    root.setAttribute('data-bs-theme', d);
    root.setAttribute('data-theme', 'atalaya-' + (TEMAS[m] ? m : d));
    document.querySelectorAll('.atl-modo [data-modo]').forEach(b => b.classList.toggle('active', b.dataset.modo === m));
    const ico = document.getElementById('atlModoIco');
    if (ico) ico.className = 'bi ' + ({ light: 'bi-sun', dark: 'bi-moon-stars', auto: 'bi-circle-half', shikata: 'bi-fire', empresa: 'bi-briefcase' })[m];
    document.dispatchEvent(new Event('tema-cambiado'));
  }
  const actual = () => localStorage.getItem(KEY) || 'empresa';
  document.querySelectorAll('.atl-modo [data-modo]').forEach(b => b.addEventListener('click', () => { localStorage.setItem(KEY, b.dataset.modo); aplicar(b.dataset.modo); }));
  matchMedia('(prefers-color-scheme: dark)').addEventListener('change', () => { if (actual() === 'auto') aplicar('auto'); });
  aplicar(actual());

  document.addEventListener('keydown', e => {
    if (e.key !== '/' || /input|textarea|select/i.test(document.activeElement.tagName)) return;
    const q = document.querySelector('.atl-buscar input'); if (q) { e.preventDefault(); q.focus(); q.select(); }
  });

  // OverlayScrollbars en el menú lateral (como AdminLTE)
  const sb = document.querySelector('.sidebar-wrapper');
  if (sb && window.OverlayScrollbarsGlobal?.OverlayScrollbars && innerWidth > 992)
    OverlayScrollbarsGlobal.OverlayScrollbars(sb, { scrollbars: { theme: 'os-theme-light', autoHide: 'leave', clickScroll: true } });

  // Medidor de contraseña: <input data-medidor="idDelMedidor">
  document.querySelectorAll('input[data-medidor]').forEach(inp => {
    const m = document.getElementById(inp.dataset.medidor); if (!m) return;
    const bar = m.querySelector('span'), txt = m.nextElementSibling;
    inp.addEventListener('input', () => {
      const p = inp.value; let s = 0;
      if (p.length >= 12) s++; if (p.length >= 16) s++;
      s += [/[a-z]/, /[A-Z]/, /\d/, /[^a-zA-Z\d]/].filter(r => r.test(p)).length - 1;
      s = Math.max(0, Math.min(5, s));
      const c = ['#dc2626', '#dc2626', '#d97706', '#d97706', '#16a34a', '#0d9488'][s];
      bar.style.width = (p ? (s + 1) / 6 * 100 : 0) + '%'; bar.style.background = c;
      if (txt) txt.textContent = p ? ['muy débil', 'débil', 'regular', 'buena', 'fuerte', 'excelente'][s] : '';
    });
  });
})();
