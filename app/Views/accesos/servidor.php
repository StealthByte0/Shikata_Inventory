<?php
use App\Services\Accesos;
$tab = 'servidores'; $repTipo = 'completo'; $repQs = '&id=' . (int) $s['id'] . '&dias=' . (int) $dias; require __DIR__ . '/_tabs.php';
$ok = $e && $e['estado'] === 'ok';
$i = $ok ? (json_decode((string) $e['info'], true) ?: []) : [];
$meta = $ok ? (json_decode((string) $e['sfit_meta'], true) ?: []) : [];
$vers = $ok ? (json_decode((string) $e['versiones'], true) ?: []) : [];
$arch = $ok ? (json_decode((string) $e['archivos'], true) ?: []) : [];
$st = $ok ? ($e['sfit_estado'] ?: 'no_corrido') : null;
$dd = fn($d) => $d === null ? '' : ($d < 0 ? 'hace ' . -$d . ' d' : ($d === 0 ? 'hoy' : "en $d d"));
?>
<div class="atl-card p-4 mb-3">
  <div class="d-flex flex-wrap align-items-start gap-3">
    <div><h5 class="mb-1"><i class="bi bi-hdd me-2"></i><?= e($s['hostname']) ?></h5>
      <div class="small text-body-secondary"><code><?= e((string) $s['ip_acceso']) ?></code> · <?= e((string) ($i['os'] ?? $s['so'])) ?><?php if ($e): ?> · revisado <?= fecha($e['fecha'], true) ?><?php endif ?></div></div>
    <?php if (count($hist) > 1): ?>
    <select class="form-select form-select-sm ms-auto" style="width:auto" onchange="location='/accesos/servidor?id=<?= (int) $s['id'] ?>&e=' + this.value" aria-label="Revisión">
      <?php foreach ($hist as $x): ?><option value="<?= (int) $x['id'] ?>" <?= $e && $x['id'] == $e['id'] ? 'selected' : '' ?>><?= fecha($x['fecha'], true) ?> · <?= $x['estado'] === 'ok' ? (int) $x['root_total'] . ' a root / ' . (int) $x['criticos'] . ' crít / SFIT ' . e(Accesos::SFIT[$x['sfit_estado'] ?: 'no_corrido'][0]) : 'error' ?></option><?php endforeach ?>
    </select><?php endif ?>
  </div>
  <?php if ($ok): ?>
  <div class="row g-3 mt-1">
    <?php foreach ([['person-fill-exclamation', $e['root_total'], 'Llegan a root (sin root)', 'danger'], ['shield-exclamation', $e['criticos'], 'Críticos', 'danger'], ['exclamation-triangle', $e['altos'], 'Altos', 'warning'],
                   ['question-circle', $e['revisar'], 'Rol por definir', 'primary'], ['calendar-x', $e['vencidas'], 'Vencidas', 'danger'], ['hourglass-split', $e['por_vencer'], 'Por vencer', 'warning']] as [$ic, $n, $t, $c]): ?>
      <div class="col-6 col-md-2"><div class="sg-kpi"><i class="bi bi-<?= $ic ?> ico" style="background:var(--bs-<?= $c ?>-bg-subtle);color:var(--bs-<?= $c ?>)"></i><div><div class="v"><?= (int) $n ?></div><div class="t"><?= $t ?></div></div></div></div>
    <?php endforeach ?>
  </div>
  <div class="d-flex flex-wrap gap-2 mt-3 small">
    <?php $chip = fn($t, $v, $bien) => '<span class="badge rounded-pill text-bg-' . ($bien === null ? 'light border' : ($bien ? 'success' : 'warning')) . ' fw-normal">' . e($t) . ': <b>' . e($v) . '</b></span>'; ?>
    <?= $chip('sudo', $i['sudo'] ?? '—', null) ?>
    <?php $vc = (string) ($i['visudo_c'] ?? ''); $vOk = $vc === 'OK' || (str_contains($vc, 'parsed OK') && !preg_match('/syntax error|parse error/i', $vc)) || ($vc !== '' && !str_starts_with($vc, 'ERROR') && !preg_match('/syntax error|parse error|>>>/i', $vc)); ?>
    <?= $chip('visudo -c', $vOk ? 'OK' : 'con errores', $vOk) ?>
    <?= $chip('PermitRootLogin', $i['permitrootlogin'] ?? '—', ($i['permitrootlogin'] ?? '') === 'no') ?>
    <?= $chip('su solo grupo wheel', $i['su_solo_wheel'] ?? '—', ($i['su_solo_wheel'] ?? '') === 'si') ?>
    <?= $chip('Logging secundario', trim((string) ($i['logging_secundario'] ?? '')) !== '' ? 'sí' : 'no', trim((string) ($i['logging_secundario'] ?? '')) !== '') ?>
    <?= $chip('CyberArk EPM', ($i['epm'] ?? '') === 'si' ? 'instalado' . (($i['epm_policy'] ?? '0') !== '0' ? ' con política' : '') : 'no', null) ?>
    <?= $chip('Regla para todos (ALL)', ($i['regla_para_todos'] ?? '') === 'si' ? 'sí' : 'no', ($i['regla_para_todos'] ?? '') !== 'si') ?>
    <?= $chip('PASS_MAX_DAYS', $i['pass_max_defs'] ?? '—', null) ?>
  </div>
  <?php if (!$vOk && $vc !== ''): ?><div class="small text-danger mt-2"><code><?= e($i['visudo_c']) ?></code></div><?php endif ?>
  <?php endif ?>
</div>

<?php if (!$e): ?>
  <div class="alert alert-info">Este servidor no se ha revisado. Márcalo en <a href="/accesos">Servidores</a> y usa <b>Revisar accesos</b>.</div>
<?php elseif (!$ok): ?>
  <div class="alert alert-danger"><?= e((string) $e['error']) ?></div>
<?php else: ?>

<div class="row g-3 mb-3">
  <div class="col-lg-5"><div class="atl-card h-100">
    <div class="card-header d-flex align-items-center"><span><i class="bi bi-clipboard-check me-2"></i>Lineamientos de sudo (SFIT)</span>
      <?php [$t, $col, $ic] = Accesos::SFIT[$st]; ?><span class="badge text-bg-<?= $col ?><?= $col === 'light' ? ' border' : '' ?> ms-auto fs-6"><i class="bi bi-<?= $ic ?> me-1"></i><?= $t ?></span></div>
    <div class="p-3 small">
      <?php if ($st === 'no_corrido'): ?><div class="text-body-secondary">Esta revisión se hizo sin SFIT.</div>
      <?php elseif ($st === 'error'): ?><div class="text-danger"><?= e((string) $e['sfit_detalle']) ?></div>
      <?php else: ?>
        <div class="d-flex gap-3 mb-2">
          <div><div class="fs-4 fw-semibold <?= $e['sfit_error'] ? 'text-danger' : '' ?>"><?= (int) $e['sfit_error'] ?></div><div class="text-body-secondary">errores</div></div>
          <div><div class="fs-4 fw-semibold <?= $e['sfit_warning'] ? 'text-warning-emphasis' : '' ?>"><?= (int) $e['sfit_warning'] ?></div><div class="text-body-secondary">warnings</div></div>
          <div><div class="fs-4 fw-semibold"><?= (int) $e['sfit_attention'] ?></div><div class="text-body-secondary">del cliente / atención</div></div>
        </div>
        <div class="text-body-secondary">Lo que cuenta es lo que <b>queda después del filtro global</b>.
          <?php if (isset($meta['Number of Errors'])): ?>Antes del filtro: <?= e($meta['Number of Errors']) ?> errores y <?= e($meta['Number of Warnings'] ?? '?') ?> warnings (<?= e(trim((string) ($meta['FILTERING RESULTS'] ?? ''))) ?>).<?php endif ?></div>
        <ul class="mb-0 mt-2 ps-3 text-body-secondary">
          <li>SFIT <?= e((string) $e['sfit_version']) ?> · filtros <?= $e['sfit_filtros'] === 'servidor' ? 'del servidor' : 'de Shikata (temporales)' ?></li>
          <?php if (!empty($meta['filtro_cabecera'])): ?><li><?= e(trim(preg_replace('/^#\s*Begin\s*|\s*Refer.*$/', '', $meta['filtro_cabecera']))) ?></li><?php endif ?>
          <?php if (!empty($meta['versiones_cabecera'])): ?><li><?= e(trim(preg_replace('/^#\s*Begin\s*|\s*Refer.*$/', '', $meta['versiones_cabecera']))) ?></li><?php endif ?>
        </ul>
      <?php endif ?>
    </div></div></div>
  <div class="col-lg-7"><div class="atl-card h-100">
    <div class="card-header"><i class="bi bi-files me-2"></i>Archivos de sudo y plantillas</div>
    <table class="table table-sm mb-0 small align-middle">
      <thead class="table-light"><tr><th>Archivo</th><th>Versión</th><th>Permisos</th><th>Activo</th></tr></thead>
      <tbody><?php foreach ($arch as $a): $v = $vers[$a['archivo']] ?? ''; ?>
        <tr><td><code><?= e($a['archivo']) ?></code></td>
          <td><?= preg_match('/Ver(?:sion)?\s*([\d.]+)/i', $v, $m) ? '<span class="badge text-bg-light border">' . e($m[1]) . '</span>' : '<span class="text-body-tertiary">sin cabecera</span>' ?>
            <?= preg_match('/Date\s*([\d-]+)/i', $v, $m) ? '<span class="text-body-secondary ms-1">' . e($m[1]) . '</span>' : '' ?></td>
          <td><?= $a['permisos'] === '440' && $a['dueno'] === 'root:root' ? '<span class="text-body-secondary">440 root:root</span>' : '<span class="badge text-bg-warning">' . e($a['permisos'] . ' ' . $a['dueno']) . '</span>' ?></td>
          <td><?= $a['activo'] === 'si' ? '<i class="bi bi-check-lg text-success"></i>' : '<span class="text-body-secondary" title="sudo no lo lee (nombre con punto o ~, o no está incluido)">no se lee</span>' ?></td></tr>
      <?php endforeach ?></tbody>
    </table></div></div>
</div>

<?php $sa = $e['sa_estado'] ?: 'no_corrido'; $saH = json_decode((string) $e['sa_hallazgos'], true) ?: []; [$t, $col, $ic] = Accesos::AUDITOR[$sa]; ?>
<div class="atl-card mb-3">
  <div class="card-header d-flex flex-wrap align-items-center gap-2"><span><i class="bi bi-shield-check me-2"></i>sudo-auditor <span class="text-body-secondary small">(herramienta propia, GPL-3.0)</span></span>
    <?php if ($sa !== 'no_corrido' && $sa !== 'error'): ?><span class="small text-body-secondary"><?= (int) $e['sa_error'] ?> errores · <?= (int) $e['sa_warning'] ?> advertencias · <?= (int) $e['sa_info'] ?> informativos · <?= (int) $e['sa_excepciones'] ?> excepciones · v<?= e((string) $e['sa_version']) ?> · <?= e((string) $e['sa_detalle']) ?></span><?php endif ?>
    <span class="badge text-bg-<?= $col ?><?= $col === 'light' ? ' border' : '' ?> ms-auto fs-6"><i class="bi bi-<?= $ic ?> me-1"></i><?= $t ?></span></div>
  <?php if ($sa === 'no_corrido'): ?><div class="p-3 small text-body-secondary">Esta revisión se hizo sin sudo-auditor.</div>
  <?php elseif ($sa === 'error'): ?><div class="p-3 small text-danger"><?= e((string) $e['sa_detalle']) ?></div>
  <?php elseif (!$saH): ?><div class="p-3 small text-success"><i class="bi bi-check-circle me-1"></i>Sin hallazgos.</div>
  <?php else: ?>
  <table class="table table-sm mb-0 small align-middle">
    <thead class="table-light"><tr><th>Severidad</th><th>Regla</th><th>Archivo · línea</th><th>Quién · comando</th><th>Detalle</th></tr></thead>
    <tbody><?php foreach ($saH as $h): $exc = $h['estado'] === 'excepcion'; ?>
      <tr class="<?= $exc ? 'opacity-75' : '' ?>"><td><span class="badge text-bg-<?= $exc ? 'secondary' : (['ERROR' => 'danger', 'WARN' => 'warning', 'INFO' => 'info'][$h['severidad']] ?? 'secondary') ?>"><?= $exc ? 'EXCEPCIÓN' : e($h['severidad']) ?></span></td>
        <td><code><?= e($h['regla']) ?></code><div class="text-body-secondary"><?= e($h['titulo']) ?></div></td>
        <td><code><?= e($h['archivo']) ?></code><?= $h['linea'] ? ' · ' . (int) $h['linea'] : '' ?></td>
        <td style="white-space:normal"><?= e((string) $h['usuario']) ?><?= $h['comando'] ? '<div class="font-monospace text-body-secondary">' . e($h['comando']) . '</div>' : '' ?></td>
        <td style="white-space:normal;min-width:280px"><?= preg_replace('#(https://gtfobins\.org/gtfobins/[A-Za-z0-9._+-]+/)#', '<a href="$1" target="_blank" rel="noopener">$1</a>', e($h['detalle'])) ?><?= $exc ? '<div class="text-body-secondary">Excepción: ' . e($h['motivo']) . '</div>' : '' ?></td></tr>
    <?php endforeach ?></tbody>
  </table>
  <?php endif ?>
</div>

<?php if ($sfit): ?>
<div class="atl-card mb-3">
  <div class="card-header"><i class="bi bi-list-ul me-2"></i>Hallazgos de SFIT</div>
  <table class="table table-sm mb-0 small align-middle">
    <thead class="table-light"><tr><th>Severidad</th><th>Código</th><th>Archivo · línea</th><th>Entrada</th><th>Mensaje</th></tr></thead>
    <tbody><?php foreach ($sfit as $f): ?>
      <tr><td><span class="badge text-bg-<?= ['ERROR' => 'danger', 'WARNING' => 'warning', 'ATTENTION' => 'info'][$f['severidad']] ?? 'secondary' ?>"><?= e($f['severidad'] === 'CUST' ? 'CLIENTE' : $f['severidad']) ?></span></td>
        <td><code><?= e($f['codigo']) ?></code></td><td><code><?= e($f['archivo']) ?></code><?= $f['linea'] !== '' ? ' · ' . e($f['linea']) : '' ?></td>
        <td style="white-space:normal"><?= e($f['entrada']) ?></td><td style="white-space:normal;min-width:280px"><?= e($f['mensaje']) ?></td></tr>
    <?php endforeach ?></tbody>
  </table>
</div>
<?php endif ?>

<div class="atl-card">
  <div class="card-header d-flex flex-wrap align-items-center gap-2"><span><i class="bi bi-people me-2"></i>Cuentas revisadas</span>
    <small class="text-body-secondary">con shell válida, UID 0 o nombradas en sudo · «por vencer» = próximos
      <form class="d-inline" method="get"><input type="hidden" name="id" value="<?= (int) $s['id'] ?>"><input type="hidden" name="e" value="<?= (int) $e['id'] ?>"><input type="number" name="dias" value="<?= (int) $dias ?>" min="1" max="3650" class="form-control form-control-sm d-inline" style="width:70px" onchange="this.form.submit()" aria-label="Días"></form> días</small></div>
  <table class="table table-sm table-hover mb-0 small align-middle atl-dt atl-izq" data-pagina="100">
    <thead class="table-light"><tr><th>Cuenta</th><th>Severidad</th><th>Nivel real</th><th>Rol esperado</th><th>Vía</th><th>Contraseña</th><th>Vigencia</th><th>Último acceso</th><th>Qué puede hacer como root</th></tr></thead>
    <tbody><?php foreach ($cuentas as $u): $reg = json_decode((string) $u['reglas'], true) ?: []; $rc = json_decode((string) $u['revisar_cmds'], true) ?: []; [$sn, $sc] = Accesos::SEVERIDADES[$u['severidad']] ?? [$u['severidad'], 'secondary']; [$nn, $nc] = Accesos::NIVELES[$u['nivel']] ?? [$u['nivel'], 'secondary']; [$vn, $vc] = Accesos::VIGENCIAS[$u['vig']]; ?>
      <tr>
        <td data-order="<?= e($u['usuario']) ?>"><b><?= e($u['usuario']) ?></b> <span class="text-body-secondary">uid <?= e((string) $u['uid']) ?></span>
          <?php if ($u['gecos']): ?><div class="text-body-secondary text-truncate" style="max-width:220px" title="<?= e($u['gecos']) ?>"><?= e($u['gecos']) ?></div><?php endif ?></td>
        <td data-order="<?= Accesos::SEVERIDADES[$u['severidad']][2] ?? 9 ?>"><span class="badge text-bg-<?= $sc ?><?= $sc === 'light' ? ' border' : '' ?>"><?= e($sn) ?></span><?php if ($u['hallazgo']): ?><div class="text-body-secondary" style="max-width:240px;white-space:normal"><?= e($u['hallazgo']) ?></div><?php endif ?></td>
        <td data-order="<?= -(Accesos::NIVELES[$u['nivel']][2] ?? 0) ?>"><span class="badge text-bg-<?= $nc ?><?= $nc === 'light' ? ' border' : '' ?>"><?= e($nn) ?></span><?= $u['nopasswd'] ? ' <span class="badge text-bg-light border" title="Al menos una regla sin contraseña">NOPASSWD</span>' : '' ?>
          <?= $u['fuente_reglas'] === 'sudoers' ? '<div class="text-body-secondary" title="sudo -l falló; se evaluó leyendo los sudoers">desde sudoers</div>' : '' ?></td>
        <td><?= e($u['rol_esperado'] ?: 'Sin definir') ?><div class="text-body-secondary"><?= e(Accesos::NIVELES_ESPERADOS[$u['nivel_esperado']] ?? 'Sin definir') ?><?= $u['plantilla'] && $u['plantilla'] !== '-' ? ' · ' . e($u['plantilla']) : '' ?></div></td>
        <td><?= e($u['via'] === 'no' ? 'shell / UID' : $u['via']) ?><?= $u['llaves'] ? '<div class="text-body-secondary"><i class="bi bi-key me-1"></i>' . (int) $u['llaves'] . ' llave(s) SSH</div>' : '' ?></td>
        <td><?= ['ACTIVA' => 'activa', 'BLOQUEADA' => '<span class="text-body-secondary">bloqueada</span>', 'VACIA' => '<span class="badge text-bg-danger">VACÍA</span>', 'SIN_SHADOW' => '<span class="text-body-secondary">sin shadow</span>'][$u['contrasena']] ?? e((string) $u['contrasena']) ?></td>
        <td data-order="<?= min($u['dias_pass'] ?? 99999, $u['dias_cuenta'] ?? 99999) ?>"><span class="badge text-bg-<?= $vc ?>"><?= e($vn) ?></span>
          <?php if ($u['pass_vence']): ?><div class="text-body-secondary">contraseña <?= e($u['pass_vence']) ?> (<?= $dd($u['dias_pass']) ?>)</div><?php endif ?>
          <?php if ($u['cuenta_vence']): ?><div class="text-body-secondary">cuenta <?= e($u['cuenta_vence']) ?> (<?= $dd($u['dias_cuenta']) ?>)</div><?php endif ?></td>
        <td class="text-body-secondary" style="max-width:180px;white-space:normal"><?= e(str_contains((string) $u['ultimo_login'], 'Never') ? 'nunca' : (string) $u['ultimo_login']) ?></td>
        <td style="white-space:normal;min-width:260px"><?php if ($rc && $u['nivel'] === 'PARCIAL_REVISAR'): ?><div class="text-warning-emphasis mb-1"><i class="bi bi-signpost-split me-1"></i><?= e(implode(', ', $rc)) ?></div><?php endif ?>
          <?php $regV = array_values(array_filter($reg, fn($r) => !in_array($r, ['__NO__'], true))); ?>
          <?php if ($regV): ?><details><summary class="text-body-secondary"><?= count($regV) ?> regla(s) de sudo</summary><?php foreach ($regV as $r): ?><div><code class="small"><?= e(mb_strimwidth($r, 0, 600, '…')) ?></code></div><?php endforeach ?></details>
          <?php else: ?><span class="text-body-tertiary">sin sudo</span><?php endif ?></td>
      </tr>
    <?php endforeach ?></tbody>
  </table>
</div>
<?php endif ?>
