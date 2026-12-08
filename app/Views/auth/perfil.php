<?php use App\Core\Auth; $r = Auth::ROLES[$u['rol']]; ?>
<div class="row g-4">
  <div class="col-lg-4">
    <div class="atl-card p-4 text-center h-100">
      <div class="atl-foto mb-3">
        <?= avatar($u, 'xl') ?>
        <label class="atl-foto-btn" for="fotoArchivo" title="Cambiar foto"><i class="bi bi-camera-fill"></i></label>
        <input type="file" id="fotoArchivo" accept="image/jpeg,image/png,image/webp" hidden>
      </div>
      <?php if ($u['foto']): ?>
        <form method="post" action="/perfil/foto/quitar" class="mb-2" data-confirma="¿Quitar tu foto de perfil?"><?= csrf_field() ?>
          <button class="btn btn-link btn-sm text-danger p-0"><i class="bi bi-trash3 me-1"></i>Quitar foto</button></form>
      <?php else: ?><div class="small text-body-secondary mb-2">Haz clic en la cámara para poner una foto</div><?php endif ?>
      <h4 class="fw-bold mb-0"><?= e($u['nombre']) ?></h4>
      <div class="text-body-secondary mb-2"><?= e($u['usuario']) ?></div>
      <span class="atl-rol <?= e($u['rol']) ?>"><i class="bi bi-person-badge"></i><?= e($r[0]) ?></span>
      <p class="text-body-secondary small mt-3 mb-0"><?= e($r[1]) ?></p>
      <hr>
      <div class="small text-body-secondary text-start">
        <div><i class="bi bi-clock me-2"></i>Último acceso: <b><?= fecha($u['ultimo_acceso'], true) ?></b></div>
        <div><i class="bi bi-calendar-plus me-2"></i>Cuenta creada: <b><?= fecha($u['creado_en']) ?></b></div>
      </div>
    </div>
  </div>
  <div class="col-lg-8">
    <div class="atl-card mb-4">
      <div class="card-header"><i class="bi bi-person-lines-fill me-2"></i>Mis datos</div>
      <form method="post" action="/perfil/guardar" class="p-3">
        <?= csrf_field() ?>
        <div class="row g-3">
          <div class="col-md-6"><label class="form-label">Nombre</label><input class="form-control" name="nombre" value="<?= e($u['nombre']) ?>" required></div>
          <div class="col-md-6"><label class="form-label">Correo</label><input class="form-control" type="email" name="correo" value="<?= e($u['correo']) ?>"></div>
        </div>
        <button class="btn btn-primary mt-3"><i class="bi bi-check2 me-1"></i>Guardar</button>
      </form>
    </div>
    <?php if (($u['origen'] ?? 'local') === 'sso'): ?>
    <div class="atl-card mb-4" id="password"><div class="p-3 small"><i class="bi bi-person-badge me-1"></i>Entras con <b>inicio de sesión único (SSO)</b>: tu contraseña y tu MFA se administran en el proveedor de identidad de tu empresa, no en Shikata.</div></div>
    <?php else: ?>
    <div class="atl-card mb-4" id="password">
      <div class="card-header"><i class="bi bi-shield-lock me-2"></i>Cambiar contraseña
        <?php if ((int) $u['cambiar_pass']): ?><span class="badge text-bg-warning ms-2">obligatorio: tienes una contraseña temporal</span><?php endif ?></div>
      <form method="post" action="/perfil/password" class="p-3">
        <?= csrf_field() ?>
        <div class="row g-3">
          <div class="col-md-4"><label class="form-label">Contraseña actual</label><input class="form-control" type="password" name="actual" autocomplete="current-password" required></div>
          <div class="col-md-4"><label class="form-label">Nueva</label><input class="form-control" type="password" name="password" autocomplete="new-password" data-medidor="medP" required>
            <div class="atl-medidor" id="medP"><span></span></div><small class="text-body-secondary"></small></div>
          <div class="col-md-4"><label class="form-label">Repítela</label><input class="form-control" type="password" name="password2" autocomplete="new-password" required></div>
        </div>
        <p class="small text-body-secondary mt-2 mb-0"><i class="bi bi-info-circle me-1"></i>Mínimo 12 caracteres y 3 de: minúsculas, mayúsculas, números, símbolos.</p>
        <button class="btn btn-primary mt-3"><i class="bi bi-key me-1"></i>Cambiar contraseña</button>
      </form>
    </div>
    <?php endif ?>
    <div class="atl-card">
      <div class="card-header"><i class="bi bi-clock-history me-2"></i>Mi actividad reciente</div>
      <div class="table-responsive"><table class="table table-sm mb-0">
        <thead><tr><th>Fecha</th><th>Evento</th><th>Detalle</th><th>IP</th></tr></thead><tbody>
        <?php foreach ($accesos as $a): ?><tr><td class="nowrap"><?= fecha($a['fecha'], true) ?></td><td><?= e($a['evento']) ?></td><td><?= e($a['detalle']) ?></td><td><code><?= e($a['ip']) ?></code></td></tr><?php endforeach ?>
        </tbody></table></div>
    </div>
  </div>
</div>

<div class="modal fade" id="fotoModal" tabindex="-1" aria-labelledby="fotoModalT" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered"><div class="modal-content atl-card">
    <div class="modal-header"><h5 class="modal-title fw-bold" id="fotoModalT"><i class="bi bi-person-bounding-box me-2"></i>Ajusta tu foto</h5>
      <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button></div>
    <div class="modal-body text-center">
      <div class="atl-recorte" id="recorte"><canvas id="fotoCanvas" width="512" height="512"></canvas></div>
      <p class="small text-body-secondary mt-2 mb-2"><i class="bi bi-arrows-move me-1"></i>Arrastra para encuadrar · usa la barra para acercar</p>
      <div class="d-flex align-items-center gap-2 px-4"><i class="bi bi-zoom-out"></i>
        <input type="range" class="form-range" id="fotoZoom" min="1" max="3" step="0.01" value="1"><i class="bi bi-zoom-in"></i></div>
    </div>
    <div class="modal-footer">
      <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button>
      <form method="post" action="/perfil/foto" enctype="multipart/form-data" id="fotoForm"><?= csrf_field() ?>
        <button type="submit" class="btn btn-primary"><i class="bi bi-check2 me-1"></i>Guardar foto</button></form>
    </div>
  </div></div>
</div>
<script>
(function () {
  const inp = document.getElementById('fotoArchivo'), cv = document.getElementById('fotoCanvas'), ctx = cv.getContext('2d');
  const zoom = document.getElementById('fotoZoom'), form = document.getElementById('fotoForm');
  let img = null, z = 1, ox = 0, oy = 0, drag = null, modal = null;
  function dibujar() {
    if (!img) return;
    const base = Math.max(cv.width / img.width, cv.height / img.height) * z;
    const w = img.width * base, h = img.height * base;
    ox = Math.min(0, Math.max(cv.width - w, ox)); oy = Math.min(0, Math.max(cv.height - h, oy));
    ctx.fillStyle = '#0f172a'; ctx.fillRect(0, 0, cv.width, cv.height); ctx.drawImage(img, ox, oy, w, h);
  }
  inp.addEventListener('change', () => {
    const f = inp.files[0]; if (!f) return;
    if (!/^image\/(jpeg|png|webp)$/.test(f.type)) { alert('Solo JPG, PNG o WebP.'); return; }
    if (f.size > 15 * 1024 * 1024) { alert('La imagen es demasiado grande (máx. 15 MB).'); return; }
    const url = URL.createObjectURL(f), i = new Image();
    i.onload = () => { img = i; z = 1; zoom.value = 1;
      const base = Math.max(cv.width / i.width, cv.height / i.height);
      ox = (cv.width - i.width * base) / 2; oy = (cv.height - i.height * base) / 2; dibujar();
      modal = modal || new bootstrap.Modal('#fotoModal'); modal.show(); URL.revokeObjectURL(url); };
    i.onerror = () => alert('No se pudo leer la imagen.');
    i.src = url; inp.value = '';
  });
  zoom.addEventListener('input', () => {
    const c = cv.width / 2, prev = z; z = +zoom.value;
    ox = c - (c - ox) * z / prev; oy = c - (c - oy) * z / prev; dibujar();
  });
  const pos = e => { const r = cv.getBoundingClientRect(), k = cv.width / r.width; const p = e.touches ? e.touches[0] : e; return [p.clientX * k, p.clientY * k]; };
  const ini = e => { drag = pos(e); e.preventDefault(); };
  const mov = e => { if (!drag) return; const [x, y] = pos(e); ox += x - drag[0]; oy += y - drag[1]; drag = [x, y]; dibujar(); e.preventDefault(); };
  cv.addEventListener('mousedown', ini); cv.addEventListener('touchstart', ini, { passive: false });
  addEventListener('mousemove', mov); cv.addEventListener('touchmove', mov, { passive: false });
  addEventListener('mouseup', () => drag = null); addEventListener('touchend', () => drag = null);
  form.addEventListener('submit', e => {
    e.preventDefault(); if (!img) return;
    const out = document.createElement('canvas'); out.width = out.height = 256;
    out.getContext('2d').drawImage(cv, 0, 0, 256, 256);
    const btn = form.querySelector('button'); btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Guardando…';
    out.toBlob(b => {
      const fd = new FormData(form); fd.append('foto', b, 'foto.jpg');
      fetch('/perfil/foto', { method: 'POST', body: fd }).then(() => location.reload()).catch(() => { btn.disabled = false; alert('No se pudo subir la foto.'); });
    }, 'image/jpeg', 0.9);
  });
})();
</script>
