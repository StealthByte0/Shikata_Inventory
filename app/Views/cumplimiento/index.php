<?php
use App\Services\{Csd, Oscap};
$tab = 'resultados'; require __DIR__ . '/_tabs.php';
$esOscap = $est['motor'] === 'openscap';
$color = fn($p) => $p === null ? 'secondary' : ($p >= 90 ? 'success' : ($p >= 80 ? 'warning' : 'danger'));
$puedeMedir = puede('operador');
?>
<?php if ($enCurso): ?>
<div class="alert alert-primary d-flex align-items-center gap-2"><span class="spinner-border spinner-border-sm"></span>
  <div>Hay una medición en curso (#<?= (int) $enCurso['id'] ?>).</div><a class="btn btn-sm btn-primary ms-auto" href="/csd/corrida?id=<?= (int) $enCurso['id'] ?>">Ver avance</a></div>
<?php endif ?>
<?php if ($enFondo): ?>
<div class="alert alert-info d-flex align-items-center gap-2 py-2"><span class="spinner-grow spinner-grow-sm"></span>
  <div class="small"><b>Permisos de archivos en segundo plano, en curso</b> <span class="badge text-bg-primary">#<?= (int) $enFondo['id'] ?></span> <span class="text-body-secondary"><?= e(fecha($enFondo['inicio'] ?? '', true)) ?></span>
    <div>No bloquea otras corridas; al terminar actualiza el % de esos servidores.</div></div>
  <a class="btn btn-sm btn-outline-primary ms-auto" href="/csd/corrida?id=<?= (int) $enFondo['id'] ?>">Ver avance</a></div>
<?php elseif ($permPend && $puedeMedir): $pp = array_filter($permPend, fn($x) => $x['prod']); ?>
<div class="alert alert-warning py-2"><form method="post" action="/csd/permisos" class="d-flex flex-wrap align-items-center gap-2 mb-0"><?= csrf_field() ?>
  <?php foreach ($permPend as $sid => $x): ?><input type="hidden" name="servidores[]" value="<?= (int) $sid ?>"><?php endforeach ?>
  <div class="small"><i class="bi bi-hourglass-split me-1"></i><b><?= count($permPend) ?> servidor(es)</b> <span>con los permisos de archivos sin evaluar porque la búsqueda no terminó a tiempo (servidores grandes):</span>
    <code><?= e(implode(', ', array_slice(array_column($permPend, 'nombre'), 0, 8))) ?><?= count($permPend) > 8 ? ' …' : '' ?></code></div>
  <?php if ($pp): ?><div class="form-check small mb-0"><input class="form-check-input" type="checkbox" name="prod" value="1" id="ppProd" required><label class="form-check-label" for="ppProd">Autorizo los de producción (<?= count($pp) ?>)</label></div><?php endif ?>
  <button class="btn btn-sm btn-warning ms-auto"><i class="bi bi-moon-stars me-1"></i>Terminar en segundo plano</button>
</form></div>
<?php endif ?>
<?php if ($kpi['viejos']): ?>
<div class="alert alert-warning small py-2"><i class="bi bi-exclamation-triangle me-1"></i><b><?= $kpi['viejos'] ?></b> medición(es) se hicieron con umbrales que ya cambiaron en el catálogo (p. ej. PASS_MAX_DAYS). «Re-evaluar» aplica N/A y valores acordados, pero los umbrales necesitan <b>volver a medir</b> esos servidores.</div>
<?php endif ?>
<?php if ($esOscap): ?>
<div class="alert alert-info small d-flex flex-wrap align-items-center gap-2 py-2">
  <i class="bi bi-info-circle"></i>
  <div><b><?= e($est['nombre']) ?></b> se evalúa con <b>OpenSCAP</b> (perfil <code><?= e($est['perfil']) ?></code>). Cada servidor necesita <code><?= Oscap::PAQUETES ?></code>; la app <b>no instala nada</b>, primero valida los requisitos.</div>
  <div class="d-flex flex-wrap gap-1 ms-auto">
    <span class="badge text-bg-success"><?= $oscap['listo'] ?> listos</span>
    <?php $faltan = $oscap['falta'] + $oscap['sin_ds'] + $oscap['sin_perfil'] + $oscap['sin_espacio']; ?>
    <span class="badge text-bg-danger" title="Les falta OpenSCAP, el datastream de su RHEL, el perfil o espacio"><?= $faltan ?> necesitan OpenSCAP</span>
    <?php if ($oscap['sin_sudo']): ?><span class="badge text-bg-warning"><?= $oscap['sin_sudo'] ?> sin acceso/sudo</span><?php endif ?>
    <span class="badge text-bg-secondary"><?= $oscap['sin_validar'] ?> sin validar</span>
  </div>
</div>
<?php endif ?>
<?php $qs = fn(array $x) => '/csd' . (($q = http_build_query(array_filter($x))) ? "?$q" : ''); ?>
<div class="d-flex flex-wrap gap-1 align-items-center mb-3">
  <a class="btn btn-sm <?= $sitio === '' ? 'btn-primary' : 'btn-outline-secondary' ?>" href="/csd">Todos</a>
  <?php foreach ($porSitio as $k => $p): ?><a class="btn btn-sm <?= $sitio === $k ? 'btn-primary' : 'btn-outline-secondary' ?>" href="<?= $qs(['sitio' => $k]) ?>"><?= e($sitios[$k]['nombre']) ?></a><?php endforeach ?>
  <div class="ms-auto d-flex flex-wrap gap-1">
    <a class="btn btn-sm btn-outline-secondary" href="/csd/exclusiones"><i class="bi bi-slash-circle me-1"></i>Parámetros excluidos <span class="badge text-bg-secondary"><?= $kpi['exclusiones'] ?></span></a>
  </div>
</div>
<div class="row g-2 mb-3">
  <div class="col-6 col-lg"><div class="atl-stat"><small>Promedio<?= $sitio ? ' · ' . e($sitios[$sitio]['nombre']) : '' ?></small><b class="text-<?= $color($kpi['prom']) ?>"><?= $kpi['prom'] !== null ? $kpi['prom'] . ' %' : '—' ?></b></div></div>
  <div class="col-6 col-lg"><div class="atl-stat"><small>Servidores evaluados</small><b><?= $kpi['medidos'] ?></b></div></div>
  <div class="col-6 col-lg"><a class="text-decoration-none" href="<?= $qs(['sitio' => $sitio, 't' => 'ge90']) ?>"><div class="atl-stat"><small>≥ 90 %</small><b class="text-success"><?= $kpi['ge90'] ?></b></div></a></div>
  <div class="col-6 col-lg"><a class="text-decoration-none" href="<?= $qs(['sitio' => $sitio, 't' => 'lt75']) ?>"><div class="atl-stat"><small>&lt; 75 %</small><b class="text-danger"><?= $kpi['lt75'] ?></b></div></a></div>
  <div class="col-6 col-lg"><a class="text-decoration-none" href="<?= $qs(['sitio' => $sitio, 't' => 'sin']) ?>"><div class="atl-stat"><small>Sin evaluación</small><b class="text-body"><?= $kpi['sin'] ?></b></div></a></div>
  <div class="col-6 col-lg"><div class="atl-stat"><small>Última medición</small><b class="fs-6"><?= $kpi['ultima'] ? fecha($kpi['ultima'], true) : '—' ?></b></div></div>
</div>

<div class="atl-card mb-3">
  <table class="table table-sm table-hover align-middle mb-0 small">
    <thead class="table-light"><tr><th>Sitio</th><th class="text-end">Promedio</th><th class="text-end">Evaluados</th><th class="text-end">Arriba de 90 %</th><th class="text-end">75–90 %</th><th class="text-end">&lt; 75 %</th><th class="text-end">Sin evaluación</th></tr></thead><tbody>
    <?php foreach ($porSitio as $k => $p): $u = fn($t = '') => $qs(['sitio' => $k, 't' => $t]); ?>
      <tr class="<?= $sitio === $k ? 'table-active' : '' ?>">
        <td><a href="<?= $u() ?>"><b><?= e($sitios[$k]['nombre']) ?></b></a><?= $sitios[$k]['prod'] ? ' <span class="badge text-bg-danger" title="Sitio de producción (Administración → Cuentas)">PROD</span>' : '' ?> <span class="text-body-secondary">(<?= $p['total'] ?> servidores)</span></td>
        <td class="text-end fw-bold text-<?= $color($p['promedio']) ?>"><?= $p['promedio'] !== null ? $p['promedio'] . ' %' : 's/d' ?></td>
        <td class="text-end"><?= $p['evaluados'] ?></td>
        <td class="text-end"><a class="text-success fw-bold" href="<?= $u('ge90') ?>"><?= $p['alto'] ?></a></td>
        <td class="text-end"><a class="text-warning-emphasis" href="<?= $u('m') ?>"><?= $p['medio'] ?></a></td>
        <td class="text-end"><a class="text-danger" href="<?= $u('lt75') ?>"><?= $p['bajo'] ?></a></td>
        <td class="text-end"><a href="<?= $u('sin') ?>"><?= $p['sin'] ?></a></td></tr>
    <?php endforeach ?>
  </tbody></table>
</div>

<div class="atl-card">
  <div class="card-header d-flex flex-wrap gap-2 align-items-center">
    <span><i class="bi bi-shield-check me-2"></i>Servidores (<?= count($srv) ?>)</span>
    <span class="small text-body-secondary ms-2" id="selCuenta"></span>
    <?php if ($puedeMedir): ?>
      <button type="button" class="btn btn-sm btn-primary ms-auto" id="btnMedir" disabled><i class="bi bi-play-circle me-1"></i>Medir seleccionados</button>
      <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="modal" data-bs-target="#mReev" title="Vuelve a calcular las últimas mediciones con el catálogo vigente, sin entrar a los servidores" <?= $kpi['medidos'] ? '' : 'disabled' ?>><i class="bi bi-arrow-clockwise me-1"></i>Re-evaluar con el catálogo vigente</button>
    <?php endif ?>
  </div>
  <div class="px-3 py-2 border-bottom small d-flex flex-wrap gap-1 align-items-center" id="chipsCsd">
    <span class="text-body-secondary me-1"><i class="bi bi-funnel me-1"></i>Ver</span>
    <?php $tr = in_array($tramo, ['ge90', 'm', 'lt75', 'sin', 'error', 'no', 'todos'], true) ? $tramo : '';
      foreach (['' => 'Todos los medibles', 'ge90' => '≥ 90 %', 'm' => '75–90 %', 'lt75' => '< 75 %', 'sin' => 'Sin evaluación', 'error' => 'Con error', 'no' => 'No medibles', 'todos' => 'Todos'] as $k => $t): ?>
      <button type="button" class="btn btn-sm py-0 <?= $k === $tr ? 'btn-primary' : 'btn-outline-secondary' ?>" data-cat="<?= $k ?>"><?= $t ?></button>
    <?php endforeach ?>
  </div>
  <table class="table table-sm table-hover align-middle mb-0 small atl-dt text-nowrap" data-pagina="50" id="tCsd">
    <thead class="table-light"><tr><?php if ($puedeMedir): ?><th class="no-orden"><input type="checkbox" class="form-check-input" id="selTodas" title="Marcar todos los medibles que coinciden con el filtro"></th><?php endif ?>
      <th>Servidor</th><th>Sitio</th><th>SO</th><th>Cumplimiento</th><th class="text-end">Cumple</th><th class="text-end">No cumple</th><th class="text-end">Revisar</th><th class="text-end">Excluidos</th><th>Fecha</th><th>Credencial</th></tr></thead>
    <tbody>
    <?php foreach ($srv as $s): $m = $ult[$s['id']] ?? null; $pct = $m && $m['estado'] === 'ok' ? (float) $m['pct'] : null;
      $cat = $s['motivo'] ? 'no' : (!$m ? 'sin' : ($m['estado'] !== 'ok' || $pct === null ? 'error' : ($pct >= 90 ? 'ge90' : ($pct >= 75 ? 'm' : 'lt75')))); ?>
      <tr data-sid="<?= (int) $s['id'] ?>" data-cat="<?= $cat ?>">
        <?php if ($puedeMedir): ?><td><?php if (!$s['motivo']): ?><input type="checkbox" class="form-check-input selS" value="<?= (int) $s['id'] ?>" data-nombre="<?= e($s['hostname']) ?>" data-prod="<?= $s['prod'] ? 1 : 0 ?>" data-cred="<?= e($s['cred'] ?: '—') ?>" data-credid="<?= (int) $s['credencial_id'] ?>" data-sinshell="<?= $s['sudo_sin_shell'] ? 1 : 0 ?>" data-ver="<?= (int) $s['ver'] ?>" data-oscap="<?= e($s['oscap_estado'] ?? '') ?>"><?php endif ?></td><?php endif ?>
        <td><?= $m ? '<a href="/csd/servidor?id=' . (int) $s['id'] . '"><b>' . e($s['hostname']) . '</b></a>' : '<b>' . e($s['hostname']) . '</b>' ?>
          <?= $s['prod'] ? ' <span class="badge text-bg-danger" title="Producción: medir solo con autorización">PROD</span>' : '' ?>
          <div class="text-body-secondary"><code class="small"><?= e($s['g_id'] ? $s['g_nombre'] : $s['ip_acceso']) ?></code></div></td>
        <td><?= e($sitios[$s['sk']]['nombre'] ?? '') ?></td>
        <td data-order="<?= (int) $s['ver'] ?>"><?php if ($s['ver']): ?><span class="badge text-bg-light border">RHEL <?= (int) $s['ver'] ?></span><?= isset(Csd::SUSTITUTA[$s['ver']]) ? ' <span class="badge text-bg-warning" title="Sin CSD firmado: se evalúa con el de RHEL ' . Csd::SUSTITUTA[$s['ver']] . '">provisional</span>' : '' ?><?php else: ?><span class="text-body-secondary"><?= e(mb_strimwidth((string) $s['so'], 0, 30, '…')) ?></span><?php endif ?>
          <?php if ($esOscap && !$s['motivo']): $oe = $s['oscap_estado'] ?? null; ?><div><span class="badge text-bg-<?= $oe ? Oscap::ESTADOS[$oe][1] ?? 'secondary' : 'light border' ?> fw-normal" title="<?= e(($s['oscap_detalle'] ?? '') . ($s['oscap_revisado_en'] ? ' · validado ' . $s['oscap_revisado_en'] : '')) ?>">OpenSCAP: <?= $oe ? e(Oscap::ESTADOS[$oe][0] ?? $oe) : 'sin validar' ?></span></div><?php endif ?></td>
        <td data-order="<?= $pct ?? -1 ?>" style="min-width:150px"><?php if ($pct !== null): ?>
            <div class="d-flex align-items-center gap-2"><div class="progress flex-grow-1" style="height:8px"><div class="progress-bar bg-<?= $color($pct) ?>" style="width:<?= $pct ?>%"></div></div><b class="text-<?= $color($pct) ?>"><?= $pct ?> %</b></div>
            <?= $m['viejos'] ? '<small class="text-warning-emphasis" title="Umbrales que cambiaron: ' . e(implode(', ', $m['viejos'])) . '"><i class="bi bi-exclamation-triangle me-1"></i>volver a medir</small>' : '' ?>
          <?php elseif ($m): ?><span class="text-danger" title="<?= e($m['error']) ?>"><i class="bi bi-x-circle me-1"></i>Error</span>
          <?php elseif ($s['motivo']): ?><span class="text-body-tertiary"><?= e($s['motivo']) ?></span>
          <?php else: ?><span class="text-body-tertiary">sin medir</span><?php endif ?></td>
        <td class="text-end text-success"><?= $pct !== null ? (int) $m['pass'] : '' ?></td>
        <td class="text-end text-danger"><?= $pct !== null ? (int) $m['fail'] : '' ?></td>
        <td class="text-end text-warning-emphasis"><?= $pct !== null ? (int) $m['revisar'] : '' ?></td>
        <td class="text-end text-body-secondary"><?= $pct !== null ? (int) $m['excluidos'] : '' ?></td>
        <td data-order="<?= e($m['fecha'] ?? '') ?>"><?= $m ? fecha($m['fecha'], true) : '' ?></td>
        <td><?= e($s['cred'] ?? '—') ?></td>
      </tr>
    <?php endforeach ?>
    </tbody>
  </table>
  <p class="small text-body-secondary px-3 py-2 mb-0 border-top"><i class="bi bi-info-circle me-1"></i><?php if ($esOscap): ?>Se mide con <b>OpenSCAP</b> (<code>oscap xccdf eval</code>, sin remediar) y el perfil <b><?= e($est['nombre']) ?></b> del scap-security-guide de cada servidor; cada regla cuenta para su número de control CIS.
    Los temporales van a /dev/shm y se borran al terminar.<?php else: ?>Se mide con el <b>playbook de <?= e($est['nombre']) ?></b> (editable en «Playbook»), contra su <b>catálogo importado</b>: controles tipo S, valor acordado y N/A del cliente.<?php endif ?>
    % = controles que cumplen ÷ (total − excluidos − N/A); «Revisar» cuenta como no cumplido. Solo lectura: no cambia nada ni deja archivos en los servidores.</p>
</div>

<?php if ($corridas): ?>
<div class="atl-card mt-3">
  <div class="card-header"><i class="bi bi-clock-history me-2"></i>Mediciones recientes</div>
  <table class="table table-sm mb-0 small align-middle"><tbody>
  <?php foreach ($corridas as $c): ?><tr><td><a href="/csd/corrida?id=<?= (int) $c['id'] ?>">#<?= (int) $c['id'] ?></a></td><td><?= fecha($c['inicio'], true) ?></td><td><?= e($c['usuario']) ?></td>
    <td><span class="badge text-bg-<?= ['terminada' => 'success', 'fallida' => 'danger', 'cancelada' => 'warning', 'corriendo' => 'primary'][$c['estado']] ?? 'secondary' ?>"><?= e($c['estado']) ?></span></td><td class="text-body-secondary"><?= e(error_humano($c['resumen'])) ?></td></tr><?php endforeach ?>
  </tbody></table>
</div>
<?php endif ?>

<?php if ($puedeMedir): ?>
<div class="modal fade" id="mReev" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content">
<form method="post" action="/csd/reevaluar"><?= csrf_field() ?>
  <div class="modal-header"><h5 class="modal-title"><i class="bi bi-arrow-clockwise text-primary me-2"></i>Re-evaluar con el catálogo vigente</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body small">
    <div class="form-check p-3 mb-2 rounded-3 border">
      <input class="form-check-input ms-0 me-2" type="radio" name="modo" value="recalcular" id="rvA" checked>
      <label class="form-check-label" for="rvA"><b>Solo recalcular</b> <span class="text-body-secondary">(rápido, no entra a los servidores)</span></label>
      <div class="mt-1 text-body-secondary">Vuelve a calcular la última medición de los <b><?= $kpi['medidos'] ?></b> servidores con el catálogo vigente, usando los resultados guardados. Aplica controles nuevos o quitados, N/A y el valor acordado. Si cambió un <b>umbral</b> (PASS_MAX_DAYS, MaxAuthTries…), ese control queda en «volver a medir».</div>
    </div>
    <div class="form-check p-3 rounded-3 border">
      <input class="form-check-input ms-0 me-2" type="radio" name="modo" value="medir" id="rvB">
      <label class="form-check-label" for="rvB"><b>Volver a medir</b> <span class="text-body-secondary">(entra otra vez a los <?= $kpi['medidos'] ?> servidores, solo lectura)</span></label>
      <div class="mt-2" id="rvMedir" hidden>
        <label class="form-label fw-semibold mb-1" for="rvCred"><i class="bi bi-person-badge me-1"></i>¿Con qué usuario entrar?</label>
        <select class="form-select form-select-sm" name="credencial_id" id="rvCred" disabled>
          <option value="">La que ya entró a cada servidor (automático)</option>
          <?php foreach ($creds as $c): ?><option value="<?= (int) $c['id'] ?>" <?= $c['become'] === 'ninguno' ? 'disabled' : '' ?>><?= e($c['nombre']) ?> — <?= e($c['usuario']) ?><?= $c['become'] === 'ninguno' ? ' (sin sudo)' : '' ?></option><?php endforeach ?>
        </select>
        <div class="form-text">Con un usuario elegido, todos entran con él y usan sudo; donde no entre, ese servidor queda con error.</div>
        <?php if (!empty($medidosProd)): ?><div class="alert alert-danger py-2 mt-2 mb-0"><div class="mb-1"><i class="bi bi-shield-exclamation me-1"></i><b><?= $medidosProd ?></b> son de producción.</div>
          <div class="form-check"><input class="form-check-input" type="checkbox" name="prod" value="1" id="rvProd" disabled><label class="form-check-label" for="rvProd">Tengo autorización para medir estos servidores de producción</label></div></div><?php endif ?>
      </div>
    </div>
  </div>
  <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-primary" id="rvGo"><i class="bi bi-arrow-clockwise me-1"></i>Re-evaluar</button></div>
</form></div></div></div>
<div class="modal fade" id="mMedir" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered modal-lg"><div class="modal-content">
<form method="post" action="/csd/medir" id="fMedir"><?= csrf_field() ?><div id="selHid"></div>
  <div class="modal-header"><h5 class="modal-title"><i class="bi bi-shield-check text-primary me-2"></i>Medir cumplimiento de <span class="mN"></span> servidor(es)</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body">
    <div class="d-flex flex-wrap gap-1 mb-3" id="mLista" style="max-height:150px;overflow:auto"></div>
    <div class="p-3 mb-3 rounded-3 border bg-body-tertiary">
      <label class="form-label fw-semibold" for="mEst"><i class="bi bi-patch-check me-1"></i>¿Con qué estándar medir?</label>
      <select class="form-select" name="estandar_id" id="mEst">
        <?php foreach ([['playbook', 'CSD de la cuenta'], ['openscap', 'Incluidos · OpenSCAP']] as [$mo, $et]): ?><optgroup label="<?= $et ?>">
        <?php foreach ($estandares as $x) if ($x['motor'] === $mo): ?><option value="<?= (int) $x['id'] ?>" data-motor="<?= e($x['motor']) ?>" data-vers="<?= e($x['versiones']) ?>" <?= (int) $x['id'] === (int) $est['id'] ? 'selected' : '' ?>><?= e($x['nombre']) ?></option><?php endif ?>
        </optgroup><?php endforeach ?>
      </select>
      <div class="form-text" id="mEstTxt"></div>
      <div id="mOscap" class="mt-2 d-none">
        <div class="small mb-2" id="mOscapRes"></div>
        <div class="btn-group btn-group-sm" role="group">
          <input type="radio" class="btn-check" name="accion" value="oscap_req" id="acReq"><label class="btn btn-outline-primary" for="acReq"><i class="bi bi-list-check me-1"></i>Solo validar requisitos</label>
          <input type="radio" class="btn-check" name="accion" value="medir" id="acMed" checked><label class="btn btn-outline-primary" for="acMed"><i class="bi bi-play-circle me-1"></i>Validar y medir</label>
        </div>
        <div class="form-text">La validación revisa sudo, <code><?= Oscap::PAQUETES ?></code>, el datastream de su RHEL, el perfil CIS y el espacio en /dev/shm. No instala nada: los que no cumplen salen como «se necesita OpenSCAP».</div>
      </div>
    </div>
    <div class="p-3 mb-3 rounded-3 border bg-body-tertiary">
    <label class="form-label fw-semibold" for="mCred"><i class="bi bi-person-badge me-1"></i>¿Con qué usuario entrar a los servidores?</label>
    <select class="form-select" name="credencial_id" id="mCred">
      <option value="">La que ya entró a cada servidor (automático)</option>
      <?php foreach ($creds as $c): ?><option value="<?= (int) $c['id'] ?>" <?= $c['become'] === 'ninguno' ? 'disabled' : '' ?>><?= e($c['nombre']) ?> — <?= e($c['usuario']) ?> · <?= $c['auth'] === 'llave' ? 'llave' : 'contraseña' ?> · <?= $c['become'] === 'ninguno' ? 'sin sudo (no sirve para el CSD)' : e($c['become']) ?><?= $c['bastion_id'] ? ' · por bastión' : '' ?></option><?php endforeach ?>
    </select>
    <div class="form-text" id="mCredTxt"></div>
    <div class="alert alert-warning small mt-2 mb-0 d-none" id="mShell"><i class="bi bi-exclamation-triangle me-1"></i><span></span></div>
    </div>
    <div id="mProd" class="alert alert-danger small d-none">
      <div class="mb-2"><i class="bi bi-shield-exclamation me-1"></i><b><span id="mProdN"></span> de producción</b> (por su entorno, por ser de un sitio de producción de la cuenta o por el ambiente de GCP). La medición es de solo lectura, pero entrar a producción requiere autorización.</div>
      <div class="form-check"><input class="form-check-input" type="checkbox" name="prod" value="1" id="mProdOk"><label class="form-check-label" for="mProdOk">Tengo autorización para medir estos servidores de producción</label></div>
    </div>
    <?php if ($est['motor'] === 'playbook'): ?>
    <div class="form-check form-switch mb-3"><input class="form-check-input" type="checkbox" name="permisos_fondo" value="1" id="mFondo">
      <label class="form-check-label" for="mFondo"><b>Permisos de archivos en segundo plano</b> (servidores grandes: físicos, HANA, RAC)</label>
      <div class="form-text mt-0"><span>La búsqueda de archivos world-writable, sin dueño y sin sticky bit se corta a los</span> <b><?= \App\Services\CsdPermisos::limiteRapido() ?> s</b><span>; donde no termine, sigue sola en una corrida aparte, de hasta</span> <b><?= round(\App\Services\CsdPermisos::limite() / 3600, 1) ?> h</b> <span>por servidor, que no bloquea otras corridas y actualiza el % al terminar.</span></div></div>
    <?php endif ?>
    <ul class="small text-body-secondary mb-0">
      <li><b>Solo lectura</b>: lee configuración (ssh, pam, montajes, permisos…) y no cambia nada ni deja archivos.</li>
      <li>Cada servidor tarda de 2 a 5 minutos (OpenSCAP corre con prioridad baja); los físicos con filesystems grandes, más. Cada tarea tiene un tiempo máximo.</li>
    </ul>
  </div>
  <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-primary" id="mGo"><i class="bi bi-play-circle me-1"></i>Medir</button></div>
</form></div></div></div>
<?php endif ?>
<?php ob_start() ?>
<script>
(() => {
  const el = id => document.getElementById(id), esc = t => String(t ?? '').replace(/[&<>"]/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;'}[c]));
  const dt = window.jQuery && jQuery.fn.dataTable.isDataTable('#tCsd') ? jQuery('#tCsd').DataTable() : null;
  // Chips: filtran por categoría (medibles = todo menos «no medibles»)
  let cat = <?= json_encode($tr) ?>;
  if (window.DataTable) DataTable.ext.search.push((s, d, i, raw, cnt) => { if (s.nTable.id !== 'tCsd') return true;
    const c = dt.row(i).node().dataset.cat; return cat === 'todos' || (cat === '' ? c !== 'no' : c === cat); });
  document.querySelectorAll('#chipsCsd [data-cat]').forEach(b => b.addEventListener('click', () => {
    cat = b.dataset.cat; document.querySelectorAll('#chipsCsd [data-cat]').forEach(x => x.className = 'btn btn-sm py-0 ' + (x === b ? 'btn-primary' : 'btn-outline-secondary')); dt?.draw(); }));
  dt?.draw();
  if (!el('btnMedir')) return;
  const SEL = new Map();
  const filtradas = () => dt ? dt.rows({search: 'applied'}).nodes().toArray().map(tr => tr.querySelector('.selS')).filter(Boolean) : [...document.querySelectorAll('.selS')];
  const cuenta = () => { const n = SEL.size; el('selCuenta').textContent = n ? n + ' marcados' : ''; el('btnMedir').disabled = !n;
    const f = filtradas(), t = el('selTodas'), k = f.filter(c => SEL.has(c.value)).length; t.checked = f.length > 0 && k === f.length; t.indeterminate = k > 0 && k < f.length; };
  const poner = (c, on) => { c.checked = on; on ? SEL.set(c.value, {...c.dataset}) : SEL.delete(c.value); };
  document.addEventListener('change', e => { if (e.target.classList.contains('selS')) { poner(e.target, e.target.checked); cuenta(); } });
  el('selTodas').addEventListener('change', e => { filtradas().forEach(c => poner(c, e.target.checked)); cuenta(); });
  dt?.on('draw', () => { document.querySelectorAll('.selS').forEach(c => c.checked = SEL.has(c.value)); cuenta(); });
  const mod = new bootstrap.Modal(el('mMedir'));
  // Aviso según la credencial: sudo «ALL salvo shells» no deja a Ansible elevar; sin credencial previa
  const avisoCred = () => {
    const v = [...SEL.values()], cid = el('mCred').value;
    const malos = v.filter(x => x.sinshell === '1' && (cid === '' || cid === x.credid)), sinC = cid === '' ? v.filter(x => x.credid === '0') : [];
    el('mCredTxt').textContent = cid === '' ? 'Por servidor: ' + [...new Set(v.map(x => x.cred))].join(', ') + '. Siempre usa sudo.' : 'Todos los seleccionados entran con esta credencial y usan sudo. Si no entra en alguno, ese sale con error y los demás siguen.';
    const box = el('mShell'), msg = [];
    if (malos.length) msg.push(`<b>${malos.length}</b> se van a saltar: con ese usuario sudo no permite shell y Ansible lo necesita para elevar. Escoge una credencial con root real (p. ej. la de tu herramienta de automatización): ${malos.slice(0, 8).map(x => esc(x.nombre)).join(', ')}${malos.length > 8 ? '…' : ''}`);
    if (sinC.length) msg.push(`<b>${sinC.length}</b> sin credencial que haya entrado: escoge una.`);
    box.querySelector('span').innerHTML = msg.join('<br>'); box.classList.toggle('d-none', !msg.length);
  };
  el('mCred').addEventListener('change', avisoCred);
  // Estándar: con OpenSCAP se muestra el estado de requisitos de los seleccionados y se puede solo validar
  const OSC = <?= json_encode(array_map(fn($x) => $x[0], Oscap::ESTADOS), JSON_UNESCAPED_UNICODE) ?>;
  const avisoEst = () => {
    const o = el('mEst').selectedOptions[0], osc = o.dataset.motor === 'openscap', v = [...SEL.values()];
    const vers = JSON.parse(o.dataset.vers || '[]'), fuera = v.filter(x => !vers.includes(Number(x.ver)));
    el('mEstTxt').innerHTML = (osc ? 'OpenSCAP con el perfil CIS del scap-security-guide de cada servidor.' : 'Playbook y catálogo importados de este CSD.')
      + (fuera.length ? ` <span class="text-danger"><b>${fuera.length}</b> con una versión de RHEL que este estándar no cubre (${vers.map(x => 'RHEL ' + x).join(', ')}): se van a saltar.</span>` : '');
    el('mOscap').classList.toggle('d-none', !osc);
    if (osc) {
      const c = {}; v.forEach(x => { const k = x.oscap || 'sin_validar'; c[k] = (c[k] || 0) + 1; });
      el('mOscapRes').innerHTML = Object.entries(c).map(([k, n]) => `<span class="badge ${k === 'listo' ? 'text-bg-success' : k === 'sin_validar' ? 'text-bg-secondary' : 'text-bg-danger'} me-1">${n} ${esc(OSC[k] || 'sin validar')}</span>`).join('')
        + (c.sin_validar ? '<div class="text-body-secondary mt-1">Los que no se han validado se validan al medir; si les falta OpenSCAP, salen con el aviso y no se tocan.</div>' : '');
    }
    const req = osc && el('acReq').checked;
    el('mGo').innerHTML = req ? '<i class="bi bi-list-check me-1"></i>Validar requisitos' : '<i class="bi bi-play-circle me-1"></i>Medir';
  };
  el('mEst').addEventListener('change', avisoEst);
  document.querySelectorAll('[name=accion]').forEach(r => r.addEventListener('change', avisoEst));
  // Re-evaluar: «Volver a medir» habilita el usuario (y la autorización de producción si aplica)
  document.querySelectorAll('#mReev [name=modo]').forEach(r => r.addEventListener('change', () => {
    const medir = document.getElementById('rvB').checked;
    document.getElementById('rvMedir').hidden = !medir;
    ['rvCred', 'rvProd'].forEach(id => { const x = document.getElementById(id); if (x) x.disabled = !medir; });
    document.getElementById('rvGo').innerHTML = medir ? '<i class="bi bi-play-circle me-1"></i>Volver a medir' : '<i class="bi bi-arrow-clockwise me-1"></i>Re-evaluar';
  }));
  el('btnMedir').addEventListener('click', () => {
    const v = [...SEL.values()], prod = v.filter(x => x.prod === '1');
    document.querySelectorAll('.mN').forEach(x => x.textContent = v.length);
    el('mLista').innerHTML = v.map(x => `<span class="badge ${x.prod === '1' ? 'text-bg-danger' : 'text-bg-light border'} fw-normal">${esc(x.nombre)} <span class="opacity-75">RHEL ${esc(x.ver)}</span></span>`).join('');
    el('mProd').classList.toggle('d-none', !prod.length); el('mProdN').textContent = prod.length + ' servidor(es)'; el('mProdOk').checked = false;
    el('mCred').value = ''; avisoCred(); el('mEst').value = <?= json_encode((string) $est['id']) ?>; el('acMed').checked = true; avisoEst();
    el('mGo').className = 'btn ' + (prod.length ? 'btn-danger' : 'btn-primary'); mod.show();
  });
  el('fMedir').addEventListener('submit', e => {
    if (!el('mProd').classList.contains('d-none') && !el('mProdOk').checked) { e.preventDefault(); el('mProdOk').focus(); el('mProd').classList.add('border', 'border-2'); return; }
    el('selHid').innerHTML = [...SEL.keys()].map(id => `<input type="hidden" name="servidores[]" value="${Number(id)}">`).join('');
    el('mGo').disabled = true; el('mGo').insertAdjacentHTML('afterbegin', '<span class="spinner-border spinner-border-sm me-1"></span>');
  });
  cuenta();
})();
</script>
<?php $scripts = ($scripts ?? '') . ob_get_clean() ?>
