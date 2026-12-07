<form method="post" action="/admin/cuentas/guardar" class="atl-card p-4" style="max-width:820px">
  <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $c['id'] ?>">
  <div class="row g-3">
    <div class="col-md-6"><label class="form-label">Nombre</label><input class="form-control" name="nombre" value="<?= e($c['nombre']) ?>" required maxlength="60" autofocus></div>
    <div class="col-md-2"><label class="form-label">Color</label><input type="color" class="form-control form-control-color w-100" name="color" value="<?= e($c['color']) ?>"></div>
    <div class="col-md-4 d-flex align-items-end"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="activa" id="activa" <?= $c['activa'] ? 'checked' : '' ?>><label class="form-check-label" for="activa">Activa</label></div></div>
    <div class="col-12"><label class="form-label">Imagen de la cuenta <span class="text-body-secondary small">(opcional: logo o ícono del cliente/proyecto)</span></label>
      <div class="d-flex align-items-center gap-3">
        <div id="logoVista" class="atl-logo-vista"><?php if (!empty($c['logo'])): ?><img src="<?= e($c['logo']) ?>" alt=""><?php else: ?><i class="bi bi-buildings" style="color:<?= e($c['color']) ?>"></i><?php endif ?></div>
        <div class="flex-grow-1">
          <input type="file" class="form-control" id="logoArchivo" accept="image/png,image/jpeg,image/webp,image/gif">
          <input type="hidden" name="logo" id="logoDato"><input type="hidden" name="logo_quitar" id="logoQuitar" value="">
          <div class="form-text">PNG, JPG, WebP o GIF. Se reduce sola a 128 px al elegirla. Sale como ícono chiquito arriba, junto al nombre de la cuenta.
            <a href="#" id="logoBorrar" class="ms-1 <?= empty($c['logo']) ? 'd-none' : '' ?>"><i class="bi bi-x-circle me-1"></i>Quitar imagen</a></div>
          <div class="text-danger small d-none" id="logoError"></div>
        </div>
      </div>
    </div>
    <div class="col-12"><label class="form-label">Descripción</label><input class="form-control" name="descripcion" value="<?= e($c['descripcion']) ?>" maxlength="300"></div>
    <div class="col-12"><label class="form-label"><i class="bi bi-shield-exclamation text-danger me-1"></i>Sitios de producción</label>
      <input class="form-control" name="sitios_prod" value="<?= e($c['sitios_prod'] ?? '') ?>" maxlength="1000" placeholder="Ej. DC-Principal, Sitio-Norte">
      <div class="form-text">Datacenters de VMware (o el «sitio» del servidor) que son producción, separados por coma. Sus servidores salen con la marca <span class="badge text-bg-danger">PROD</span> y medirlos pide autorización. También cuentan como producción los servidores con entorno «Producción» y las VMs de GCP con ambiente de producción.</div></div>
    <div class="col-12" data-tour="usuarios"><label class="form-label">Usuarios con acceso</label>
      <div class="row g-2">
      <?php foreach ($usuarios as $u): ?>
        <div class="col-md-4"><div class="form-check"><input class="form-check-input" type="checkbox" name="usuarios[]" value="<?= $u['id'] ?>" id="u<?= $u['id'] ?>" <?= $u['asignado'] ? 'checked' : '' ?> <?= $u['activo'] ? '' : 'disabled' ?>>
          <label class="form-check-label" for="u<?= $u['id'] ?>"><?= e($u['usuario']) ?> <span class="atl-rol <?= $u['rol'] ?>"><?= e($u['rol']) ?></span></label></div></div>
      <?php endforeach ?>
      </div>
      <div class="form-text">Los administradores ven todas las cuentas aunque no estén marcados.</div>
    </div>
  </div>
  <div class="mt-4"><button class="btn btn-primary"><i class="bi bi-check2 me-1"></i>Guardar</button> <a class="btn btn-link" href="/admin/cuentas">Cancelar</a></div>
</form>

<style>
.atl-logo-vista{width:64px;height:64px;border-radius:.5rem;border:1px solid var(--bs-border-color);display:flex;align-items:center;justify-content:center;background:var(--bs-tertiary-bg);flex:none;overflow:hidden}
.atl-logo-vista img{width:100%;height:100%;object-fit:contain}
.atl-logo-vista i{font-size:1.8rem}
</style>
<script>
(() => {
  const arch = document.getElementById('logoArchivo'), dato = document.getElementById('logoDato'), quitar = document.getElementById('logoQuitar'),
        vista = document.getElementById('logoVista'), borrar = document.getElementById('logoBorrar'), err = document.getElementById('logoError'),
        original = vista.innerHTML;
  const fallo = t => { err.textContent = t; err.classList.remove('d-none'); arch.value = ''; dato.value = ''; };
  arch.addEventListener('change', () => {
    err.classList.add('d-none');
    const f = arch.files[0]; if (!f) { dato.value = ''; vista.innerHTML = original; return; }
    if (!/^image\/(png|jpeg|webp|gif)$/.test(f.type)) return fallo('Formato no soportado: usa PNG, JPG, WebP o GIF.');
    if (f.size > 10 * 1024 * 1024) return fallo('La imagen pesa más de 10 MB.');
    const url = URL.createObjectURL(f), img = new Image();
    img.onload = () => {
      // Se reduce en el navegador a 128 px (lado mayor) y se guarda como PNG: el servidor no necesita GD
      const lado = 128, k = Math.min(1, lado / Math.max(img.width, img.height)),
            w = Math.max(1, Math.round(img.width * k)), h = Math.max(1, Math.round(img.height * k)),
            cv = Object.assign(document.createElement('canvas'), {width: w, height: h});
      const cx = cv.getContext('2d'); cx.imageSmoothingQuality = 'high'; cx.drawImage(img, 0, 0, w, h);
      URL.revokeObjectURL(url);
      dato.value = cv.toDataURL('image/png'); quitar.value = '';
      vista.innerHTML = ''; vista.appendChild(Object.assign(new Image(), {src: dato.value, alt: ''}));
      borrar.classList.remove('d-none');
    };
    img.onerror = () => { URL.revokeObjectURL(url); fallo('No se pudo leer la imagen.'); };
    img.src = url;
  });
  borrar.addEventListener('click', ev => {
    ev.preventDefault(); arch.value = ''; dato.value = ''; quitar.value = '1'; err.classList.add('d-none');
    vista.innerHTML = '<i class="bi bi-buildings" style="color:' + document.querySelector('[name=color]').value + '"></i>';
    borrar.classList.add('d-none');
  });
})();
</script>
