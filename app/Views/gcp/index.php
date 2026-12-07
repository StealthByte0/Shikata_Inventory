<?php
use App\Services\Gcp;
$lnk = fn(array $c) => '/gcp' . (($qs = http_build_query(array_filter(array_merge(['ambiente' => $f['ambiente'], 'familia' => $f['familia'] === '' ? 'todas' : ($f['familia'] === 'linux' ? '' : $f['familia']), 'estado' => $f['estado'], 'gke' => $f['gke'] ? 1 : '', 'ver' => $f['ver'] === 'desaparecidas' ? 'desaparecidas' : '', 'vista' => $vista === 'reporte' ? 'reporte' : '', 'ssh' => $f['ssh'], 'clase' => $f['clase']], $c), fn($v) => $v !== '' && $v !== null))) !== '' ? '?' . e($qs) : '');
// Por defecto la vista abre en Linux (familia sin parámetro); «Todos» viaja como familia=todas
$chip = fn(string $txt, ?int $n, bool $act, string $href, string $extra = '') => '<a href="' . $href . '" class="btn btn-sm py-0 ' . ($act ? 'btn-primary' : 'btn-outline-secondary') . '">' . $extra . e($txt) . ($n !== null ? ' <span class="badge rounded-pill ' . ($act ? 'text-bg-light' : 'text-bg-secondary') . '">' . $n . '</span>' : '') . '</a>';
$fam = ['linux' => ['Linux', 'ubuntu'], 'windows' => ['Windows', 'windows'], 'otro' => ['Otro / sin licencia', 'question-circle']];
$est = ['RUNNING' => 'success', 'TERMINATED' => 'secondary', 'STOPPING' => 'warning', 'SUSPENDED' => 'warning', 'STAGING' => 'info', 'PROVISIONING' => 'info'];
?>
<style>
  /* VM en la que ya entró un usuario SSH: fila en verde */
  tr.atl-ssh-ok > td { --bs-table-bg-state: rgba(25, 135, 84, .14); }
  tr.atl-ssh-ok > td:first-child { box-shadow: inset 4px 0 0 var(--bs-success); }
</style>
<?php if (!$conexiones): ?>
<div class="atl-card p-4 text-center">
  <i class="bi bi-google fs-1 text-info"></i>
  <h5 class="mt-2">Todavía no hay una conexión a Google Cloud</h5>
  <p class="text-body-secondary mb-3">Agrega el alcance (la organización, una carpeta o un proyecto) y Shikata trae todas las VMs en una sola consulta de solo lectura (Cloud Asset Inventory).</p>
  <?php if (puede('operador')): ?><a class="btn btn-primary" href="/conexiones/gcp/editar"><i class="bi bi-plus-lg me-1"></i>Agregar conexión a GCP</a><?php endif ?>
</div>
<?php else: ?>
<div class="d-flex flex-wrap gap-2 mb-3 align-items-center small">
  <?php foreach ($conexiones as $c): ?>
    <span class="badge text-bg-light border fw-normal py-2 px-3 d-inline-flex flex-wrap align-items-center gap-1 text-start"><i class="bi bi-google me-1 text-info"></i><b><?= e($c['nombre']) ?></b> · <code><?= e($c['alcance']) ?></code> ·
      <?= $c['ultimo_estado'] === 'error' ? '<span class="text-danger" title="' . e($c['ultimo_error']) . '"><i class="bi bi-x-circle"></i> error</span>' : ($c['ultimo_barrido'] ? (int) $c['ultimo_total'] . ' instancias · ' . fecha($c['ultimo_barrido'], true) : 'sin barrer') ?>
      · <span data-gses="<?= (int) $c['id'] ?>"></span>
      <button type="button" class="gSesBtn btn btn-sm py-0 ms-1 d-none" data-id="<?= (int) $c['id'] ?>" data-cuenta="<?= e($c['cuenta_google']) ?>"></button></span>
  <?php endforeach ?>
  <?php if (puede('operador')): ?>
  <form method="post" action="/corridas/lanzar" class="ms-auto"><?= csrf_field() ?><input type="hidden" name="tipo" value="gcp">
    <div class="btn-group btn-group-sm">
      <button class="btn btn-primary" title="Trae la lista de VMs y escanea por IAP las Linux de los ambientes habilitados"><i class="bi bi-arrow-repeat me-1"></i>Barrer GCP ahora</button>
      <button class="btn btn-outline-primary" name="reintentar" value="1" title="Igual, pero también reintenta las VMs que rechazaron la contraseña en las últimas 24 h (1 intento más en cada una)"><i class="bi bi-key me-1"></i>…y reintentar rechazadas</button>
    </div></form>
  <?php endif ?>
</div>
<?php foreach ($conexiones as $c): if ($c['ultimo_estado'] === 'error'): ?><div class="alert alert-danger small py-2"><i class="bi bi-exclamation-triangle me-1"></i><b><?= e($c['nombre']) ?>:</b> <?= e($c['ultimo_error']) ?></div><?php endif; endforeach ?>

<div class="atl-card">
  <div class="card-header d-flex flex-wrap gap-2 align-items-center">
    <?php $CL = App\Services\MarcasGcp::CLASES; $selG = $vista === 'inventario' && puede('operador') && $filas; ?>
    <span><i class="bi bi-<?= $f['clase'] ? $CL[$f['clase']][2] : 'google' ?> me-2"></i><?= $vista === 'reporte' ? 'Linux escaneadas por SSH' : ($f['clase'] ? $CL[$f['clase']][1] : 'VMs en GCP') . ($f['ver'] === 'desaparecidas' ? ' que ya no existen' : '') ?> (<?= count($filas) ?>)</span>
    <?php if ($selG): ?>
      <span class="small text-body-secondary ms-2" id="selCuentaG"></span>
      <?php if (!$f['clase']): foreach ($CL as $k => [$sing, $plur, $ico, $col]): ?>
        <button type="button" class="btn btn-sm btn-outline-<?= $col ?> btnMarcaG" data-clase="<?= $k ?>" disabled title="Las marcadas ya no se escanean ni cuentan como pendientes; el barrido respeta la clasificación"><i class="bi bi-<?= $ico ?> me-1"></i>Enviar a <?= e($plur) ?></button>
      <?php endforeach; else: ?>
        <button type="button" class="btn btn-sm btn-outline-primary" id="btnRegG" disabled title="Regresan al inventario normal y al escaneo"><i class="bi bi-arrow-counterclockwise me-1"></i>Regresar las marcadas</button>
      <?php endif ?>
    <?php endif ?>
    <div class="btn-group btn-group-sm ms-auto" role="group">
      <a class="btn <?= $vista === 'inventario' ? 'btn-primary' : 'btn-outline-primary' ?>" href="<?= $lnk(['vista' => '']) ?>"><i class="bi bi-list-ul me-1"></i>Inventario</a>
      <a class="btn <?= $vista === 'reporte' ? 'btn-primary' : 'btn-outline-primary' ?>" href="<?= $lnk(['vista' => 'reporte']) ?>" title="Columnas del reporte de operación: hostname, IPs internas y alias, kernel, RAM…"><i class="bi bi-table me-1"></i>Reporte Linux</a>
    </div>
    <a class="btn btn-sm btn-outline-success" href="<?= $lnk(['exportar' => 1]) ?>"><i class="bi bi-filetype-csv me-1"></i>CSV</a>
    <?php $repPlat = 'gcp'; require __DIR__ . '/../layout/_reportes.php'; ?>
  </div>
  <div class="d-flex flex-wrap gap-3 px-3 py-2 border-bottom small align-items-center">
    <?php if ($vista === 'inventario'): ?>
    <div class="d-flex flex-wrap gap-1 align-items-center"><span class="text-body-secondary me-1"><i class="bi bi-tags me-1"></i>Clasificación</span>
      <?= $chip('Administradas', null, $f['clase'] === '', $lnk(['clase' => ''])) ?>
      <?php foreach ($CL as $k => [$sing, $plur, $ico]): ?><?= $chip($plur, $porClase[$k] ?? 0, $f['clase'] === $k, $lnk(['clase' => $k]), '<i class="bi bi-' . $ico . ' me-1"></i>') ?><?php endforeach ?></div>
    <?php endif ?>
    <div class="d-flex flex-wrap gap-1 align-items-center"><span class="text-body-secondary me-1"><i class="bi bi-layers me-1"></i>Ambiente</span>
      <?= $chip('Todos', array_sum($ambientes), $f['ambiente'] === '', $lnk(['ambiente' => ''])) ?>
      <?php foreach ($ambientes as $a => $n): ?><?= $chip($a, $n, $f['ambiente'] === $a, $lnk(['ambiente' => $a])) ?><?php endforeach ?></div>
    <div class="d-flex flex-wrap gap-1 align-items-center"><span class="text-body-secondary me-1"><i class="bi bi-cpu me-1"></i>SO</span>
      <?= $chip('Todos', array_sum($familias), $f['familia'] === '', $lnk(['familia' => 'todas'])) ?>
      <?php foreach ($fam as $k => [$t, $ico]): if (empty($familias[$k]) && $f['familia'] !== $k) continue; ?><?= $chip($t, $familias[$k] ?? 0, $f['familia'] === $k, $lnk(['familia' => $k === 'linux' ? '' : $k]), '<i class="bi bi-' . $ico . ' me-1"></i>') ?><?php endforeach ?></div>
    <div class="d-flex flex-wrap gap-1 align-items-center"><span class="text-body-secondary me-1"><i class="bi bi-power me-1"></i>Estado</span>
      <?= $chip('Todos', array_sum($estados), $f['estado'] === '', $lnk(['estado' => ''])) ?>
      <?php foreach ($estados as $k => $n): ?><?= $chip(ucfirst(strtolower($k)), $n, $f['estado'] === $k, $lnk(['estado' => $k])) ?><?php endforeach ?></div>
    <?php if ($vista === 'inventario'): ?>
    <div class="d-flex flex-wrap gap-1 align-items-center"><span class="text-body-secondary me-1"><i class="bi bi-terminal me-1"></i>SSH</span>
      <?= $chip('Todas', $porSsh['si'] + $porSsh['no'], $f['ssh'] === '', $lnk(['ssh' => ''])) ?>
      <?= $chip('Conectadas', $porSsh['si'], $f['ssh'] === 'si', $lnk(['ssh' => 'si']), '<i class="bi bi-link-45deg me-1"></i>') ?>
      <?= $chip('Sin conectar', $porSsh['no'], $f['ssh'] === 'no', $lnk(['ssh' => 'no'])) ?></div>
    <?php endif ?>
    <div class="d-flex flex-wrap gap-1 align-items-center ms-auto">
      <?= $chip($f['gke'] ? 'Ocultar nodos GKE' : 'Ver nodos GKE', $nGke, $f['gke'], $lnk(['gke' => $f['gke'] ? '' : 1]), '<i class="bi bi-boxes me-1"></i>') ?>
      <?php if ($nDesap || $f['ver'] === 'desaparecidas'): ?><?= $chip($f['ver'] === 'desaparecidas' ? 'Ver vigentes' : 'Ya no existen', $nDesap, $f['ver'] === 'desaparecidas', $lnk(['ver' => $f['ver'] === 'desaparecidas' ? '' : 'desaparecidas']), '<i class="bi bi-trash3 me-1"></i>') ?><?php endif ?>
    </div>
  </div>
  <?php if ($vista === 'reporte'): $pend = App\Services\Gcp::PENDIENTE; ?>
  <div class="px-3 py-2 border-bottom small d-flex flex-wrap gap-3 align-items-center">
    <span><i class="bi bi-shield-check text-success me-1"></i>Solo las Linux en las que ya entró un usuario SSH: datos <b>reales</b> del sistema operativo.</span>
    <span class="text-success"><b><?= $escaneo['ok'] ?></b> escaneadas</span>
    <a class="text-warning-emphasis" href="<?= $lnk(['vista' => '']) ?>" title="En el inventario, columna «Escaneo»"><b><?= $escaneo['auth'] ?></b> contraseña rechazada</a>
    <a class="text-danger" href="<?= $lnk(['vista' => '']) ?>"><b><?= $escaneo['red'] ?></b> sin conexión</a>
    <span class="text-body-secondary"><b><?= $escaneo['sin'] ?></b> sin escanear (apagadas o ambiente no habilitado)</span>
    <span class="text-body-secondary ms-auto">de <?= $escaneo['linux'] ?> Linux</span>
  </div>
  <?php if (!$filas): ?>
  <div class="text-center p-5 text-body-secondary"><i class="bi bi-hourglass-split fs-1"></i>
    <p class="mt-2 mb-1"><b>Todavía no hay Linux escaneadas<?= $f['ambiente'] || $f['estado'] ? ' con estos filtros' : '' ?>.</b></p>
    <p class="mb-0 small">Aparecen aquí en cuanto la credencial del SO de la conexión entra a cada VM (botón «Barrer GCP ahora»).</p></div>
  <?php else: ?>
  <table class="table table-sm table-hover align-middle mb-0 small atl-dt text-nowrap" data-pagina="50">
    <thead class="table-light"><tr><?php foreach (Gcp::REPORTE as $h): ?><th><?= e($h) ?></th><?php endforeach ?></tr></thead>
    <tbody>
    <?php foreach ($filas as $v): ?><tr>
      <?php foreach (Gcp::filaReporte($v) as $h => $x): ?><td<?= $x === $pend ? ' class="text-body-tertiary fst-italic"' : '' ?>><?php
        if ($x === $pend) echo '<small title="Este dato lo da el sistema operativo: se llena con el escaneo por IAP">pendiente</small>';
        elseif (str_starts_with($h, 'IP')) echo $x !== '' ? '<code>' . e($x) . '</code>' : '';
        elseif ($h === 'Estado GCP') echo '<span class="badge text-bg-' . ($est[$x] ?? 'light') . '">' . e(ucfirst(strtolower((string) $x))) . '</span>';
        elseif ($h === 'Entorno') echo '<span class="badge text-bg-' . (Gcp::AMBIENTES[$x] ?? 'light') . '">' . e($x) . '</span>';
        elseif ($h === 'Servidor') echo '<b>' . e($x) . '</b>';
        else echo e($x); ?></td><?php endforeach ?>
    </tr><?php endforeach ?>
    </tbody>
  </table>
  <?php endif ?>
  <?php else: ?>
  <div id="selInputsG"></div>
  <table class="table table-sm table-hover align-middle mb-0 small atl-dt text-nowrap" data-pagina="50" id="tGcp">
    <thead class="table-light"><tr><?php if ($selG): ?><th class="no-orden"><input type="checkbox" class="form-check-input" id="selTodasG" title="Marcar todas las que coinciden con el filtro (todas las páginas)"></th><?php endif ?><th>Instancia</th><th>Proyecto</th><th>Ambiente</th><th>Zona</th><th>Estado</th><th>Escaneo</th><th>SO</th><th>Tipo</th><th>IPs <small class="fw-normal text-body-secondary">(interfaces y alias)</small></th><th>IP pública</th><th>Etiquetas</th><th>Visto</th></tr></thead>
    <tbody>
    <?php foreach ($filas as $v): $lab = json_decode((string) $v['labels'], true) ?: []; $lab = array_filter($lab, fn($k) => !str_starts_with($k, 'goog-') && !str_starts_with($k, 'cast-'), ARRAY_FILTER_USE_KEY); ?>
      <tr<?= $v['s_recoleccion'] ? ' class="atl-ssh-ok" title="Ya entró un usuario SSH: datos reales del SO en Servidores"' : '' ?>>
        <?php if ($selG): ?><td><input type="checkbox" class="form-check-input selG" value="<?= (int) $v['id'] ?>" data-nombre="<?= e($v['nombre']) ?>" data-ip="<?= e($v['ip_primaria']) ?>"></td><?php endif ?>
        <td><?= $v['s_recoleccion'] ? '<i class="bi bi-link-45deg text-success me-1" title="Conectada por SSH"></i>' : '' ?><b><?= e($v['nombre']) ?></b><?= $v['gke'] ? ' <span class="badge text-bg-light border fw-normal">GKE</span>' : '' ?></td>
        <td><code class="small"><?= e($v['proyecto']) ?></code></td>
        <td><span class="badge text-bg-<?= Gcp::AMBIENTES[$v['ambiente']] ?? 'light' ?>"><?= e($v['ambiente']) ?></span></td>
        <td><?= e($v['zona']) ?></td>
        <td><span class="badge text-bg-<?= $est[$v['estado']] ?? 'light' ?>"><?= e(ucfirst(strtolower((string) $v['estado']))) ?></span></td>
        <td><?php if ($v['marca']): [$msing, , $mico, $mcol] = $CL[$v['marca']] ?? [$v['marca'], '', 'tag', 'secondary']; ?>
          <span class="badge text-bg-<?= $mcol ?>" title="<?= e(trim(($v['marca_nota'] ? $v['marca_nota'] . ' · ' : '') . 'por ' . $v['marca_por'] . ' · ' . fecha($v['marca_en'], true))) ?>"><i class="bi bi-<?= $mico ?> me-1"></i><?= e($v['marca_tipo'] ?: $msing) ?></span>
          <?php else: $er = $v['escaneo_res']; $ei = ['ok' => ['success', 'check-circle', 'Recolectada'], 'auth' => ['warning', 'key', 'Contraseña rechazada'], 'red' => ['danger', 'wifi-off', 'Sin conexión IAP'], 'error' => ['danger', 'x-circle', 'Error']][$er] ?? null;
          if ($ei): ?><span class="text-<?= $ei[0] ?>" title="<?= e($v['escaneo_detalle'] . ' · ' . fecha($v['escaneo_en'], true)) ?>"><i class="bi bi-<?= $ei[1] ?> me-1"></i><?= $ei[2] ?></span><?php if ($er === 'ok' && $v['servidor_id']): ?> <a href="/servidores/ver?id=<?= (int) $v['servidor_id'] ?>" title="Ver en el inventario"><?= e($v['s_hostname']) ?></a><?php endif ?>
          <?php elseif ($v['familia'] === 'linux' && !$v['gke']): ?><span class="text-body-tertiary small">—</span><?php endif ?>
          <?php if ($v['familia'] === 'linux' && !$v['gke'] && $v['estado'] === 'RUNNING' && $creds && puede('operador')): $prod = in_array($v['ambiente'], Gcp::PROD, true); ?>
            <button type="button" class="btn btn-sm py-0 px-1 btn-link gEscBtn <?= $prod ? 'text-danger' : '' ?>" title="Escanear esta VM ahora (solo lectura)"
              data-id="<?= (int) $v['id'] ?>" data-nombre="<?= e($v['nombre']) ?>" data-proyecto="<?= e($v['proyecto']) ?>" data-ambiente="<?= e($v['ambiente']) ?>"
              data-ip="<?= e($v['ip_primaria']) ?>" data-prod="<?= $prod ? 1 : 0 ?>" data-cred="<?= (int) $v['conexion_cred'] ?>"
              data-ultimo="<?= e($v['escaneo_res'] ? ($v['escaneo_detalle'] . ' · ' . fecha($v['escaneo_en'], true)) : '') ?>"><i class="bi bi-arrow-repeat"></i></button>
          <?php endif; endif ?></td>
        <td title="<?= e($v['so']) ?>"><?= e(Gcp::soLegible($v['so']) ?: '—') ?></td>
        <td><?= e($v['tipo_maquina']) ?></td>
        <td data-search="<?= e(Gcp::ipsTexto($v['nics'], $v['ip_primaria'])) ?>"><?= Gcp::ipsHtml($v['nics'], $v['ip_primaria']) ?></td>
        <td><?= $v['ip_publica'] ? '<code class="text-warning">' . e($v['ip_publica']) . '</code>' : '' ?></td>
        <td class="text-wrap" style="min-width:180px;max-width:320px"><?php foreach (array_slice($lab, 0, 4, true) as $k => $x): ?><span class="badge text-bg-light border fw-normal me-1"><?= e($k) ?><?= $x !== '' ? '=' . e($x) : '' ?></span><?php endforeach ?><?= count($lab) > 4 ? '<small class="text-body-secondary">+' . (count($lab) - 4) . '</small>' : '' ?></td>
        <td data-order="<?= e($v['visto_en']) ?>"><small><?= fecha($v['desaparecida_en'] ?: $v['visto_en'], true) ?></small></td>
      </tr>
    <?php endforeach ?>
    </tbody>
  </table>
  <?php endif ?>
  <p class="small text-body-secondary px-3 py-2 mb-0 border-top"><i class="bi bi-info-circle me-1"></i><?php if ($vista === 'reporte'): ?>Datos leídos dentro de cada servidor (SO, kernel, RAM, swap, uuid, último parche, hostname) en su último escaneo. Proyecto, nombre de la instancia, estado e IPs vienen de GCP.
    <b>IP interna</b> = interfaz 0, <b>IP interna.1</b> = interfaz 1; <b>IP alias</b>, <b>.1</b> y <b>.2</b> = alias en orden (si hay más de 3, el resto va en .2).<br><?php endif ?>Lista traída con <b>Cloud Asset Inventory</b> (solo lectura, no entra a las VMs). El ambiente se deduce del ID del proyecto; el SO, de la licencia del disco de arranque
    (las imágenes propias sin licencia salen como «Otro» hasta escanearlas). Los nodos de Kubernetes (GKE) se ocultan porque no se administran como servidores.</p>
</div>
<?php endif ?>
<?php require __DIR__ . '/_sesion.php'; $scripts = ($scripts ?? '') . $jsSesion; ?>
<?php if (puede('operador') && $vista === 'inventario' && $filas): ?>
<div class="modal fade" id="mMarcaG" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered modal-lg"><div class="modal-content">
<form method="post" action="/gcp/marcar" class="fSelG"><?= csrf_field() ?><input type="hidden" name="clase" id="mgClase"><div class="selHid"></div>
  <div class="modal-header"><h5 class="modal-title"><i id="mgIco" class="me-2"></i>Enviar <span class="mgN"></span> VM(s) a <span class="mgPlur"></span></h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body">
    <div id="mgAviso" class="alert d-flex small py-2 mb-3"><i class="bi bi-info-circle me-2"></i><div><span id="mgExpl"></span>. <b>Se respeta en cada barrido:</b> aunque GCP las vuelva a reportar, siguen clasificadas hasta que las regreses.</div></div>
    <div class="d-flex flex-wrap gap-1 mb-3" id="mgLista" style="max-height:140px;overflow:auto"></div>
    <div class="row g-2">
      <div class="col-md-5"><label class="form-label small">Tipo <span class="text-body-secondary">(opcional)</span></label><input class="form-control form-control-sm" name="marca_tipo" id="mgTipo" maxlength="60" autocomplete="off"></div>
      <div class="col-md-7"><label class="form-label small">Nota <span class="text-body-secondary">(opcional: de quién es, ticket…)</span></label><input class="form-control form-control-sm" name="marca_nota" maxlength="300" autocomplete="off"></div>
    </div>
    <?php foreach ($CL as $k => $c): ?><datalist id="tiposG-<?= $k ?>"><?php foreach ($c[4] as $t): ?><option value="<?= e($t) ?>"><?php endforeach ?></datalist><?php endforeach ?>
  </div>
  <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button><button class="btn" id="mgGo"><i id="mgIco2" class="me-1"></i>Enviar a <span class="mgPlur"></span></button></div>
</form></div></div></div>
<div class="modal fade" id="mRegG" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content">
<form method="post" action="/gcp/quitar-marca" class="fSelG"><?= csrf_field() ?><div class="selHid"></div>
  <div class="modal-header"><h5 class="modal-title"><i class="bi bi-arrow-counterclockwise text-primary me-2"></i>Regresar <span class="mgN"></span> VM(s)</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body"><p class="small mb-2">Vuelven al inventario normal: se escanean en el siguiente barrido y cuentan como pendientes si no se conectan.</p>
    <div class="d-flex flex-wrap gap-1" id="mrLista" style="max-height:160px;overflow:auto"></div></div>
  <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-primary"><i class="bi bi-arrow-counterclockwise me-1"></i>Regresar</button></div>
</form></div></div></div>
<?php ob_start() ?>
<script>
(() => {
  const CLG = <?= json_encode(array_map(fn($c) => ['sing' => $c[0], 'plur' => $c[1], 'ico' => $c[2], 'color' => $c[3], 'expl' => $c[5]], $CL), JSON_UNESCAPED_UNICODE) ?>;
  const el = id => document.getElementById(id), esc = t => String(t ?? '').replace(/[&<>"]/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;'}[c]));
  // Selección que sobrevive a la paginación y a los filtros de la tabla
  const SELG = new Map();
  const dt = window.jQuery && jQuery.fn.dataTable.isDataTable('#tGcp') ? jQuery('#tGcp').DataTable() : null;
  const filtradas = () => dt ? dt.rows({search: 'applied'}).nodes().toArray().map(tr => tr.querySelector('.selG')).filter(Boolean) : [...document.querySelectorAll('.selG')];
  const cuenta = () => {
    const n = SELG.size; el('selCuentaG') && (el('selCuentaG').textContent = n ? n + ' marcadas' : '');
    document.querySelectorAll('.btnMarcaG').forEach(b => b.disabled = !n); if (el('btnRegG')) el('btnRegG').disabled = !n;
    const f = filtradas(), t = el('selTodasG');
    if (t) { const k = f.filter(c => SELG.has(c.value)).length; t.checked = f.length > 0 && k === f.length; t.indeterminate = k > 0 && k < f.length; }
  };
  const poner = (c, on) => { c.checked = on; on ? SELG.set(c.value, {nombre: c.dataset.nombre, ip: c.dataset.ip}) : SELG.delete(c.value); };
  document.addEventListener('change', e => { if (e.target.classList.contains('selG')) { poner(e.target, e.target.checked); cuenta(); } });
  el('selTodasG')?.addEventListener('change', e => { filtradas().forEach(c => poner(c, e.target.checked)); cuenta(); });
  dt?.on('draw', cuenta);
  const chips = cls => [...SELG.values()].map(d => `<span class="badge text-bg-light border fw-normal">${cls ? `<i class="bi bi-${cls.ico} me-1 text-${cls.color}"></i>` : ''}${esc(d.nombre)}${d.ip ? ' <code class="ms-1">' + esc(d.ip) + '</code>' : ''}</span>`).join('');
  const mM = new bootstrap.Modal(el('mMarcaG')), mR = new bootstrap.Modal(el('mRegG'));
  document.querySelectorAll('.btnMarcaG').forEach(b => b.addEventListener('click', () => {
    const k = b.dataset.clase, c = CLG[k]; if (!SELG.size || !c) return;
    el('mgClase').value = k; el('mgTipo').value = ''; el('mgTipo').setAttribute('list', 'tiposG-' + k);
    document.querySelectorAll('.mgN').forEach(x => x.textContent = SELG.size); document.querySelectorAll('.mgPlur').forEach(x => x.textContent = c.plur);
    el('mgIco').className = `bi bi-${c.ico} text-${c.color} me-2`; el('mgIco2').className = `bi bi-${c.ico} me-1`; el('mgGo').className = `btn btn-${c.color}`;
    el('mgAviso').className = `alert alert-${c.color} d-flex small py-2 mb-3`; el('mgExpl').textContent = c.expl; el('mgLista').innerHTML = chips(c);
    mM.show();
  }));
  el('mMarcaG').addEventListener('shown.bs.modal', () => el('mgTipo').focus());
  el('mgTipo').addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); el('mgGo').click(); } });
  el('btnRegG')?.addEventListener('click', () => { if (!SELG.size) return; document.querySelectorAll('.mgN').forEach(x => x.textContent = SELG.size); el('mrLista').innerHTML = chips(null); mR.show(); });
  // Al enviar: todas las marcadas (aunque estén en otra página)
  document.querySelectorAll('.fSelG').forEach(f => f.addEventListener('submit', e => {
    if (!SELG.size) { e.preventDefault(); return; }
    f.querySelector('.selHid').innerHTML = [...SELG.keys()].map(id => `<input type="hidden" name="vms[]" value="${Number(id)}">`).join('');
    const b = e.submitter; if (b) { b.disabled = true; b.insertAdjacentHTML('afterbegin', '<span class="spinner-border spinner-border-sm me-1"></span>'); }
  }));
  cuenta();
})();
</script>
<?php $scripts .= ob_get_clean() ?>
<?php endif ?>
<?php if ($creds && puede('operador')): ?>
<div class="modal fade" id="mEsc" tabindex="-1" aria-labelledby="mEscT" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content">
<form method="post" action="/corridas/lanzar" id="fEsc"><?= csrf_field() ?><input type="hidden" name="tipo" value="gcp"><input type="hidden" name="gcp_vms[]" id="eVm">
  <div class="modal-header"><h5 class="modal-title" id="mEscT"><i class="bi bi-arrow-repeat text-info me-2"></i>Escanear por IAP</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button></div>
  <div class="modal-body">
    <div id="eProd" class="alert alert-danger d-flex small py-2 mb-3 d-none"><i class="bi bi-shield-exclamation fs-5 me-2"></i><div><b>Producción (<span id="eAmb2"></span>).</b> Es de solo lectura, pero confirma que tienes autorización para entrar a esta VM.</div></div>
    <table class="table table-sm small mb-3"><tbody>
      <tr><th class="text-body-secondary fw-normal" style="width:110px">VM</th><td><b id="eNom"></b></td></tr>
      <tr><th class="text-body-secondary fw-normal">Proyecto</th><td><code id="eProy"></code> · <span id="eAmb" class="badge"></span></td></tr>
      <tr><th class="text-body-secondary fw-normal">IP</th><td><code id="eIp"></code></td></tr>
      <tr id="eUltF"><th class="text-body-secondary fw-normal">Último intento</th><td id="eUlt" class="text-body-secondary"></td></tr>
    </tbody></table>
    <label class="form-label" for="eCred">Entrar con</label>
    <select class="form-select" name="credencial_id" id="eCred">
      <?php foreach ($creds as $cr): ?><option value="<?= (int) $cr['id'] ?>"><?= e($cr['nombre']) ?> — <?= e($cr['usuario']) ?> (<?= $cr['auth'] === 'llave' ? 'llave' : 'contraseña' ?>)</option><?php endforeach ?>
    </select>
    <div class="form-text">Viene marcada la credencial de la conexión; puedes cambiarla solo para este escaneo. Es <b>solo lectura</b> y usa <b>1 intento</b> de login (si la rechaza, cuenta 1 para faillock en esa VM).</div>
  </div>
  <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button>
    <button class="btn btn-primary" id="eGo"><i class="bi bi-arrow-repeat me-1"></i>Escanear</button></div>
</form>
</div></div></div>
<?php ob_start() ?>
<script>
(() => {
  const m = document.getElementById('mEsc'), el = id => document.getElementById(id), AMB = <?= json_encode(Gcp::AMBIENTES) ?>;
  const modal = new bootstrap.Modal(m);
  document.addEventListener('click', e => {
    const b = e.target.closest('.gEscBtn'); if (!b) return;
    e.preventDefault(); const d = b.dataset, prod = d.prod === '1';
    el('eVm').value = d.id; el('eNom').textContent = d.nombre; el('eProy').textContent = d.proyecto; el('eIp').textContent = d.ip || '—';
    el('eAmb').textContent = d.ambiente; el('eAmb').className = 'badge text-bg-' + (AMB[d.ambiente] || 'light'); el('eAmb2').textContent = d.ambiente;
    el('eUlt').textContent = d.ultimo; el('eUltF').classList.toggle('d-none', !d.ultimo);
    el('eProd').classList.toggle('d-none', !prod);
    el('eGo').className = 'btn ' + (prod ? 'btn-danger' : 'btn-primary');
    if (d.cred && [...el('eCred').options].some(o => o.value === d.cred)) el('eCred').value = d.cred;
    modal.show();
  });
  el('fEsc').addEventListener('submit', () => { const g = el('eGo'); g.disabled = true; g.insertAdjacentHTML('afterbegin', '<span class="spinner-border spinner-border-sm me-1"></span>'); });
})();
</script>
<?php $scripts .= ob_get_clean() ?>
<?php endif ?>
