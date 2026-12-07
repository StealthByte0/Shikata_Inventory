<?php
use App\Services\CatalogoCsd;
$porFamilia = [];
foreach ($resumen as $r) $porFamilia[CatalogoCsd::familia($r['os'])][] = $r;
$totalCtl = array_sum(array_column($resumen, 'total'));
$tipoBadge = fn(?string $t) => isset(CatalogoCsd::TIPOS[$t])
    ? '<span class="badge text-bg-' . CatalogoCsd::TIPOS[$t][1] . '" title="' . e(CatalogoCsd::TIPOS[$t][0] . ': ' . CatalogoCsd::TIPOS[$t][2]) . '">' . e($t) . '</span>'
    : '<span class="badge text-bg-light">' . e($t) . '</span>';
$conValor = fn(?string $v) => $v !== null && $v !== '' && !in_array(strtolower($v), ['no value to be set', 'none'], true);
?>
<?php if ($validacion): $v = $validacion; ?>
<div class="atl-card mb-3 border-<?= $v['ok'] ? 'success' : 'danger' ?>" id="csdValidacion">
  <div class="card-header d-flex flex-wrap gap-2 align-items-center text-bg-<?= $v['ok'] ? 'success' : 'danger' ?> bg-opacity-10">
    <i class="bi bi-<?= $v['ok'] ? 'check-circle-fill text-success' : 'x-octagon-fill text-danger' ?> fs-5"></i>
    <span><b><?= $v['ok'] ? 'El archivo cumple el formato' : 'El archivo NO cumple el formato' ?></b> · <code><?= e($v['nombre']) ?></code></span>
    <?php if ($v['os']): ?><span class="badge text-bg-secondary ms-auto"><?= e($v['os']) ?> · <?= e($v['version']) ?></span><?php endif ?>
  </div>
  <div class="card-body small">
    <?php foreach ($v['errores'] as $m): ?><div class="text-danger mb-1"><i class="bi bi-x-circle me-1"></i><?= e($m) ?></div><?php endforeach ?>
    <?php foreach ($v['avisos'] as $m): ?><div class="text-warning-emphasis mb-1"><i class="bi bi-exclamation-triangle me-1"></i><?= e($m) ?></div><?php endforeach ?>
    <?php if ($v['total']): ?>
      <div class="row g-3 mt-1">
        <div class="col-lg-5">
          <div class="fw-semibold mb-1">Controles encontrados: <?= (int) $v['total'] ?></div>
          <?php foreach ($v['por_tipo'] as $t => $n): ?><span class="badge text-bg-<?= CatalogoCsd::TIPOS[$t][1] ?? 'light' ?> me-1"><?= e($t) ?> <?= e(CatalogoCsd::TIPOS[$t][0] ?? '¿?') ?>: <?= (int) $n ?></span><?php endforeach ?>
          <?php if ($v['actual']): ?><div class="mt-2 text-body-secondary">Hoy en el catálogo: <b><?= e($v['os']) ?> <?= e($v['actual']['version']) ?></b> con <?= (int) $v['actual']['total'] ?> controles (cargado <?= e($v['actual']['cargado']) ?>). <b>Se reemplazará completo.</b></div>
          <?php elseif ($v['os']): ?><div class="mt-2 text-body-secondary"><?= e($v['os']) ?> no existe todavía en el catálogo: se agregará.</div><?php endif ?>
        </div>
        <div class="col-lg-7">
          <table class="table table-sm mb-0"><thead><tr><th>Columna</th><th></th><th class="text-end">Con dato</th></tr></thead><tbody>
          <?php foreach ($v['columnas'] as $col): ?>
            <tr><td><?= e($col['titulo']) ?><?= $col['obligatoria'] ? ' <span class="text-danger" title="Obligatoria">*</span>' : '' ?></td>
                <td><?= $col['presente'] ? '<i class="bi bi-check-lg text-success"></i>' : ($col['obligatoria'] ? '<i class="bi bi-x-lg text-danger"></i> falta' : '<span class="text-body-secondary">no viene</span>') ?></td>
                <td class="text-end"><?= (int) $col['llenas'] ?> / <?= (int) $v['total'] ?></td></tr>
          <?php endforeach ?></tbody></table>
        </div>
      </div>
      <?php if ($v['muestra']): ?>
      <div class="fw-semibold mt-3 mb-1">Primeros controles</div>
      <table class="table table-sm mb-0"><thead><tr><th>Section ID</th><th>Tipo</th><th>Control</th><th>Recomendado</th></tr></thead><tbody>
      <?php foreach ($v['muestra'] as $m): ?><tr><td><code><?= e($m['section_id']) ?></code></td><td><?= e($m['tipo']) ?></td><td><?= e(mb_strimwidth($m['parametro'], 0, 80, '…')) ?></td><td><?= e(mb_strimwidth($m['recomendado'], 0, 60, '…')) ?></td></tr><?php endforeach ?>
      </tbody></table>
      <?php endif ?>
    <?php endif ?>
    <div class="d-flex gap-2 mt-3">
      <?php if ($v['ok']): ?>
        <form method="post" action="/admin/csd/catalogo" class="m-0"><?= csrf_field() ?><input type="hidden" name="token" value="<?= e($v['token']) ?>">
          <button class="btn btn-success btn-sm"><i class="bi bi-cloud-arrow-up me-1"></i>Cargar <?= (int) $v['total'] ?> controles de <?= e($v['os']) ?> al catálogo</button></form>
      <?php endif ?>
      <a href="/csd/catalogo#csdCarga" class="btn btn-outline-secondary btn-sm"><?= $v['ok'] ? 'Cancelar' : 'Elegir otro archivo' ?></a>
    </div>
  </div>
</div>
<?php endif ?>

<div class="atl-card mb-3">
  <div class="card-header d-flex flex-wrap gap-2 align-items-center">
    <span><i class="bi bi-journal-check me-2"></i>Catálogo CSD <small class="text-body-secondary">definición oficial de controles por plataforma y versión</small></span>
    <span class="badge text-bg-secondary ms-auto"><?= number_format($totalCtl) ?> controles · <?= count($resumen) ?> plataformas</span>
  </div>
  <div class="card-body small text-body-secondary pb-2">
    Es la base contra la que se evalúa cada servidor: el escaneo CSD v5 se compara contra estos controles por <code>Section ID</code>.
    Tipos: <?php foreach (CatalogoCsd::TIPOS as $k => [$t, $c, $x]): ?><span class="badge text-bg-<?= $c ?> me-1" title="<?= e($x) ?>"><?= $k ?></span><?= e($t) ?><?= $k !== 'P' ? ' · ' : '' ?><?php endforeach ?>.
    «Agreed to Value» es el valor acordado con el cliente cuando difiere del recomendado.
  </div>
  <?php if (!$resumen): ?>
    <div class="p-4 text-body-secondary"><i class="bi bi-inbox me-1"></i>El catálogo está vacío. <?= puede('admin') ? 'Carga cada plataforma con su Excel oficial del CSD en <a href="#csdCarga">«Cargar o actualizar una plataforma»</a>, abajo. Empieza por las que usa la cuenta (p. ej. <code>RHEL8_v5.0_20260224.xlsx</code>).' : 'Pídele a un administrador que lo cargue.' ?></div>
  <?php else: ?>
  <div class="row g-3 px-3 pb-3">
    <?php foreach ($porFamilia as $fam => $filas): ?>
    <div class="col-12 col-xl-4">
      <div class="fw-semibold small text-uppercase text-body-secondary mb-1"><?= e($fam) ?></div>
      <div class="list-group">
        <?php foreach ($filas as $r): ?>
        <a href="/csd/catalogo?os=<?= e(urlencode($r['os'])) ?>" class="list-group-item list-group-item-action d-flex align-items-center gap-2 py-2 <?= $r['os'] === $os ? 'active' : '' ?>">
          <b class="me-1"><?= e($r['os']) ?></b>
          <small class="<?= $r['os'] === $os ? '' : 'text-body-secondary' ?> text-truncate" title="<?= e($r['version']) ?> · cargado <?= e($r['cargado']) ?>"><?= e($r['version']) ?></small>
          <span class="ms-auto text-nowrap small">
            <span class="badge text-bg-success" title="Health check"><?= (int) $r['s'] ?></span>
            <?php if ($r['b']): ?><span class="badge text-bg-warning" title="Baseline"><?= (int) $r['b'] ?></span><?php endif ?>
            <span class="badge text-bg-info" title="Informativo"><?= (int) $r['i'] ?></span>
            <b class="ms-1"><?= (int) $r['total'] ?></b>
          </span>
        </a>
        <?php endforeach ?>
      </div>
    </div>
    <?php endforeach ?>
  </div>
  <?php endif ?>
</div>

<?php if ($os): ?>
<div class="atl-card mb-3">
  <div class="card-header d-flex flex-wrap gap-2 align-items-center">
    <span><i class="bi bi-list-check me-2"></i>Controles de <b><?= e($os) ?></b></span>
    <div class="btn-group btn-group-sm ms-2" role="group" aria-label="Filtrar por tipo">
      <a class="btn btn-outline-secondary <?= $tipo === '' ? 'active' : '' ?>" href="/csd/catalogo?os=<?= e(urlencode($os)) ?>">Todos</a>
      <?php foreach (CatalogoCsd::TIPOS as $k => [$t]): ?>
        <a class="btn btn-outline-secondary <?= $tipo === $k ? 'active' : '' ?>" href="/csd/catalogo?<?= e(http_build_query(['os' => $os, 'tipo' => $k])) ?>"><?= e($t) ?></a>
      <?php endforeach ?>
    </div>
    <a class="btn btn-sm btn-outline-success ms-auto" href="/csd/catalogo?<?= e(http_build_query(['os' => $os, 'tipo' => $tipo, 'exportar' => 1])) ?>"><i class="bi bi-filetype-csv me-1"></i>CSV completo</a>
    <?php if (puede('admin')): $actualOs = array_values(array_filter($resumen, fn($r) => $r['os'] === $os))[0] ?? null; ?>
      <button type="button" class="btn btn-sm btn-outline-danger" data-bs-toggle="modal" data-bs-target="#csdEliminar"><i class="bi bi-trash3 me-1"></i>Eliminar <?= e($os) ?></button>
    <?php endif ?>
  </div>
  <table class="table table-sm table-hover align-middle mb-0 small atl-dt" data-pagina="50">
    <thead class="table-light"><tr><th>Section ID</th><th>Tipo</th><th>Sección</th><th>Control</th><th>Recomendado</th><th>Agreed to Value</th><th>CIS</th></tr></thead>
    <tbody>
    <?php foreach ($controles as $c): $difiere = $conValor($c['acordado']) && trim((string) $c['acordado']) !== trim((string) $c['recomendado']); ?>
      <tr data-href="/csd/catalogo/control?id=<?= (int) $c['id'] ?>" style="cursor:pointer">
        <td class="text-nowrap"><code><?= e($c['section_id']) ?></code></td>
        <td data-order="<?= e($c['tipo']) ?>"><?= $tipoBadge($c['tipo']) ?></td>
        <td class="text-body-secondary" style="max-width:16rem"><?= e(mb_strimwidth((string) $c['heading'], 0, 70, '…')) ?></td>
        <td style="max-width:24rem"><?= e($c['parametro']) ?></td>
        <td style="max-width:18rem"><?= e(mb_strimwidth((string) $c['recomendado'], 0, 90, '…')) ?></td>
        <td style="max-width:18rem"><?= $conValor($c['acordado']) ? ($difiere ? '<i class="bi bi-pencil-square text-warning me-1" title="Difiere del recomendado"></i>' : '') . e(mb_strimwidth((string) $c['acordado'], 0, 90, '…')) : '<span class="text-body-secondary">—</span>' ?></td>
        <td class="text-nowrap text-body-secondary"><?= e($c['cis_id']) ?></td>
      </tr>
    <?php endforeach ?>
    </tbody>
  </table>
  <?php if (!$controles): ?><div class="p-4 text-body-secondary">Sin controles para ese filtro.</div><?php endif ?>
</div>
<?php endif ?>



<?php if ($os && puede('admin')): ?>
<div class="modal fade" id="csdEliminar" tabindex="-1" aria-labelledby="csdEliminarT" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
    <form method="post" action="/admin/csd/catalogo/eliminar"><?= csrf_field() ?><input type="hidden" name="os" value="<?= e($os) ?>">
      <div class="modal-header"><h5 class="modal-title" id="csdEliminarT"><i class="bi bi-trash3 text-danger me-2"></i>Eliminar <?= e($os) ?> del catálogo</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button></div>
      <div class="modal-body small">
        <p>Se borrarán los <b><?= (int) ($actualOs['total'] ?? 0) ?> controles</b> de <b><?= e($os) ?></b> versión <code><?= e($actualOs['version'] ?? '') ?></code>. Las demás plataformas no se tocan.</p>
        <p class="text-body-secondary">Para volver a tenerla hay que cargar otra vez su Excel en «Cargar o actualizar una plataforma».</p>
        <label class="form-label" for="csdConfirmar">Escribe <code><?= e($os) ?></code> para confirmar</label>
        <input name="confirmar" id="csdConfirmar" class="form-control form-control-sm font-monospace" autocomplete="off" required data-esperado="<?= e($os) ?>">
      </div>
      <div class="modal-footer"><button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button>
        <button class="btn btn-sm btn-danger" id="csdEliminarBtn" disabled><i class="bi bi-trash3 me-1"></i>Eliminar <?= e($os) ?></button></div>
    </form>
  </div></div>
</div>
<script>
(() => { const i = document.getElementById('csdConfirmar'), b = document.getElementById('csdEliminarBtn');
  i.addEventListener('input', () => { b.disabled = i.value.trim() !== i.dataset.esperado; });
  document.getElementById('csdEliminar').addEventListener('shown.bs.modal', () => i.focus()); })();
</script>
<?php endif ?>

<?php if (puede('admin')): ?>
<div class="atl-card" id="csdCarga">
  <div class="card-header"><i class="bi bi-upload me-2"></i>Cargar o actualizar una plataforma del catálogo</div>
  <div class="card-body">
    <div class="row g-4">
      <div class="col-lg-6">
        <form method="post" action="/admin/csd/catalogo/validar" enctype="multipart/form-data" id="csdForm"><?= csrf_field() ?>
          <label class="form-label small fw-semibold" for="csdArchivo">Archivo (.xlsx o .csv)</label>
          <input type="file" name="archivo" id="csdArchivo" accept=".xlsx,.csv" class="form-control form-control-sm" required>
          <div id="csdNombre" class="small mt-2 text-body-secondary"><i class="bi bi-info-circle me-1"></i>Elige el archivo; el nombre se revisa al momento.</div>
          <div class="row g-2 mt-1">
            <div class="col-5"><label class="form-label small mb-0">Plataforma</label><input id="csdOs" class="form-control form-control-sm font-monospace" readonly placeholder="del nombre"></div>
            <div class="col-7"><label class="form-label small mb-0">Versión</label><input id="csdVer" class="form-control form-control-sm font-monospace" readonly placeholder="del nombre"></div>
          </div>
          <button class="btn btn-primary btn-sm mt-3" id="csdValidar" disabled><i class="bi bi-clipboard-check me-1"></i>Validar archivo</button>
          <div class="form-text">Validar no cambia nada: revisa el contenido y te muestra qué se cargaría. La carga se confirma en el siguiente paso.</div>
        </form>
      </div>
      <div class="col-lg-6 small">
        <div class="p-3 rounded border bg-body-tertiary">
          <div class="fw-semibold mb-1"><i class="bi bi-file-earmark-ruled me-1"></i>Cómo debe llamarse</div>
          <code class="fs-6">PLATAFORMA_vX.Y_ETIQUETA.xlsx</code>
          <ul class="mb-2 mt-1 ps-3">
            <li><b>PLATAFORMA</b> en mayúsculas, sin espacios: <?= implode(', ', array_map(fn($p) => '<code>' . e($p) . '</code>', array_keys(CatalogoCsd::PLATAFORMAS))) ?>.</li>
            <li><b>vX.Y</b>: versión del CSD (<code>v5.0</code>), y opcionalmente una etiqueta con la fecha o revisión del documento.</li>
            <li>Separado con <code>_</code>, sin espacios ni acentos; extensión <code>.xlsx</code> o <code>.csv</code>.</li>
          </ul>
          <div class="mb-2">Ejemplos: <?= implode(' ', array_map(fn($x) => '<code class="me-1">' . e($x) . '</code>', CatalogoCsd::EJEMPLOS)) ?></div>
          <div class="text-body-secondary mb-3">Ej. el oficial <i>«CSD_v5.0_RHEL 9 v2- Final.xlsx»</i> se renombra a <code>RHEL9_v5.0_v2.xlsx</code>.</div>
          <div class="fw-semibold mb-1"><i class="bi bi-table me-1"></i>Qué debe traer</div>
          <ul class="mb-2 ps-3">
            <li>El Excel <b>oficial del CSD</b> con la hoja <code>Tech Spec Main Body</code> (no le cambies el nombre). Un <code>.xls</code> viejo hay que guardarlo antes como <code>.xlsx</code>.</li>
            <li>O esa misma hoja exportada a <code>.csv</code> (UTF-8).</li>
            <li>El encabezado en las primeras 15 filas, con estas columnas (<span class="text-danger">*</span> = obligatoria):
              <?= implode(' · ', array_map(fn($c) => e($c[0]) . ($c[1] ? '<span class="text-danger">*</span>' : ''), CatalogoCsd::COLUMNAS)) ?>.</li>
            <li>Cada control con un Section ID como <code>IZ1.C.5.1.4.2</code> (Linux) o <code>E1.C.1.1</code> (AIX); los renglones sin ID se ignoran.</li>
          </ul>
          <div class="text-body-secondary"><i class="bi bi-arrow-repeat me-1"></i>Cargar una plataforma <b>reemplaza completa</b> su versión anterior; las demás plataformas no se tocan.</div>
        </div>
      </div>
    </div>
  </div>
</div>
<script>
(() => {
  const re = /^([A-Z][A-Z0-9]{1,14})_(v\d+\.\d+(?:_[A-Za-z0-9.\-]+)?)\.(xlsx|csv)$/;   // = CatalogoCsd::RE_ARCHIVO
  const conocidas = <?= json_encode(array_keys(CatalogoCsd::PLATAFORMAS)) ?>;
  const inp = document.getElementById('csdArchivo'), msg = document.getElementById('csdNombre'), btn = document.getElementById('csdValidar');
  const os = document.getElementById('csdOs'), ver = document.getElementById('csdVer');
  const pinta = (ok, html) => { msg.className = 'small mt-2 ' + (ok === true ? 'text-success' : ok === false ? 'text-danger' : 'text-warning-emphasis'); msg.innerHTML = html; };
  const esc = s => s.replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
  inp.addEventListener('change', () => {
    const f = inp.files[0]; os.value = ver.value = ''; btn.disabled = true;
    if (!f) return pinta(null, 'Elige el archivo.');
    const n = f.name, m = n.match(re);
    if (!m) {
      const pista = /\.xls$/i.test(n) ? 'es un .xls viejo: guárdalo como .xlsx'
        : / /.test(n) ? 'tiene espacios'
        : !/\.(xlsx|csv)$/.test(n) ? 'la extensión debe ser .xlsx o .csv'
        : !/^[A-Z][A-Z0-9]+_/.test(n) ? 'debe empezar con la plataforma en MAYÚSCULAS y "_" (RHEL8_, AIX72_…)'
        : !/_v\d+\.\d+/.test(n) ? 'falta la versión del CSD después de la plataforma (v5.0)'
        : 'no respeta PLATAFORMA_vX.Y_ETIQUETA';
      return pinta(false, `<i class="bi bi-x-circle me-1"></i><code>${esc(n)}</code> no cumple: ${pista}. Ejemplo: <code>RHEL8_v5.0_20260224.xlsx</code>`);
    }
    os.value = m[1]; ver.value = m[2]; btn.disabled = false;
    if (f.size > 20 * 1024 * 1024) return pinta(false, '<i class="bi bi-x-circle me-1"></i>Pesa más de 20 MB; no parece un CSD.'), (btn.disabled = true);
    if (!conocidas.includes(m[1])) return pinta('aviso', `<i class="bi bi-exclamation-triangle me-1"></i>El nombre cumple, pero <b>${esc(m[1])}</b> es una plataforma nueva. Revisa que esté bien escrita.`);
    pinta(true, `<i class="bi bi-check-circle me-1"></i>El nombre cumple: <b>${esc(m[1])}</b> versión <b>${esc(m[2])}</b>. Ahora valida el contenido.`);
  });
  document.getElementById('csdForm').addEventListener('submit', () => { btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Validando…'; });
})();
</script>
<?php endif ?>
<script>
document.querySelectorAll('tr[data-href]').forEach(tr => tr.addEventListener('click', ev => { if (!ev.target.closest('a,button')) location.href = tr.dataset.href; }));
</script>
