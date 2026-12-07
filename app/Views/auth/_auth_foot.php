    <p class="atl-legal"><i class="bi bi-lock-fill"></i> Acceso restringido. Toda sesión queda registrada.</p>
    <?php $lng = App\Core\I18n::idioma(); $aqui = $_SERVER['REQUEST_URI'] ?? '/login'; ?>
    <p class="atl-legal"><i class="bi bi-translate"></i>
      <?php foreach (App\Core\I18n::IDIOMAS as $cl => $nom): ?><?= $cl !== 'es' ? ' · ' : ' ' ?><a href="/idioma?l=<?= $cl ?>&amp;volver=<?= e(urlencode($aqui)) ?>" class="<?= $cl === $lng ? 'fw-bold' : '' ?>" style="color:inherit"><?= e($nom) ?></a><?php endforeach ?></p>
    <p class="atl-legal atl-autor">by <a href="https://x.com/bl4ckd34thz" target="_blank" rel="noopener noreferrer">bl4ckd34thz</a></p>
  </section>
</div>
<script>
// Radar animado y línea de terminal (solo decoración)
(function () {
  const cv = document.getElementById('atlRadar'); if (!cv) return;
  const ctx = cv.getContext('2d'); let w, h, ang = 0;
  // colores del radar desde CSS (--radar-linea / --radar-barrido / --radar-punto, en «r,g,b»): rojo en Shikata, carmesí/plata en Empresarial
  const css = n => (getComputedStyle(cv).getPropertyValue(n) || '').trim();
  let L = '255,45,85', S = '255,23,68', P = '255,90,120';
  const colores = () => { L = css('--radar-linea') || L; S = css('--radar-barrido') || S; P = css('--radar-punto') || P; };
  colores();
  const pts = Array.from({ length: 46 }, () => ({ a: Math.random() * Math.PI * 2, r: .15 + Math.random() * .8, v: 0 }));
  function size() { const r = cv.getBoundingClientRect(); w = cv.width = r.width * devicePixelRatio; h = cv.height = r.height * devicePixelRatio; }
  size(); addEventListener('resize', size);
  const quieto = matchMedia('(prefers-reduced-motion: reduce)').matches;
  function draw() {
    const cx = w * .78, cy = h * .32, R = Math.min(w, h) * .55;
    ctx.clearRect(0, 0, w, h);
    ctx.strokeStyle = `rgba(${L},.22)`; ctx.lineWidth = 1 * devicePixelRatio;
    for (let i = 1; i <= 4; i++) { ctx.beginPath(); ctx.arc(cx, cy, R * i / 4, 0, Math.PI * 2); ctx.stroke(); }
    ctx.beginPath(); ctx.moveTo(cx - R, cy); ctx.lineTo(cx + R, cy); ctx.moveTo(cx, cy - R); ctx.lineTo(cx, cy + R); ctx.stroke();
    const g = ctx.createConicGradient ? ctx.createConicGradient(ang - .6, cx, cy) : null;
    if (g) { g.addColorStop(0, `rgba(${S},0)`); g.addColorStop(.09, `rgba(${S},.38)`); g.addColorStop(.1, `rgba(${S},0)`);
      ctx.fillStyle = g; ctx.beginPath(); ctx.arc(cx, cy, R, 0, Math.PI * 2); ctx.fill(); }
    for (const p of pts) {
      let d = ((ang - p.a) % (Math.PI * 2) + Math.PI * 2) % (Math.PI * 2);
      if (d < .05) p.v = 1; p.v *= .985;
      const x = cx + Math.cos(p.a) * p.r * R, y = cy + Math.sin(p.a) * p.r * R;
      ctx.shadowColor = `rgb(${S})`; ctx.shadowBlur = p.v * 14 * devicePixelRatio; ctx.fillStyle = `rgba(${P},${.18 + p.v * .82})`; ctx.beginPath(); ctx.arc(x, y, (1.6 + p.v * 2.2) * devicePixelRatio, 0, Math.PI * 2); ctx.fill(); ctx.shadowBlur = 0;
    }
    ang += .012; if (!quieto) requestAnimationFrame(draw);
  }
  draw();
  const t = document.getElementById('atlTyping');
  const L = ['./vigilar --flota vmware,gcp,fisicos', 'csd --medir --version 5', 'healthcheck --produccion --solo-lectura', 'dnf updateinfo list --security', 'echo "仕方がない — no choice, higher control"'];
  let li = 0, ci = 0, del = false;
  (function tick() { const s = L[li];
    if (!del) { t.textContent = s.slice(0, ++ci); if (ci >= s.length) { del = true; return setTimeout(tick, 1600); } }
    else { t.textContent = s.slice(0, --ci); if (ci <= 0) { del = false; li = (li + 1) % L.length; } }
    setTimeout(tick, del ? 20 : 45); })();
})();
// Mostrar / ocultar contraseña y aviso de Bloq Mayús
document.querySelectorAll('[data-ver]').forEach(b => b.addEventListener('click', () => {
  const i = document.getElementById(b.dataset.ver); const v = i.type === 'password'; i.type = v ? 'text' : 'password';
  b.querySelector('i').className = 'bi ' + (v ? 'bi-eye-slash' : 'bi-eye'); i.focus();
}));
document.querySelectorAll('input[type=password]').forEach(i => i.addEventListener('keyup', e => {
  const a = document.getElementById('atlCaps'); if (a && e.getModifierState) a.hidden = !e.getModifierState('CapsLock');
}));
document.querySelectorAll('form[data-cargando]').forEach(f => f.addEventListener('submit', () => {
  const b = f.querySelector('button[type=submit]'); b.disabled = true; b.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>' + f.dataset.cargando;
}));
</script>
<script src="/assets/atalaya.js?v=<?= @filemtime(BASE_PATH . '/public/assets/atalaya.js') ?>"></script>
</body>
</html>
