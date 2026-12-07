<?php
use App\Services\Oscap;
$tab = 'estandares'; $est = $act; $estandares = $lista; require __DIR__ . '/_tabs.php';
$esAdmin = puede('admin');
$faltan = $oscap['falta'] + $oscap['sin_ds'] + $oscap['sin_perfil'] + $oscap['sin_espacio'];
?>
<div class="row g-3">
  <div class="col-xl-8">
    <div class="atl-card">
      <div class="card-header"><i class="bi bi-collection me-2"></i>Estándares disponibles en esta cuenta</div>
      <table class="table table-sm align-middle mb-0 small">
        <thead class="table-light"><tr><th>Estándar</th><th>Motor</th><th>RHEL</th><th class="text-end">Controles</th><th class="text-end">Mediciones</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($lista as $x): $osc = $x['motor'] === 'openscap'; $propio = $x['cuenta_id'] !== null; $vers = json_decode((string) $x['versiones'], true) ?: []; ?>
          <tr class="<?= (int) $x['id'] === (int) $act['id'] ? 'table-primary' : '' ?>">
            <td><b><?= e($x['nombre']) ?></b><?= (int) $x['id'] === (int) $act['id'] ? ' <span class="badge text-bg-primary">en uso</span>' : '' ?>
              <div class="text-body-secondary"><?= $osc ? 'Incluido · perfil <code>' . e($x['perfil']) . '</code>' : 'Importado en zip' . ($x['archivo'] ? ' (' . e($x['archivo']) . ')' : '') . ($x['importado_por'] ? ' por ' . e($x['importado_por']) : '') . ($x['creado_en'] ? ' · ' . fecha($x['creado_en'], true) : '') ?></div>
              <?php if ($x['descripcion']): ?><div class="text-body-secondary fst-italic"><?= e(mb_strimwidth($x['descripcion'], 0, 160, '…')) ?></div><?php endif ?></td>
            <td><span class="badge <?= $osc ? 'text-bg-info' : 'text-bg-primary' ?>"><?= $osc ? 'OpenSCAP' : 'playbook propio' ?></span></td>
            <td><?= e(implode(', ', $vers)) ?></td>
            <td class="text-end"><?= $osc ? '<span class="text-body-secondary" title="Los define el perfil CIS del scap-security-guide de cada servidor">perfil CIS</span>' : (int) $x['controles'] . ' <span class="text-body-secondary">· ' . (int) $x['archivos'] . ' archivos</span>' ?></td>
            <td class="text-end"><?= (int) $x['mediciones'] ?></td>
            <td class="text-end text-nowrap">
              <?php if ((int) $x['id'] !== (int) $act['id']): ?>
                <form method="post" action="/csd/estandar/escoger" class="d-inline"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $x['id'] ?>"><input type="hidden" name="volver" value="/csd"><button class="btn btn-sm btn-outline-primary py-0">Usar</button></form>
              <?php endif ?>
              <?php if ($propio): ?>
                <a class="btn btn-sm btn-outline-secondary py-0" href="/csd/estandar/exportar?id=<?= (int) $x['id'] ?>" title="Descarga el zip (estandar.json, catálogo y playbook vigente) para pasarlo a otra instalación"><i class="bi bi-download"></i> zip</a>
                <?php if ($esAdmin): ?><button type="button" class="btn btn-sm btn-outline-danger py-0" data-bs-toggle="modal" data-bs-target="#mDel" data-id="<?= (int) $x['id'] ?>" data-nombre="<?= e($x['nombre']) ?>" data-med="<?= (int) $x['mediciones'] ?>"><i class="bi bi-trash"></i></button><?php endif ?>
              <?php endif ?>
            </td>
          </tr>
        <?php endforeach ?>
        </tbody>
      </table>
    </div>

    <div class="atl-card mt-3">
      <div class="card-header"><i class="bi bi-cpu me-2"></i>OpenSCAP en los servidores (CIS Nivel 1 y 2)</div>
      <div class="card-body small">
        <div class="d-flex flex-wrap gap-2 mb-2">
          <span class="badge text-bg-success fs-6 fw-normal"><?= $oscap['listo'] ?> listos</span>
          <span class="badge text-bg-danger fs-6 fw-normal"><?= $faltan ?> necesitan OpenSCAP</span>
          <span class="badge text-bg-warning fs-6 fw-normal"><?= $oscap['sin_sudo'] ?> sin acceso o sudo</span>
          <span class="badge text-bg-secondary fs-6 fw-normal"><?= $oscap['sin_validar'] ?> sin validar</span>
          <span class="text-body-secondary align-self-center">de <?= $oscap['total'] ?> medibles</span>
        </div>
        <p class="mb-1">Para escanear con CIS cada servidor necesita <code><?= Oscap::PAQUETES ?></code> (vienen en los repos de RHEL) y el datastream de su versión (<code>/usr/share/xml/scap/ssg/content/ssg-rhel&lt;N&gt;-ds.xml</code>) con el perfil CIS.
          Shikata <b>no instala nada</b>: en «Resultados y medición» escoge un CIS, marca servidores y usa <b>Medir → Solo validar requisitos</b>. Al medir, los que no cumplen salen con el aviso «se necesita OpenSCAP» y no se tocan.</p>
        <p class="mb-0 text-body-secondary">El escaneo es <code>oscap xccdf eval</code> sin remediar, con prioridad baja, en /dev/shm; trae el resultado y borra los temporales.</p>
      </div>
    </div>
  </div>

  <div class="col-xl-4">
    <?php if ($esAdmin): ?>
    <div class="atl-card">
      <div class="card-header"><i class="bi bi-upload me-2"></i>Importar un CSD (zip)</div>
      <form class="card-body" method="post" action="/admin/csd/estandar/importar" enctype="multipart/form-data" id="fImp"><?= csrf_field() ?>
        <input class="form-control form-control-sm mb-2" type="file" name="zip" accept=".zip" required>
        <button class="btn btn-sm btn-primary" id="bImp"><i class="bi bi-upload me-1"></i>Importar y validar</button>
        <div class="form-text">Si la clave ya existe en la cuenta, se reemplaza el catálogo y los archivos que cambiaron quedan como versión nueva (las mediciones se conservan). Se revisa todo antes de guardar: si algo falla, no se importa nada.</div>
      </form>
    </div>
    <?php endif ?>
    <div class="atl-card mt-3">
      <div class="card-header"><i class="bi bi-file-zip me-2"></i>Formato del zip</div>
      <div class="card-body small">
<pre class="small mb-2 bg-body-tertiary p-2 rounded">estandar.json
catalogo/RHEL8.xlsx   (o .csv; uno por versión)
catalogo/RHEL9.xlsx
playbook/site.yml
playbook/tasks/…  files/…  templates/…</pre>
        <p class="mb-1"><code>estandar.json</code>:</p>
<pre class="small mb-2 bg-body-tertiary p-2 rounded">{"clave": "mi-csd-v1",
 "nombre": "CSD Mi Empresa v1",
 "version": "1.0",
 "versiones": [8, 9],
 "fuentes": {"9": {"pass_max": "IZ1.C.5.1.7.1"}}}</pre>
        <ul class="mb-0 ps-3">
          <li>El catálogo usa las columnas del Tech Spec (Section ID, Tipo, Parámetro, Agreed/Recommended, Validar).</li>
          <li><code>fuentes</code> (opcional): de qué control sale cada umbral (días de password, SSH…).</li>
          <li><code>playbook/files/mapa.json</code> (opcional): traduce los ids de las revisiones a los controles del CSD.</li>
          <li>Lo más fácil: <b>exporta uno existente</b> con el botón <i class="bi bi-download"></i> zip y úsalo de plantilla.</li>
        </ul>
      </div>
    </div>
  </div>
</div>

<?php if ($esAdmin): ?>
<div class="modal fade" id="mDel" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content">
<form method="post" action="/admin/csd/estandar/eliminar"><?= csrf_field() ?><input type="hidden" name="id" id="dId">
  <div class="modal-header"><h5 class="modal-title text-danger"><i class="bi bi-trash me-2"></i>Eliminar estándar</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body small">
    <p>Se borra <b id="dNom"></b> con su catálogo, su playbook (todas las versiones), sus umbrales, sus exclusiones y sus <b id="dMed"></b> medición(es). No se puede deshacer; si lo quieres de vuelta, exporta antes el zip.</p>
    <label class="form-label" for="dConf">Para confirmar escribe el nombre exacto:</label>
    <input class="form-control" name="confirmar" id="dConf" autocomplete="off" required>
  </div>
  <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-danger" id="dGo" disabled>Eliminar</button></div>
</form></div></div></div>
<?php endif ?>
<?php ob_start() ?>
<script>
(() => {
  const m = document.getElementById('mDel');
  if (m) {
    let nom = '';
    m.addEventListener('show.bs.modal', e => { const b = e.relatedTarget; nom = b.dataset.nombre;
      document.getElementById('dId').value = b.dataset.id; document.getElementById('dNom').textContent = nom; document.getElementById('dMed').textContent = b.dataset.med;
      document.getElementById('dConf').value = ''; document.getElementById('dGo').disabled = true; });
    document.getElementById('dConf').addEventListener('input', e => document.getElementById('dGo').disabled = e.target.value.trim() !== nom);
  }
  document.getElementById('fImp')?.addEventListener('submit', () => { const b = document.getElementById('bImp'); b.disabled = true; b.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Importando y validando…'; });
})();
</script>
<?php $scripts = ($scripts ?? '') . ob_get_clean() ?>
