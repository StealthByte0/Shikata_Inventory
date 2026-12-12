<?php
/** @var array $h @var bool $gest */
use App\Core\I18n;
use App\Services\Dependencias as Dep;
$extraTabs = '<a class="btn btn-sm btn-outline-secondary ms-auto" href="/dependencias/hallazgos' . ($gest ? '' : '?gestion=1') . '">' . ($gest ? 'Ocultar' : 'Incluir') . ' SSH, monitoreo y agentes</a>';
$tab = 'hallazgos'; require __DIR__ . '/_tabs.php';
$op = puede('operador');
$nodo = fn($id, $nom) => str_starts_with($id, 's') ? '<a class="fw-semibold text-decoration-none" href="/dependencias/servidor?id=' . (int) substr($id, 1) . '">' . e($nom) . '</a>' : '<code>' . e($nom) . '</code>';
$lista = function (array $xs, int $max = 4) { $v = array_values($xs); return e(implode(', ', array_slice($v, 0, $max))) . (count($v) > $max ? ' <span class="text-body-secondary">+' . (count($v) - $max) . '</span>' : ''); };
// Botón «Aceptar» con su motivo; si ya está aceptado, quién, cuándo, por qué y «Quitar»
$aceptar = function (array $g, string $titulo) use ($op) {
  if ($g['ok']) return '<div class="small"><span class="badge text-bg-success"><i class="bi bi-check2-circle me-1"></i>Aceptado</span> <span class="text-body-secondary">' . e((string) $g['ok']['usuario']) . ' · ' . fecha($g['ok']['fecha'], true) . '</span>'
    . '<div class="text-body-secondary fst-italic">«' . e($g['ok']['motivo']) . '»</div>'
    . ($op ? '<form method="post" action="/dependencias/aceptar" class="d-inline"><input type="hidden" name="_csrf" value="' . e(csrf_token()) . '"><input type="hidden" name="clave" value="' . e($g['clave']) . '"><input type="hidden" name="quitar" value="1"><button class="btn btn-link btn-sm p-0">Quitar</button></form>' : '') . '</div>';
  if (!$op) return '';
  return '<details class="dep-acep"><summary class="btn btn-sm btn-outline-success py-0"><i class="bi bi-check2 me-1"></i>Aceptar</summary>'
    . '<form method="post" action="/dependencias/aceptar" class="mt-2 d-flex gap-1"><input type="hidden" name="_csrf" value="' . e(csrf_token()) . '"><input type="hidden" name="clave" value="' . e($g['clave']) . '"><input type="hidden" name="titulo" value="' . e($titulo) . '">'
    . '<input name="motivo" class="form-control form-control-sm" required minlength="5" maxlength="500" placeholder="' . e(I18n::t('Motivo: por qué es aceptable')) . '" aria-label="Motivo"><button class="btn btn-sm btn-success">OK</button></form></details>';
};
$ab = $h['abiertos'];
$mos = [
  'hCru' => ['titulo' => I18n::t('PROD ↔ no PROD'), 'icono' => 'sign-intersection', 'valor' => $ab['cruces'], 'estado' => $ab['cruces'] ? 'crit' : 'ok', 'href' => '#cruces',
    'estadoTxt' => I18n::t($ab['cruces'] ? 'Hay conexiones entre producción y no producción' : 'Sin conexiones entre producción y no producción'), 'sub' => I18n::t('pares de servidores por revisar')],
  'hCla' => ['titulo' => I18n::t('Sin cifrar'), 'icono' => 'unlock', 'valor' => $ab['claro'], 'estado' => $ab['claro'] ? 'serio' : 'ok', 'href' => '#claro',
    'estadoTxt' => I18n::t($ab['claro'] ? 'Hay servicios que viajan sin cifrar' : 'Nada viaja sin cifrar'), 'sub' => I18n::t('servicios en claro (Telnet, FTP, HTTP, LDAP…)')],
  'hExt' => ['titulo' => I18n::t('Fuera del inventario'), 'icono' => 'question-diamond', 'valor' => $ab['ext'], 'estado' => $ab['ext'] ? 'warn' : 'ok', 'href' => '#ext',
    'estadoTxt' => I18n::t($ab['ext'] ? 'Revisa si deben darse de alta en el inventario' : 'Todo está en el inventario'), 'sub' => I18n::t('redes con IPs que no están en Shikata')],
  'hPue' => ['titulo' => I18n::t('Puertos sin identificar'), 'icono' => 'tag', 'valor' => $ab['puertos'], 'estado' => $ab['puertos'] ? 'warn' : 'ok', 'href' => '#puertos',
    'estadoTxt' => I18n::t($ab['puertos'] ? 'Nómbralos para que el mapa diga qué servicio es' : 'Todos los puertos tienen nombre'), 'sub' => I18n::t('ni el puerto ni el proceso dicen qué servicio es')],
  'hNue' => ['titulo' => I18n::t('Nuevas (7 días)'), 'icono' => 'stars', 'valor' => $h['nNuevas'], 'estado' => 'info', 'href' => '#nuevas', 'sub' => I18n::t('dependencias vistas por primera vez')],
];
?>
<div class="sg-tablero">
<div class="row g-3 mb-3"><?php foreach (array_keys($mos) as $k): ?><div class="col-6 col-md-4 col-xl"><div id="<?= $k ?>" class="h-100"></div></div><?php endforeach ?></div>
</div>
<p class="small text-body-secondary"><i class="bi bi-info-circle me-1"></i>Lo que se acepta deja de contar como hallazgo abierto, pero no desaparece: queda abajo con quién lo aceptó, cuándo y por qué, y en la Bitácora. <?= $op ? '' : 'Para aceptar o nombrar puertos se necesita el rol operador.' ?></p>

<div class="atl-card mb-3" id="cruces">
  <div class="card-header"><i class="bi bi-sign-intersection me-2 text-danger"></i>Conexiones entre producción y no producción <small class="text-body-secondary fw-normal ms-1"><?= count($h['cruces']) ?> · <?= $ab['cruces'] ?> abiertos</small></div>
  <?php if (!$h['cruces']): ?><div class="sg-vacio"><i class="bi bi-check2-circle"></i><div>Nada cruza entre producción y no producción en lo que se ha visto.</div></div>
  <?php else: ?>
  <table class="table table-sm table-hover align-middle mb-0 small atl-dt atl-izq" data-pagina="25">
    <thead class="table-light"><tr><th>Origen (cliente)</th><th></th><th>Destino (servicio)</th><th>Servicios · puerto</th><th>Fotos</th><th>Última vez</th><th>Revisión</th></tr></thead><tbody>
    <?php foreach ($h['cruces'] as $g): ?><tr class="<?= $g['ok'] ? 'opacity-75' : '' ?>">
      <td data-order="<?= e($g['o_nombre']) ?>"><?= $nodo($g['o'], $g['o_nombre']) ?> <span class="badge <?= $g['o_prod'] ? 'text-bg-danger' : 'text-bg-light border' ?> fw-normal"><?= $g['o_prod'] ? 'PROD' : 'no PROD' ?></span></td>
      <td><i class="bi bi-arrow-right"></i></td>
      <td data-order="<?= e($g['d_nombre']) ?>"><?= $nodo($g['d'], $g['d_nombre']) ?> <span class="badge <?= !$g['o_prod'] ? 'text-bg-danger' : 'text-bg-light border' ?> fw-normal"><?= !$g['o_prod'] ? 'PROD' : 'no PROD' ?></span></td>
      <td><?= $lista($g['puertos'], 3) ?></td><td><?= (int) $g['vistas'] ?></td><td data-order="<?= e($g['ultima']) ?>"><?= fecha($g['ultima'], true) ?></td>
      <td><?= $aceptar($g, $g['o_nombre'] . ' → ' . $g['d_nombre']) ?></td></tr>
    <?php endforeach ?></tbody></table>
  <?php endif ?>
</div>

<div class="atl-card mb-3" id="claro">
  <div class="card-header"><i class="bi bi-unlock me-2" style="color:var(--sg-serio)"></i>Servicios sin cifrar <small class="text-body-secondary fw-normal ms-1"><?= count($h['claro']) ?> · <?= $ab['claro'] ?> abiertos · usuarios, contraseñas y datos viajan legibles en la red</small></div>
  <?php if (!$h['claro']): ?><div class="sg-vacio"><i class="bi bi-check2-circle"></i><div>No se vio Telnet, FTP, HTTP, LDAP sin cifrar ni otros protocolos en claro.</div></div>
  <?php else: ?>
  <table class="table table-sm table-hover align-middle mb-0 small atl-dt atl-izq" data-pagina="25">
    <thead class="table-light"><tr><th>Servidor que lo atiende</th><th>Puerto</th><th>Protocolo</th><th>Quién lo usa</th><th>Fotos</th><th>Última vez</th><th>Revisión</th></tr></thead><tbody>
    <?php foreach ($h['claro'] as $g): ?><tr class="<?= $g['ok'] ? 'opacity-75' : '' ?>">
      <td data-order="<?= e($g['d_nombre']) ?>"><?= $nodo($g['d'], $g['d_nombre']) ?></td><td><code><?= (int) $g['puerto'] ?></code></td><td><?= e($g['servicio']) ?></td>
      <td data-order="<?= count($g['clientes']) ?>"><b><?= count($g['clientes']) ?></b> · <?= $lista($g['clientes']) ?></td><td><?= (int) $g['vistas'] ?></td><td data-order="<?= e($g['ultima']) ?>"><?= fecha($g['ultima'], true) ?></td>
      <td><?= $aceptar($g, $g['servicio'] . ' en ' . $g['d_nombre']) ?></td></tr>
    <?php endforeach ?></tbody></table>
  <?php endif ?>
</div>

<div class="atl-card mb-3" id="ext">
  <div class="card-header d-flex flex-wrap align-items-center gap-2"><span><i class="bi bi-question-diamond me-2" style="color:var(--sg-warn)"></i>Fuera del inventario <small class="text-body-secondary fw-normal ms-1"><?= count($h['ext']) ?> redes · <?= $ab['ext'] ?> abiertas</small></span>
    <small class="text-body-secondary ms-auto">«Entran» = esas IPs se conectan a tus servidores · «Salen» = tus servidores se conectan a ellas</small></div>
  <?php if (!$h['ext']): ?><div class="sg-vacio"><i class="bi bi-check2-circle"></i><div>Todas las IPs que se vieron están en el inventario.</div></div>
  <?php else: ?>
  <table class="table table-sm table-hover align-middle mb-0 small atl-dt atl-izq" data-pagina="25">
    <thead class="table-light"><tr><th>Red</th><th>IPs</th><th>Con quién habla</th><th>Servicios · puerto</th><th title="Flujos que entran / salen">Entran / salen</th><th>Última vez</th><th>Revisión</th></tr></thead><tbody>
    <?php foreach ($h['ext'] as $g): $ips = array_keys($g['ips']); ?><tr class="<?= $g['ok'] ? 'opacity-75' : '' ?>">
      <td data-order="<?= e($g['red']) ?>"><code><?= e($g['red']) ?></code></td>
      <td data-order="<?= count($ips) ?>"><b><?= count($ips) ?></b> · <code class="small"><?= e(implode(', ', array_slice($ips, 0, 3))) ?></code><?= count($ips) > 3 ? ' <span class="text-body-secondary">+' . (count($ips) - 3) . '</span>' : '' ?>
        <?php if ($op && !$g['ok']): ?><form method="post" action="/equipos/agregar" class="d-inline"><input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
          <input type="hidden" name="lineas" value="<?= e(implode("\n", $ips)) ?>"><input type="hidden" name="nota" value="<?= e(I18n::t('Visto en Dependencias de aplicaciones')) ?>">
          <button class="btn btn-link btn-sm p-0 ms-1" title="Pasarlas a Equipos por IP para darlas de alta"><i class="bi bi-plus-circle"></i> <span>Dar de alta</span></button></form><?php endif ?></td>
      <td data-order="<?= count($g['servidores']) ?>"><b><?= count($g['servidores']) ?></b> · <?= $lista($g['servidores'], 3) ?></td>
      <td><?= $lista($g['puertos'], 3) ?></td><td data-order="<?= $g['entra'] + $g['sale'] ?>"><?= (int) $g['entra'] ?> / <?= (int) $g['sale'] ?></td>
      <td data-order="<?= e($g['ultima']) ?>"><?= fecha($g['ultima'], true) ?></td><td><?= $aceptar($g, 'Red ' . $g['red']) ?></td></tr>
    <?php endforeach ?></tbody></table>
  <?php endif ?>
</div>

<div class="row g-3 mb-3">
  <div class="col-xl-8"><div class="atl-card h-100" id="puertos">
    <div class="card-header"><i class="bi bi-tag me-2"></i>Puertos sin identificar <small class="text-body-secondary fw-normal ms-1">ni el puerto, ni Software descubierto, ni el proceso dicen qué servicio es · nómbralo y el mapa lo usa en todos lados</small></div>
    <?php if (!$h['puertos']): ?><div class="sg-vacio"><i class="bi bi-check2-circle"></i><div>Todos los puertos tienen nombre.</div></div>
    <?php else: ?>
    <table class="table table-sm table-hover align-middle mb-0 small atl-dt atl-izq" data-pagina="25">
      <thead class="table-light"><tr><th>Puerto</th><th>Flujos</th><th>Lo atienden</th><th>Proceso que escucha</th><th>Proceso cliente</th><?= $op ? '<th>Nombrar</th>' : '' ?></tr></thead><tbody>
      <?php foreach ($h['puertos'] as $g): ?><tr>
        <td data-order="<?= (int) $g['puerto'] ?>"><code><?= (int) $g['puerto'] ?></code></td><td><?= (int) $g['n'] ?></td>
        <td data-order="<?= count($g['destinos']) ?>"><b><?= count($g['destinos']) ?></b> · <?= $lista($g['destinos'], 2) ?></td>
        <td><?= $g['proc_srv'] ? $lista(array_keys($g['proc_srv']), 3) : '<span class="text-body-tertiary">—</span>' ?></td>
        <td><?= $g['proc_cli'] ? $lista(array_keys($g['proc_cli']), 3) : '<span class="text-body-tertiary">—</span>' ?></td>
        <?php if ($op): ?><td><form method="post" action="/dependencias/puerto" class="d-flex gap-1 align-items-center"><input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="puerto" value="<?= (int) $g['puerto'] ?>">
          <input name="nombre" class="form-control form-control-sm" style="min-width:9rem" required maxlength="80" placeholder="<?= e(I18n::t('Nombre del servicio')) ?>" aria-label="Nombre del servicio">
          <label class="form-check-label small text-nowrap" title="Es de gestión o monitoreo: se oculta con SSH, monitoreo y agentes"><input type="checkbox" name="gestion_p" value="1" class="form-check-input me-1">gestión</label>
          <button class="btn btn-sm btn-outline-primary">OK</button></form></td><?php endif ?></tr>
      <?php endforeach ?></tbody></table>
    <?php endif ?>
  </div></div>
  <div class="col-xl-4"><div class="atl-card h-100">
    <div class="card-header"><i class="bi bi-bookmark-check me-2"></i>Puertos con nombre <small class="text-body-secondary fw-normal ms-1"><?= count($h['catalogo']) ?></small></div>
    <?php if (!$h['catalogo']): ?><div class="p-3 small text-body-secondary">Todavía nadie ha nombrado puertos. Los nombres que pongas mandan sobre lo que Shikata adivina, en el mapa, los flujos, el impacto y el CSV.</div>
    <?php else: ?><ul class="list-group list-group-flush small">
      <?php foreach ($h['catalogo'] as $c): ?><li class="list-group-item d-flex align-items-center gap-2"><code><?= (int) $c['puerto'] ?></code><span class="fw-semibold"><?= e($c['nombre']) ?></span>
        <?= $c['gestion'] ? '<span class="badge text-bg-light border fw-normal">gestión</span>' : '' ?><span class="text-body-secondary ms-auto"><?= e((string) $c['usuario']) ?></span>
        <?php if ($op): ?><form method="post" action="/dependencias/puerto"><input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="puerto" value="<?= (int) $c['puerto'] ?>"><input type="hidden" name="quitar" value="1">
          <button class="btn btn-link btn-sm p-0 text-danger" title="Quitar el nombre" aria-label="Quitar el nombre"><i class="bi bi-x-circle"></i></button></form><?php endif ?></li>
      <?php endforeach ?></ul><?php endif ?>
  </div></div>
</div>

<div class="atl-card mb-3" id="nuevas">
  <div class="card-header"><i class="bi bi-stars me-2"></i>Dependencias nuevas <small class="text-body-secondary fw-normal ms-1">vistas por primera vez en los últimos 7 días · <?= number_format($h['nNuevas']) ?><?= $h['nNuevas'] > count($h['nuevas']) ? ' (aquí las ' . count($h['nuevas']) . ' más recientes)' : '' ?></small></div>
  <?php if (!$h['nuevas']): ?><div class="sg-vacio"><i class="bi bi-calendar-check"></i><div>Nada nuevo en la última semana.</div></div>
  <?php else: ?>
  <table class="table table-sm table-hover align-middle mb-0 small atl-dt atl-izq" data-pagina="25">
    <thead class="table-light"><tr><th>Origen (cliente)</th><th></th><th>Destino (servicio)</th><th>Puerto</th><th>Servicio</th><th>Primera vez</th><th>Fotos</th></tr></thead><tbody>
    <?php foreach ($h['nuevas'] as $x): ?><tr><td data-order="<?= e($x['o_nombre']) ?>"><?= $nodo($x['o'], $x['o_nombre']) ?></td><td><i class="bi bi-arrow-right"></i></td><td data-order="<?= e($x['d_nombre']) ?>"><?= $nodo($x['d'], $x['d_nombre']) ?></td>
      <td><code><?= (int) $x['puerto'] ?></code></td><td><?= e($x['servicio']) ?></td><td data-order="<?= e($x['primera']) ?>"><?= fecha($x['primera'], true) ?></td><td><?= (int) $x['vistas'] ?></td></tr><?php endforeach ?>
  </tbody></table>
  <?php endif ?>
</div>
<?php ob_start() ?>
<script>
(() => { const C = <?= json_encode(array_map(fn($d) => ['mosaico', $d], $mos), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
  for (const id in C) { const b = document.getElementById(id); if (b) SG.montar(b, C[id][0], C[id][1]); } })();
</script>
<?php $scripts = ($scripts ?? '') . ob_get_clean() ?>
