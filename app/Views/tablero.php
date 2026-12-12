<?php if (!$cta): ?>
<div class="atl-card p-4 text-center">
  <i class="bi bi-buildings fs-1 text-body-secondary"></i>
  <h4 class="mt-2">Aún no hay cuentas</h4>
  <p class="text-body-secondary">Cada cuenta es un cliente con sus propios vCenters, credenciales e inventario.</p>
  <?php if (puede('admin')): ?><a class="btn btn-primary" href="/admin/cuentas/editar"><i class="bi bi-plus-lg me-1"></i>Crear la primera cuenta</a>
  <?php else: ?><p>Pide a un administrador que te asigne una cuenta.</p><?php endif ?>
</div>
<?php return; endif ?>
<?php
$pasos = [
  ['vCenter', count($vcenters) > 0, '/conexiones/editar?tipo=vcenter', 'Da de alta el vCenter (usuario de solo lectura basta).'],
  ['Credenciales SSH', $creds > 0, '/conexiones/editar?tipo=credencial', 'Usuario + contraseña, o llave (+ passphrase). Se prueban en orden de prioridad.'],
  ['Barrido VMware', $vms > 0, '/corridas', 'Saca VMs, power, DNS, IPs, datacenter, SO según VMware y UUID.'],
  ['Recolección del SO', $servidores > 0, '/corridas', 'Ansible entra por cada IP de cada VM Linux y arma el inventario por UUID.'],
];
?>
<div class="row g-3 mb-3">
  <?php // [título, número, ícono, liga, [parte, total, texto de la proporción]]
  foreach ([['VMs en VMware', $vms, 'boxes', '/vmware', null], ['Encendidas', $encendidas, 'power', '/vmware', [$encendidas, $vms, 'de las VMs']],
            ['Linux candidatas', $linux, 'ubuntu', '/vmware?f=linux', [$linux, $encendidas, 'de las encendidas']],
            ['Servidores en inventario', $servidores, 'server', '/servidores', [$servidores, $linux, 'de las Linux candidatas']],
            ['Sin acceso / pendientes', $pendientes, 'shield-lock', '/sin-acceso', [$pendientes, $linux, 'de las Linux candidatas']]] as [$t, $n, $i, $u, $prop]):
    $pc = $prop && $prop[1] ? min(100, round($prop[0] / $prop[1] * 100)) : null; ?>
  <div class="col-6 col-lg">
    <a href="<?= $u ?>" class="text-decoration-none"><div class="small-box text-bg-<?= $i === 'shield-lock' && $n ? 'warning' : 'primary' ?> mb-0">
      <div class="inner"><h3 data-sg-cuenta="<?= (int) $n ?>"><?= number_format((int) $n) ?></h3><p class="mb-0"><?= e($t) ?></p>
        <?php if ($pc !== null): ?><div class="sg-cob"><i style="width:<?= $pc ?>%"></i></div><div class="sg-cob-t"><span><?= $pc ?> %</span> <span><?= e($prop[2]) ?></span></div><?php else: ?><div class="sg-cob" style="visibility:hidden"></div><div class="sg-cob-t">&nbsp;</div><?php endif ?></div>
      <i class="small-box-icon bi bi-<?= $i ?>" style="font-size:3.2rem;opacity:.25;position:absolute;right:1rem;top:1rem"></i>
    </div></a>
  </div>
  <?php endforeach ?>
</div>

<?php
/* ---------- Gráficas: se calculan en vivo (App\Services\Tablero), crecen solas conforme entran datos ---------- */
$g = $graf;
$card = fn($id, $ico, $tit, $sub = '') => '<div class="card-header d-flex align-items-center"><span><i class="bi bi-' . $ico . ' me-2"></i>' . $tit
  . ($sub ? ' <small class="text-body-secondary fw-normal ms-1">' . $sub . '</small>' : '') . '</span>'
  . '<button type="button" class="sg-btn-tabla ms-auto" data-sg-tabla="' . $id . '" title="Ver como tabla" aria-label="Ver como tabla"><i class="bi bi-table"></i></button></div>';
$tramoSegs = fn($c) => [['label' => '≥ 90 %', 'value' => $c['alto'], 'color' => 'var(--sg-ok)'], ['label' => '75–90 %', 'value' => $c['medio'], 'color' => 'var(--sg-warn)'], ['label' => '< 75 %', 'value' => $c['bajo'], 'color' => 'var(--sg-crit)']];
$soG = $g['so']; if (count($soG) > 5) { $resto = array_sum(array_column(array_slice($soG, 4), 'value')); $soG = array_slice($soG, 0, 4); $soG[] = ['label' => 'Otros', 'value' => $resto]; }
$o = $g['oscap']; $oProb = $o['sin_ds'] + $o['sin_perfil'] + $o['sin_espacio'] + $o['sin_sudo'];
$charts = [];
foreach (array_slice($g['cumplimiento'], 0, 3) as $i => $c) {
  $charts["gMed$i"] = ['medidor', ['titulo' => $c['nombre'], 'valor' => $c['prom'], 'meta' => 90, 'sub' => $c['n'] . ' servidor(es) medidos']];
  $charts["gTra$i"] = ['tramos', ['titulo' => $c['nombre'], 'segs' => $tramoSegs($c)]];
}
if (!$g['cumplimiento']) $charts['gMed0'] = ['medidor', ['valor' => null, 'vacio' => 'Mide servidores en Cumplimiento y aquí verás el promedio contra la meta de 90 %.']];
$charts['gEvo'] = ['lineas', ['titulo' => 'Evolución del cumplimiento', 'series' => $g['evolucion'], 'meta' => 90, 'vacio' => 'Cada medición agrega un punto: mide servidores en Cumplimiento y aquí verás cómo sube el %.']];
$charts['gSo'] = ['dona', ['titulo' => 'Servidores por SO', 'items' => $soG, 'centro' => ['texto' => 'servidores'], 'vacio' => 'Se llena con la recolección del SO.']];
$charts['gSit'] = ['barrasH', ['titulo' => 'Servidores por sitio', 'serie' => 'Servidores', 'items' => array_map(fn($s) => $s + ['badge' => $s['prod'] ? 'PROD' : null, 'color' => 'var(--sg-1)'], $g['sitios'])]];
$charts['gPeo'] = ['barrasH', ['titulo' => 'Más bajos', 'serie' => '% cumplimiento', 'sufijo' => ' %', 'max' => 100, 'vacio' => 'Aún no hay mediciones de este estándar.',
  'items' => array_map(fn($r) => $r + ['color' => $r['value'] >= 90 ? 'var(--sg-ok)' : ($r['value'] >= 75 ? 'var(--sg-warn)' : 'var(--sg-crit)'), 'nota' => 'Clic para ver el detalle'], $g['peores']['rows'])]];
$charts['gCam'] = ['columnas', ['titulo' => 'Cambios en la infraestructura', 'x' => $g['cambios']['x'], 'series' => $g['cambios']['series'], 'vacio' => 'Cada barrido de VMware o GCP compara contra el anterior: aquí salen las VMs nuevas, borradas, apagadas o con más CPU/RAM.']];
$charts['gAct'] = ['columnas', ['titulo' => 'Actividad de Shikata', 'x' => $g['actividad']['x'], 'series' => $g['actividad']['series'], 'vacio' => 'Aquí sale cada barrido, recolección, medición y aplicación de CIS.']];
$charts['gOsc'] = ['dona', ['titulo' => 'OpenSCAP en los servidores', 'centro' => ['valor' => number_format($o['listo']), 'texto' => 'listos'], 'items' => [
  ['label' => 'Listo para escanear', 'value' => $o['listo'], 'color' => 'var(--sg-ok)'], ['label' => 'Falta OpenSCAP', 'value' => $o['falta'], 'color' => 'var(--sg-crit)'],
  ['label' => 'Otro requisito', 'value' => $oProb, 'color' => 'var(--sg-warn)'], ['label' => 'Sin validar', 'value' => $o['sin_validar'], 'color' => 'var(--sg-neutro)']]]];
$v = $g['cve'];
$charts['gCve'] = ['dona', ['titulo' => 'Servidores por su aviso más grave', 'centro' => ['valor' => number_format($v['escaneados']), 'texto' => 'escaneados'],
  'vacio' => 'Escanea servidores en Vulnerabilidades (CVE): aquí sale cuántos tienen avisos críticos o importantes.', 'items' => $v['escaneados'] ? [
  ['label' => 'Crítico', 'value' => $v['crit'], 'color' => 'var(--sg-crit)'], ['label' => 'Importante', 'value' => $v['imp'], 'color' => 'var(--sg-serio)'],
  ['label' => 'Moderado o bajo', 'value' => $v['mod'], 'color' => 'var(--sg-warn)'], ['label' => 'Sin pendientes', 'value' => $v['limpio'], 'color' => 'var(--sg-ok)']] : []]];
$charts['gCveTop'] = ['barrasH', ['titulo' => 'Avisos críticos e importantes más comunes', 'serie' => 'Servidores', 'vacio' => 'Sin avisos críticos ni importantes pendientes (o aún no hay escaneos).',
  'items' => array_map(fn($t) => ['label' => $t['aviso'], 'value' => (int) $t['n'], 'color' => $t['severidad'] === 'Critical' ? 'var(--sg-crit)' : 'var(--sg-serio)',
    'nota' => ($t['severidad'] === 'Critical' ? 'Crítico' : 'Importante') . ' · ' . $t['titulo'], 'href' => '/cve/aviso?a=' . rawurlencode($t['aviso'])], $v['top'])]];
$a = $g['acc'];
$charts['gAcc'] = ['dona', ['titulo' => 'Lineamientos de sudo según SFIT', 'centro' => ['valor' => number_format($a['revisados']), 'texto' => 'revisados'],
  'vacio' => 'Revisa servidores en Cuentas y sudo: aquí sale cuántos cumplen los lineamientos de sudo según SFIT.', 'items' => $a['revisados'] ? [
  ['label' => 'No cumple', 'value' => $a['no_cumple'], 'color' => 'var(--sg-crit)'], ['label' => 'Cumple con avisos', 'value' => $a['warnings'], 'color' => 'var(--sg-warn)'],
  ['label' => 'Cumple', 'value' => $a['cumple'], 'color' => 'var(--sg-ok)'], ['label' => 'Sin SFIT', 'value' => $a['sin'], 'color' => 'var(--sg-neutro)']] : []]];
$sevTxt = ['Crítico', 'Alto', 'Medio', 'Por definir', 'Según su rol'];
$charts['gAccTop'] = ['barrasH', ['titulo' => 'Cuentas que llegan a root en más servidores', 'serie' => 'Servidores', 'vacio' => 'Aún no hay revisiones de accesos.',
  'items' => array_map(fn($t) => ['label' => $t['usuario'], 'value' => (int) $t['n'], 'color' => ['var(--sg-crit)', 'var(--sg-serio)', 'var(--sg-warn)', 'var(--sg-neutro)', 'var(--sg-ok)'][(int) $t['peor']] ?? 'var(--sg-neutro)',
    'nota' => 'Peor hallazgo: ' . ($sevTxt[(int) $t['peor']] ?? ''), 'href' => '/accesos/cuentas'], $a['top'])]];
/* Antigüedad: mismo código de color en parches y reinicios (reciente = bien, muy viejo = crítico) */
$tramosEdad = fn($x, $txtSin) => [['label' => '≤ 30 días', 'value' => $x['d30'], 'color' => 'var(--sg-ok)'], ['label' => '31–90 días', 'value' => $x['d90'], 'color' => 'var(--sg-warn)'],
  ['label' => '91–180 días', 'value' => $x['d180'], 'color' => 'var(--sg-serio)'], ['label' => 'Más de 180 días', 'value' => $x['viejo'], 'color' => 'var(--sg-crit)'], ['label' => $txtSin, 'value' => $x['sin'], 'color' => 'var(--sg-neutro)']];
$pa = $g['parches']; $pa90 = $pa['total'] ? round(($pa['d30'] + $pa['d90']) / $pa['total'] * 100) : 0;
$charts['gPar'] = ['dona', ['titulo' => 'Días desde el último parche', 'centro' => ['valor' => $pa90 . ' %', 'texto' => 'en 90 días'], 'items' => $tramosEdad($pa, 'Sin dato'),
  'vacio' => 'Se llena con la recolección del SO (fecha del último paquete instalado).']];
$re = $g['reinicios'];
$charts['gReb'] = ['tramos', ['titulo' => 'Días desde el último reinicio', 'segs' => $tramosEdad($re, 'Sin dato'), 'vacio' => 'Se llena con la recolección del SO.']];
/* Ambientes: colores categóricos en orden fijo; más de 5 → «Otros» */
$am = array_values(array_filter($g['ambientes'], fn($x) => !$x['sin'])); $amSin = array_sum(array_column(array_filter($g['ambientes'], fn($x) => $x['sin']), 'value'));
if (count($am) > 5) { $otros = array_sum(array_column(array_slice($am, 4), 'value')); $am = array_slice($am, 0, 4); $am[] = ['label' => 'Otros', 'value' => $otros]; }
$amIt = array_map(fn($x, $i) => ['label' => $x['label'], 'value' => $x['value'], 'color' => 'var(--sg-' . ($i + 1) . ')'], $am, array_keys($am));
if ($amSin) $amIt[] = ['label' => 'Sin ambiente', 'value' => $amSin, 'color' => 'var(--sg-neutro)'];
$charts['gAmb'] = ['dona', ['titulo' => 'Servidores por ambiente', 'items' => $amIt, 'centro' => ['texto' => 'servidores'], 'vacio' => 'Asigna ambientes en Servidores o con reglas en Ambientes.']];
/* Software descubierto */
$ds = $g['dsc'];
$charts['gDsc'] = ['barrasH', ['titulo' => 'Servidores por tipo de software', 'serie' => 'Servidores', 'vacio' => 'Escanea servidores en Software descubierto: aquí sale cuántos tienen bases de datos, SAP, servidores web…',
  'items' => array_map(fn($x) => ['label' => $x['label'], 'value' => (int) $x['value'], 'color' => 'var(--sg-1)', 'href' => '/descubrimiento/componentes'], $ds['cat'])]];
$charts['gDscTop'] = ['barrasH', ['titulo' => 'Productos en más servidores', 'serie' => 'Servidores', 'vacio' => 'Aún no hay software descubierto.',
  'items' => array_map(fn($x) => ['label' => $x['label'], 'value' => (int) $x['value'], 'color' => 'var(--sg-1)', 'nota' => $x['categoria'], 'href' => '/descubrimiento/componentes'], $ds['prod'])]];
/* Healthcheck, clusters y postcuántico: estados con su color reservado */
$sa = $g['salud'];
$charts['gSal'] = ['dona', ['titulo' => 'Healthcheck: peor resultado por servidor', 'centro' => ['valor' => number_format(array_sum($sa)), 'texto' => 'revisados'], 'items' => [
  ['label' => 'Crítico', 'value' => $sa['CRIT'], 'color' => 'var(--sg-crit)', 'href' => '/salud'], ['label' => 'Advertencia', 'value' => $sa['WARN'], 'color' => 'var(--sg-warn)', 'href' => '/salud'],
  ['label' => 'Sano', 'value' => $sa['OK'], 'color' => 'var(--sg-ok)', 'href' => '/salud'], ['label' => 'No se pudo revisar', 'value' => $sa['ERROR'], 'color' => 'var(--sg-neutro)', 'href' => '/salud']],
  'vacio' => 'Corre un healthcheck en Healthcheck: aquí sale cuántos servidores están sanos, con advertencias o críticos.']];
$cl = $g['clusters'];
$charts['gClu'] = ['dona', ['titulo' => 'Clusters por estado', 'centro' => ['texto' => 'clusters'], 'items' => [
  ['label' => 'Sano', 'value' => $cl['ok'] ?? 0, 'color' => 'var(--sg-ok)', 'href' => '/salud/clusters'], ['label' => 'Con alertas', 'value' => ($cl['alerta'] ?? 0) + ($cl['incompleto'] ?? 0), 'color' => 'var(--sg-warn)', 'href' => '/salud/clusters'],
  ['label' => 'Detenido', 'value' => $cl['desarmado'] ?? 0, 'color' => 'var(--sg-crit)', 'href' => '/salud/clusters'], ['label' => 'Aislado (clon)', 'value' => $cl['aislado'] ?? 0, 'color' => 'var(--sg-neutro)', 'href' => '/salud/clusters']],
  'vacio' => 'Los clusters aparecen solos con la recolección del SO (Pacemaker, Oracle RAC…).']];
$pq = $g['pqc'];
$charts['gPqc'] = ['dona', ['titulo' => 'SSH postcuántico', 'centro' => ['valor' => number_format($pq['hibrido'] + $pq['clasico'] + $pq['error']), 'texto' => 'revisados'], 'items' => [
  ['label' => 'Híbrido postcuántico', 'value' => $pq['hibrido'], 'color' => 'var(--sg-ok)', 'href' => '/postcuantico'], ['label' => 'Solo clásico', 'value' => $pq['clasico'], 'color' => 'var(--sg-warn)', 'href' => '/postcuantico'],
  ['label' => 'Sin respuesta', 'value' => $pq['error'], 'color' => 'var(--sg-neutro)', 'href' => '/postcuantico']],
  'vacio' => 'Revisa servidores en Preparación postcuántica: aquí sale cuántos SSH ya negocian algoritmos híbridos.']];
/* VMware */
$vm = $g['vmware'];
$charts['gVm'] = ['columnas', ['titulo' => 'VMs por datacenter', 'x' => $vm['x'], 'series' => [['nombre' => 'Encendidas', 'vals' => $vm['series'][0]['vals'], 'color' => 'var(--sg-1)'],
  ['nombre' => 'Apagadas', 'vals' => $vm['series'][1]['vals'], 'color' => 'var(--sg-neutro)']], 'vacio' => 'Se llena con el barrido de VMware.']];
/* ---------- Pulso de la flota: mosaicos con tendencia ---------- */
$estPct = fn($p) => $p === null ? 'info' : ($p >= 90 ? 'ok' : ($p >= 75 ? 'warn' : 'crit'));
$estTxt = ['ok' => 'Cumple la meta', 'warn' => 'Cerca de la meta', 'crit' => 'Lejos de la meta', 'info' => ''];
$sumaSeries = fn($x) => array_map(fn($j) => array_sum(array_map(fn($s) => (int) ($s['vals'][$j] ?? 0), $x['series'])), array_keys($x['x']));
$c0 = $g['cumplimiento'][0] ?? null; $evo0 = null;
foreach ($g['evolucion'] as $se) if ($c0 && $se['nombre'] === $c0['nombre']) $evo0 = $se;
$evoVals = $evo0 ? array_map(fn($p) => (float) $p[1], $evo0['pts']) : [];
$evoDelta = null;
if ($evo0 && count($evo0['pts']) > 1) {   // contra el último punto de hace 30 días o más (si no hay, contra el primero)
  $lim = date('Y-m-d', strtotime('-30 days')); $ref = $evo0['pts'][0];
  foreach ($evo0['pts'] as $pt) if ($pt[0] <= $lim) $ref = $pt;
  $evoDelta = round(end($evoVals) - (float) $ref[1], 1);
}
$camSem = $sumaSeries($g['cambios']); $actDia = $sumaSeries($g['actividad']);
$pqTot = $pq['hibrido'] + $pq['clasico'] + $pq['error']; $pqPct = $pqTot ? round($pq['hibrido'] / $pqTot * 100) : null;
$cveEsc = (int) $v['escaneados'];
$pulso = [
  'pCum' => ['titulo' => 'Cumplimiento', 'icono' => 'shield-check', 'valor' => $c0['prom'] ?? null, 'dec' => 1, 'suf' => ' %', 'estado' => $estPct($c0['prom'] ?? null), 'estadoTxt' => $estTxt[$estPct($c0['prom'] ?? null)],
    'sub' => $c0 ? $c0['nombre'] . ' · ' . $c0['n'] . ' srv' : \App\Core\I18n::t('mide servidores en Cumplimiento'), 'serie' => array_slice($evoVals, -40), 'href' => '/csd',
    'delta' => $evoDelta !== null ? ['v' => $evoDelta, 'dec' => 1, 'suf' => ' pts', 'texto' => 'en 30 días', 'bueno' => 'sube'] : null],
  'pPar' => ['titulo' => 'Parchados', 'icono' => 'bandaid', 'valor' => $pa['total'] ? $pa90 : null, 'suf' => ' %', 'estado' => $estPct($pa['total'] ? $pa90 : null), 'estadoTxt' => 'meta 90 %',
    'sub' => number_format($pa['d30'] + $pa['d90']) . ' / ' . number_format($pa['total']) . ' · ' . \App\Core\I18n::t('en los últimos 90 días'), 'anillo' => $pa90, 'href' => '/servidores'],
  'pCve' => ['titulo' => 'Con aviso crítico', 'icono' => 'bug', 'valor' => $cveEsc ? (int) $v['crit'] : null, 'estado' => $cveEsc ? ($v['crit'] ? 'crit' : 'ok') : 'info', 'estadoTxt' => $v['crit'] ? 'Hay servidores con avisos críticos' : 'Sin avisos críticos',
    'sub' => $cveEsc ? \App\Core\I18n::t('servidores') . ' · ' . number_format($cveEsc) . ' ' . \App\Core\I18n::t('escaneados') : \App\Core\I18n::t('escanea en Vulnerabilidades'), 'anillo' => $cveEsc ? round($v['crit'] / $cveEsc * 100) : null, 'href' => '/cve'],
  'pPqc' => ['titulo' => 'SSH híbrido PQC', 'icono' => 'shield-lock', 'valor' => $pqPct, 'suf' => ' %', 'estado' => $pqPct === null ? 'info' : ($pqPct >= 90 ? 'ok' : ($pqPct >= 50 ? 'warn' : 'serio')), 'estadoTxt' => 'meta: todo híbrido',
    'sub' => $pqTot ? number_format($pq['hibrido']) . ' / ' . number_format($pqTot) . ' ' . \App\Core\I18n::t('servidores') : \App\Core\I18n::t('revisa en Postcuántico'), 'anillo' => $pqPct, 'href' => '/postcuantico'],
  'pCam' => ['titulo' => 'Cambios esta semana', 'icono' => 'arrow-left-right', 'valor' => end($camSem) ?: 0, 'estado' => 'info', 'sub' => \App\Core\I18n::t('VMware y GCP · 12 semanas'), 'serie' => $camSem, 'href' => '/cambios',
    'delta' => count($camSem) > 1 ? ['v' => end($camSem) - $camSem[count($camSem) - 2], 'texto' => 'vs. semana pasada', 'bueno' => 'neutro'] : null],
  'pAct' => ['titulo' => 'Corridas (30 días)', 'icono' => 'activity', 'valor' => array_sum($actDia), 'estado' => 'info', 'sub' => \App\Core\I18n::t('barridos, recolecciones y mediciones'), 'serie' => $actDia, 'href' => '/corridas',
    'delta' => ['v' => array_sum(array_slice($actDia, -7)), 'texto' => 'en los últimos 7 días', 'bueno' => 'neutro']],
];
// el traductor no entra a los scripts: los textos de los mosaicos se traducen aquí
$tr = fn($x) => \App\Core\I18n::t($x);
foreach ($pulso as $k => $d) {
  foreach (['titulo', 'estadoTxt'] as $c) if (!empty($d[$c])) $d[$c] = $tr($d[$c]);
  if (!empty($d['delta']['texto'])) $d['delta']['texto'] = $tr($d['delta']['texto']);
  $charts[$k] = ['mosaico', $d];
}
?>
<div class="sg-tablero">
<div class="d-flex align-items-center mt-1 mb-2"><h6 class="mb-0 text-uppercase small fw-bold text-body-secondary"><i class="bi bi-heart-pulse me-1"></i><span>Pulso de</span> <?= e($cta['nombre']) ?></h6>
  <small class="ms-auto text-body-secondary">Lo más importante de un vistazo · clic para ir al detalle</small></div>
<div class="row g-3 mb-4">
  <?php foreach (array_keys($pulso) as $k): ?><div class="col-6 col-md-4 col-xl-2"><div id="<?= $k ?>" class="h-100"></div></div><?php endforeach ?>
</div>
<div class="d-flex align-items-center mt-1 mb-2"><h6 class="mb-0 text-uppercase small fw-bold text-body-secondary"><i class="bi bi-graph-up-arrow me-1"></i><span>Panorama de</span> <?= e($cta['nombre']) ?></h6>
  <small class="ms-auto text-body-secondary">Se actualiza solo con cada barrido, recolección y medición · pasa el mouse sobre las gráficas</small></div>

<div class="row g-3 mb-3">
  <div class="col-xl-5"><div class="atl-card h-100"><?= $card('gMed0', 'shield-check', 'Cumplimiento por estándar', 'última medición de cada servidor') ?>
    <div class="p-3"><?php if (!$g['cumplimiento']): ?><div id="gMed0"></div><?php else: ?><div class="row g-3">
      <?php foreach (array_slice($g['cumplimiento'], 0, 3) as $i => $c): ?>
        <div class="col"><div class="text-center small fw-semibold text-truncate mb-1" title="<?= e($c['nombre']) ?>"><?= e($c['nombre']) ?></div><div id="gMed<?= $i ?>"></div><div id="gTra<?= $i ?>" class="mt-2"></div></div>
      <?php endforeach ?></div><?php endif ?></div></div></div>
  <div class="col-xl-7"><div class="atl-card h-100"><?= $card('gEvo', 'graph-up', 'Evolución del cumplimiento', 'promedio diario · 120 días') ?><div class="p-3" id="gEvo"></div></div></div>
</div>

<div class="row g-3 mb-3">
  <div class="col-lg-4"><div class="atl-card h-100"><?= $card('gSo', 'pie-chart', 'Servidores por SO') ?><div class="p-3" id="gSo"></div></div></div>
  <div class="col-lg-4"><div class="atl-card h-100"><?= $card('gSit', 'geo-alt', 'Servidores por sitio') ?><div class="p-3" id="gSit"></div></div></div>
  <div class="col-lg-4"><div class="atl-card h-100"><?= $card('gPeo', 'sort-down', 'Los 10 más bajos', e($g['peores']['estandar'])) ?><div class="p-3" id="gPeo"></div></div></div>
</div>

<div class="row g-3 mb-3">
  <div class="col-lg-6"><div class="atl-card h-100"><?= $card('gCam', 'arrow-left-right', 'Cambios en la infraestructura', 'por semana · 12 semanas') ?><div class="p-3" id="gCam"></div></div></div>
  <div class="col-lg-6"><div class="atl-card h-100"><?= $card('gAct', 'activity', 'Actividad de Shikata', 'corridas por día · 30 días') ?><div class="p-3" id="gAct"></div></div></div>
</div>

<div class="row g-3 mb-3">
  <div class="col-lg-5"><div class="atl-card h-100"><?= $card('gOsc', 'search', 'OpenSCAP en los servidores', 'requisito para CIS') ?><div class="p-3" id="gOsc"></div></div></div>
  <div class="col-lg-7"><div class="atl-card h-100"><div class="card-header"><i class="bi bi-lightning-charge me-2"></i>Aplicar CIS</div>
    <div class="p-3"><div class="row g-3">
      <?php foreach ([['eye', $g['cis']['sims'], 'Simulaciones'], ['lightning-charge', $g['cis']['apl'], 'Aplicaciones'], ['hdd-stack', $g['cis']['srv'], 'Servidores endurecidos'], ['check2-all', $g['cis']['reglas'], 'Reglas corregidas']] as [$i, $n, $t]): ?>
        <div class="col-6 col-md-3"><div class="sg-kpi"><i class="bi bi-<?= $i ?> ico"></i><div><div class="v" data-sg-cuenta="<?= (int) $n ?>"><?= number_format($n) ?></div><div class="t"><?= $t ?></div></div></div></div>
      <?php endforeach ?></div>
      <p class="small text-body-secondary mb-0 mt-3"><i class="bi bi-info-circle me-1"></i>Cada aplicación respalda /etc y vuelve a medir: el % de después entra a «Cumplimiento por estándar» y a la evolución.
        <?php if (puede('operador')): ?><a href="/cis">Ir a Aplicar CIS →</a><?php endif ?></p></div></div></div>
</div>

<div class="row g-3 mb-3">
  <div class="col-lg-5"><div class="atl-card h-100"><?= $card('gCve', 'bug', 'Vulnerabilidades (CVE)', $v['reinicio'] ? $v['reinicio'] . ' con kernel nuevo sin reiniciar' : 'último escaneo de cada servidor') ?><div class="p-3" id="gCve"></div></div></div>
  <div class="col-lg-7"><div class="atl-card h-100"><?= $card('gCveTop', 'list-ol', 'Avisos más comunes en la flota', 'críticos e importantes · clic para ver los servidores') ?><div class="p-3" id="gCveTop"></div></div></div>
</div>
<div class="row g-3 mb-3">
  <div class="col-lg-5"><div class="atl-card h-100"><?= $card('gAcc', 'person-lock', 'Cuentas y sudo', ($a['vencidas'] || $a['por_vencer'] ? $a['vencidas'] . ' vencidas · ' . $a['por_vencer'] . ' por vencer' : 'último escaneo de cada servidor')) ?><div class="p-3" id="gAcc"></div></div></div>
  <div class="col-lg-7"><div class="atl-card h-100"><?= $card('gAccTop', 'person-exclamation', 'Cuentas con root en la flota', 'sin contar root · color = peor hallazgo contra su rol') ?><div class="p-3" id="gAccTop"></div></div></div>
</div>
<div class="d-flex align-items-center mt-4 mb-2"><h6 class="mb-0 text-uppercase small fw-bold text-body-secondary"><i class="bi bi-hdd-stack me-1"></i>Operación de la flota</h6>
  <small class="ms-auto text-body-secondary">Lo que juntan Servidores, Software descubierto, Healthcheck, Postcuántico y VMware</small></div>
<div class="row g-3 mb-3">
  <div class="col-lg-4"><div class="atl-card h-100"><?= $card('gPar', 'bandaid', 'Parches', 'días desde el último paquete instalado') ?><div class="p-3" id="gPar"></div></div></div>
  <div class="col-lg-4"><div class="atl-card h-100"><?= $card('gReb', 'arrow-repeat', 'Reinicios', 'días desde el último arranque') ?><div class="p-3"><div id="gReb"></div>
    <div class="row g-3 mt-1"><div class="col-6"><div class="sg-kpi"><i class="bi bi-hourglass-split ico"></i><div><div class="v" data-sg-cuenta="<?= (int) $re['viejo'] ?>"><?= number_format($re['viejo']) ?></div><div class="t">más de 180 días sin reiniciar</div></div></div></div>
      <div class="col-6"><div class="sg-kpi"><i class="bi bi-bug ico"></i><div><div class="v" data-sg-cuenta="<?= (int) $v['reinicio'] ?>"><?= number_format($v['reinicio']) ?></div><div class="t">con kernel nuevo sin reiniciar (CVE)</div></div></div></div></div>
    <p class="small text-body-secondary mb-0 mt-3"><i class="bi bi-info-circle me-1"></i>Un servidor sin reiniciar en meses suele tener un kernel parchado que aún no corre.</p></div></div></div>
  <div class="col-lg-4"><div class="atl-card h-100"><?= $card('gAmb', 'layers', 'Ambientes', $amSin && !$am ? 'ningún servidor tiene ambiente asignado' : '') ?><div class="p-3" id="gAmb"></div></div></div>
</div>
<div class="row g-3 mb-3">
  <div class="col-lg-6"><div class="atl-card h-100"><?= $card('gDsc', 'boxes', 'Software descubierto', $ds['escaneados'] ? number_format($ds['escaneados']) . ' servidores escaneados · sin contar agentes' : 'último escaneo de cada servidor') ?><div class="p-3" id="gDsc"></div></div></div>
  <div class="col-lg-6"><div class="atl-card h-100"><?= $card('gDscTop', 'box-seam', 'Productos más comunes', 'bases de datos, SAP, middleware…') ?><div class="p-3" id="gDscTop"></div></div></div>
</div>
<div class="row g-3 mb-3">
  <div class="col-lg-4"><div class="atl-card h-100"><?= $card('gSal', 'heart-pulse', 'Healthcheck', 'último de cada servidor') ?><div class="p-3" id="gSal"></div></div></div>
  <div class="col-lg-4"><div class="atl-card h-100"><?= $card('gClu', 'diagram-3', 'Clusters') ?><div class="p-3" id="gClu"></div></div></div>
  <div class="col-lg-4"><div class="atl-card h-100"><?= $card('gPqc', 'shield-lock', 'Preparación postcuántica', $pq['debiles'] ? $pq['debiles'] . ' con algoritmos débiles' : 'SSH de cada servidor') ?><div class="p-3" id="gPqc"></div></div></div>
</div>
<div class="row g-3 mb-3">
  <div class="col-lg-7"><div class="atl-card h-100"><?= $card('gVm', 'hdd-network', 'VMware', 'VMs vigentes por datacenter, sin plantillas') ?><div class="p-3" id="gVm"></div></div></div>
  <div class="col-lg-5"><div class="atl-card h-100"><div class="card-header"><i class="bi bi-cpu me-2"></i>Capacidad asignada <small class="text-body-secondary fw-normal ms-1">VMs encendidas</small></div>
    <div class="p-3"><div class="row g-3">
      <?php foreach ([['power', $vm['kpi']['on'], 'VMs encendidas'], ['cpu', $vm['kpi']['vcpu'], 'vCPU asignadas'], ['memory', $vm['kpi']['ram_gb'], 'GB de RAM asignados'], ['exclamation-triangle', $vm['kpi']['sin_tools'], 'Encendidas sin VMware Tools']] as [$i, $n, $t]): ?>
        <div class="col-6"><div class="sg-kpi"><i class="bi bi-<?= $i ?> ico"></i><div><div class="v" data-sg-cuenta="<?= (int) $n ?>"><?= number_format($n) ?></div><div class="t"><?= $t ?></div></div></div></div>
      <?php endforeach ?></div>
      <p class="small text-body-secondary mb-0 mt-3"><i class="bi bi-info-circle me-1"></i>Sin VMware Tools, vCenter no ve la IP ni el hostname de la VM y no se puede apagar limpio. <a href="/vmware">Ir a VMware →</a></p></div></div></div>
</div>
</div><!-- /sg-tablero -->
<?php ob_start() ?>
<script>
(() => { const C = <?= json_encode($charts, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
  for (const id in C) { const box = document.getElementById(id); if (box) SG.montar(box, C[id][0], C[id][1]); } })();
</script>
<?php $scripts = ($scripts ?? '') . ob_get_clean() ?>

<?php if ($ansible): ?><div class="alert alert-warning"><i class="bi bi-exclamation-triangle me-2"></i><?= e($ansible) ?> El barrido de VMware sí funciona; la recolección del SO no.</div><?php endif ?>

<div class="row g-3">
  <div class="col-lg-5">
    <div class="atl-card h-100">
      <div class="card-header"><i class="bi bi-signpost-split me-2"></i>Cómo se arma el inventario de <b><?= e($cta['nombre']) ?></b></div>
      <ul class="list-group list-group-flush">
        <?php foreach ($pasos as $n => [$t, $ok, $u, $d]): ?>
          <li class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge rounded-pill text-bg-<?= $ok ? 'success' : 'secondary' ?> mt-1"><?= $ok ? '<i class="bi bi-check-lg"></i>' : $n + 1 ?></span>
            <div class="flex-grow-1"><b><?= e($t) ?></b><div class="small text-body-secondary"><?= e($d) ?></div></div>
            <?php if (puede('operador')): ?><a class="btn btn-sm btn-outline-primary" href="<?= $u ?>">Ir</a><?php endif ?>
          </li>
        <?php endforeach ?>
      </ul>
    </div>
  </div>
  <div class="col-lg-7">
    <div class="atl-card mb-3">
      <div class="card-header"><i class="bi bi-hdd-network me-2"></i>vCenters</div>
      <div class="table-responsive"><table class="table table-sm align-middle mb-0">
        <thead><tr><th>Nombre</th><th>Versión</th><th>Último barrido</th><th>Estado</th></tr></thead><tbody>
        <?php foreach ($vcenters as $v): ?>
          <tr><td><?= e($v['nombre']) ?><div class="small text-body-secondary"><?= e($v['host']) ?></div></td><td class="small"><?= e($v['version'] ?? '—') ?></td><td><?= fecha($v['ultimo_barrido'], true) ?></td>
          <td><?= $v['ultimo_estado'] === 'ok' ? '<span class="badge text-bg-success">OK</span>' : ($v['ultimo_estado'] ? '<span class="badge text-bg-danger" title="' . e(error_humano($v['ultimo_error'])) . '">Error</span>' : '<span class="badge text-bg-secondary">Sin barrer</span>') ?></td></tr>
        <?php endforeach ?>
        <?php if (!$vcenters): ?><tr><td colspan="4" class="text-body-secondary">Sin vCenters.</td></tr><?php endif ?>
      </tbody></table></div>
    </div>
    <div class="atl-card mb-3"><div class="card-header d-flex"><span><i class="bi bi-activity me-2"></i>Último barrido <small class="text-body-secondary fw-normal"><?= fecha($ultBarrido, true) ?></small></span><a class="ms-auto small" href="/cambios">Ver cambios</a></div>
      <div class="p-3 d-flex flex-wrap gap-2">
        <?php foreach ($ultCambios as $k): ?><a class="atl-chip" href="/cambios?periodo=ultimo&tipo=<?= e($k['tipo']) ?>"><?= cambio_badge($k['tipo'], null, null, false) ?><b><?= $k['n'] ?></b> <?= e(App\Services\Barrido::TIPOS[$k['tipo']][0] ?? $k['tipo']) ?></a><?php endforeach ?>
        <?php if (!$ultCambios): ?><span class="text-body-secondary small">Sin cambios registrados: el siguiente barrido comparará contra el anterior y marcará VMs nuevas, apagadas, renombradas, etc.</span><?php endif ?>
      </div></div>
    <div class="row g-3">
      <div class="col-md-6"><div class="atl-card h-100"><div class="card-header">SO según VMware</div><ul class="list-group list-group-flush small">
        <?php foreach ($osvm as $o): ?><li class="list-group-item d-flex"><span class="text-truncate"><?= e($o['so']) ?></span><b class="ms-auto"><?= $o['n'] ?></b></li><?php endforeach ?></ul></div></div>
      <div class="col-md-6"><div class="atl-card h-100"><div class="card-header">SO según el servidor</div><ul class="list-group list-group-flush small">
        <?php foreach ($so as $o): ?><li class="list-group-item d-flex"><span><?= e($o['so']) ?></span><b class="ms-auto"><?= $o['n'] ?></b></li><?php endforeach ?></ul></div></div>
    </div>
  </div>
</div>
