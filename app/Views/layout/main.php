<?php
use App\Core\Auth;
$ruta = '/' . trim(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/');
$yo = Auth::usuario();
$rolInfo = Auth::ROLES[$yo['rol'] ?? 'consulta'];
// [ruta, texto, icono, rol mínimo]
$menu = [
    'Inventario' => [
        ['/', 'Tablero', 'speedometer2', 'consulta'],
        ['/mapa', 'Mapa de relaciones', 'share', 'consulta'],
        ['/servidores', 'Servidores', 'server', 'consulta'],
        ['/grupos', 'Grupos de aplicación', 'grid-1x2', 'consulta'],
        ['/vmware', 'VMs en VMware', 'boxes', 'consulta'],
        ['/gcp', 'VMs en GCP', 'google', 'consulta'],
        ['/cambios', 'Cambios VMware/GCP', 'activity', 'consulta'],
        ['/sin-acceso', 'Sin acceso', 'shield-lock', 'consulta'],
    ],
    'Descubrimiento' => [
        ['/conexiones', 'Conexiones', 'plug', 'operador'],
        ['/equipos', 'Equipos por IP', 'pc-display', 'consulta'],
        ['/descubrimiento', 'Software descubierto', 'radar', 'consulta'],
        ['/dependencias', 'Dependencias de aplicaciones', 'diagram-2', 'consulta'],
        ['/corridas', 'Barridos y recolección', 'arrow-repeat', 'consulta'],
    ],
    'Salud' => [
        ['/salud', 'Healthcheck', 'heart-pulse', 'consulta'],
        ['/salud/clusters', 'Healthcheck de clusters', 'diagram-3', 'consulta'],
    ],
    'Automatización' => [
        ['/programaciones', 'Programaciones', 'calendar-check', 'consulta'],
        ['/admin/alertas', 'Alertas de cambios', 'bell', 'admin'],
    ],
    'Seguridad' => [
        ['/csd', 'Cumplimiento', 'shield-check', 'consulta'],
        ['/csd/estandares', 'Estándares (CSD / CIS)', 'collection', 'consulta'],
        ['/cis', 'Aplicar CIS', 'tools', 'operador'],
        ['/cve', 'Vulnerabilidades', 'bug', 'consulta'],
        ['/accesos', 'Cuentas y sudo', 'person-lock', 'consulta'],
        ['/postcuantico', 'Preparación postcuántica', 'shield-lock', 'consulta'],
        ['/verificar', 'Verificar documento', 'patch-check', 'consulta'],
        ['/csd/catalogo', 'Catálogo CSD', 'journal-check', 'consulta'],
    ],
    'Reportes' => [
        ['/reportes', 'Centro de reportes', 'file-earmark-bar-graph', 'consulta'],
    ],
    'Ayuda' => [
        ['/ayuda', 'Manual de uso', 'life-preserver', 'consulta'],
    ],
    'Administración' => [
        ['/admin/cuentas', 'Cuentas', 'buildings', 'admin'],
        ['/admin/ambientes', 'Ambientes', 'layers', 'admin'],
        ['/admin/usuarios', 'Usuarios y roles', 'people', 'admin'],
        ['/admin/sso', 'Inicio de sesión único (SSO)', 'person-badge', 'admin'],
        ['/admin/cripto', 'Respaldos cifrados', 'safe', 'admin'],
        ['/admin/bitacora', 'Bitácora', 'clock-history', 'admin'],
        ['/admin/integridad', 'Integridad de registros', 'patch-check', 'admin'],
    ],
];
// Menú lateral: ícono y color por sección
$grupoMeta = ['Inventario' => ['hdd-stack', '#3b82f6'], 'Descubrimiento' => ['radar', '#06b6d4'], 'Salud' => ['heart-pulse', '#22c55e'],
    'Automatización' => ['lightning-charge', '#a855f7'], 'Seguridad' => ['shield-lock', '#ef4444'], 'Reportes' => ['bar-chart-line', '#f59e0b'],
    'Ayuda' => ['life-preserver', '#14b8a6'], 'Administración' => ['gear', '#94a3b8']];
$cuentas = App\Core\Cuenta::disponibles();
$cta = App\Core\Cuenta::actual();
$asis = App\Services\Asistente::siguiente();
// activo = el prefijo más largo que coincide
$mejor = ''; $grupoActivo = '';
$icoActivo = 'grid';
foreach ($menu as $g => $items) foreach ($items as [$r, , $ico]) {
    $ok = $r === '/' ? $ruta === '/' : ($ruta === $r || str_starts_with($ruta, $r . '/'));
    if ($ok && strlen($r) > strlen($mejor)) { $mejor = $r; $grupoActivo = $g; $icoActivo = $ico; }
}
$tot = $cta ? App\Core\Database::val("SELECT COUNT(*) FROM servidores WHERE cuenta_id = ? AND estado = 'activo'", [$cta['id']]) : 0;
// Contadores vivos del menú (consultas baratas, guardadas 2 min en la sesión)
$menuCnt = [];
if ($cta) {
    $mc = $_SESSION['menu_cnt'] ?? null;
    if (!$mc || $mc['cta'] !== $cta['id'] || $mc['t'] < time() - 120) {
        $q = fn($sql) => (int) (App\Core\Database::val($sql, [$cta['id']]) ?? 0);
        $mc = ['cta' => $cta['id'], 't' => time(), 'n' => []];
        try {
            $mc['n']['/servidores'] = [(int) $tot, 'n'];
            $mc['n']['/cambios'] = [$q("SELECT (SELECT COUNT(*) FROM cambios_vmware WHERE cuenta_id = ?1 AND fecha >= datetime('now','localtime','-1 day'))
                + (SELECT COUNT(*) FROM cambios_gcp WHERE cuenta_id = ?1 AND fecha >= datetime('now','localtime','-1 day'))"), 'warn', 'Cambios en las últimas 24 h'];
            $mc['n']['/cve'] = [$q("SELECT COUNT(*) FROM cve_escaneos WHERE id IN (SELECT MAX(id) FROM cve_escaneos WHERE cuenta_id = ? AND estado = 'ok' GROUP BY servidor_id) AND criticos > 0"),
                'crit', 'Servidores con avisos críticos'];
            $mc['n']['/corridas'] = [$q("SELECT COUNT(*) FROM corridas WHERE cuenta_id = ? AND estado IN ('en_cola','corriendo')"), 'vivo', 'Trabajos en curso'];
        } catch (\Throwable $e) {}
        $_SESSION['menu_cnt'] = $mc;
    }
    $menuCnt = array_filter($mc['n'], fn($x) => $x[0] > 0);
}
$v = fn($f) => '?v=' . @filemtime(BASE_PATH . '/public' . $f);
?><!doctype html>
<html lang="<?= App\Core\I18n::idioma() ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($titulo ?? '') ?> · Shikata</title>
<link rel="icon" href="/assets/shikata-icon.png" type="image/png">
<script>(function(){try{var m=localStorage.getItem('atalaya-modo')||'empresa';var T={shikata:'dark',empresa:'light'};var d=T[m]?T[m]:m==='auto'?(matchMedia('(prefers-color-scheme: dark)').matches?'dark':'light'):m;document.documentElement.setAttribute('data-bs-theme',d);document.documentElement.setAttribute('data-theme','atalaya-'+(T[m]?m:d));}catch(e){}})();</script>
<link rel="preload" href="/vendor/fuentes/inter-latin-400-normal.woff2" as="font" type="font/woff2" crossorigin>
<link rel="preload" href="/vendor/fuentes/inter-latin-600-normal.woff2" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="/vendor/fuentes/fuentes.css<?= $v('/vendor/fuentes/fuentes.css') ?>">
<link rel="stylesheet" href="/vendor/bootstrap-icons/bootstrap-icons.min.css<?= $v('/vendor/bootstrap-icons/bootstrap-icons.min.css') ?>">
<link rel="stylesheet" href="/vendor/overlayscrollbars/overlayscrollbars.min.css<?= $v('/vendor/overlayscrollbars/overlayscrollbars.min.css') ?>">
<link rel="stylesheet" href="/vendor/adminlte/css/adminlte.min.css<?= $v('/vendor/adminlte/css/adminlte.min.css') ?>">
<link rel="stylesheet" href="/vendor/datatables/dataTables.bootstrap5.min.css<?= $v('/vendor/datatables/dataTables.bootstrap5.min.css') ?>">
<link rel="stylesheet" href="/assets/atalaya.css<?= $v('/assets/atalaya.css') ?>">
<link rel="stylesheet" href="/assets/shikata-tema.css<?= $v('/assets/shikata-tema.css') ?>">
<link rel="stylesheet" href="/assets/shikata-empresarial.css<?= $v('/assets/shikata-empresarial.css') ?>">
<link rel="stylesheet" href="/assets/atalaya-tour.css<?= $v('/assets/atalaya-tour.css') ?>">
<link rel="stylesheet" href="/assets/shikata-graficas.css<?= $v('/assets/shikata-graficas.css') ?>">
<link rel="stylesheet" href="/assets/shikata-menu.css<?= $v('/assets/shikata-menu.css') ?>">
<link rel="stylesheet" href="/assets/shikata-ui.css<?= $v('/assets/shikata-ui.css') ?>">
</head>
<body class="layout-fixed sidebar-expand-lg sidebar-open bg-body-tertiary atl">
<div class="app-wrapper">
  <nav class="app-header navbar navbar-expand bg-body atl-header">
    <div class="container-fluid">
      <ul class="navbar-nav align-items-center">
        <li class="nav-item"><a class="nav-link" data-lte-toggle="sidebar" href="#" role="button" aria-label="Mostrar u ocultar menú"><i class="bi bi-list"></i></a></li>
        <li class="nav-item dropdown">
          <a class="nav-link dropdown-toggle atl-cuenta" href="#" data-bs-toggle="dropdown" title="Cuenta activa">
            <?php if (!empty($cta['logo'])): ?><img src="<?= e($cta['logo']) ?>" alt="" class="atl-cuenta-logo me-2"><?php else: ?><i class="bi bi-buildings me-1" style="color:<?= e($cta['color'] ?? '#888') ?>"></i><?php endif ?><b><?= e($cta['nombre'] ?? 'Sin cuenta') ?></b>
          </a>
          <ul class="dropdown-menu">
            <li><h6 class="dropdown-header">Cambiar de cuenta</h6></li>
            <?php foreach ($cuentas as $c): ?>
              <li><form method="post" action="/cuenta/cambiar" class="m-0"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $c['id'] ?>"><input type="hidden" name="volver" value="<?= e($ruta) ?>">
                <button class="dropdown-item <?= ($cta['id'] ?? 0) == $c['id'] ? 'active' : '' ?>"><?php if (!empty($c['logo'])): ?><img src="<?= e($c['logo']) ?>" alt="" class="atl-cuenta-logo sm me-2"><?php else: ?><i class="bi bi-circle-fill me-2" style="color:<?= e($c['color']) ?>;font-size:.6rem"></i><?php endif ?><?= e($c['nombre']) ?></button></form></li>
            <?php endforeach ?>
            <?php if (!$cuentas): ?><li><span class="dropdown-item-text text-body-secondary">No tienes cuentas asignadas</span></li><?php endif ?>
            <?php if (puede('admin')): ?><li><hr class="dropdown-divider"></li><li><a class="dropdown-item" href="/admin/cuentas"><i class="bi bi-plus-lg me-2"></i>Administrar cuentas</a></li><?php endif ?>
          </ul>
        </li>
        <li class="nav-item d-none d-md-block"><span class="nav-link atl-pulso"><span class="dot"></span><?= number_format((int) $tot) ?> servidores activos</span></li>
      </ul>
      <a id="atlCorridaPill" class="atl-corrida-pill d-none ms-3" href="/corridas"></a>
      <form class="atl-buscar ms-3 d-none d-md-flex" action="/servidores" role="search">
        <i class="bi bi-search"></i>
        <input class="form-control" name="q" placeholder="Buscar servidor, IP, UUID o aplicativo…" value="<?= e($_GET['q'] ?? '') ?>" autocomplete="off" data-cmd>
        <kbd class="atl-kbd-k">Ctrl K</kbd>
      </form>
      <ul class="navbar-nav ms-auto align-items-center">
        <?php $lng = App\Core\I18n::idioma(); $aqui = $_SERVER['REQUEST_URI'] ?? '/'; ?>
        <?php if ($cta): $ntf = App\Services\Notificaciones::lista((int) $cta['id']); ?>
        <li class="nav-item dropdown" id="atlNotif">
          <a class="nav-link position-relative" href="#" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-label="Notificaciones" title="Notificaciones">
            <i class="bi bi-bell<?= $ntf['sin_leer'] ? '-fill' : '' ?>"></i>
            <?php if ($ntf['sin_leer']): ?><span class="position-absolute badge rounded-pill text-bg-danger atl-notif-n" style="top:2px;right:-2px;font-size:.6rem"><?= $ntf['sin_leer'] > 99 ? '99+' : $ntf['sin_leer'] ?></span><?php endif ?>
          </a>
          <div class="dropdown-menu dropdown-menu-end p-0 shadow" style="width:380px;max-width:92vw">
            <div class="d-flex align-items-center px-3 py-2 border-bottom"><b class="small">Notificaciones</b><span class="ms-2 small text-body-secondary">últimos 7 días</span>
              <?php if ($ntf['items']): ?><button type="button" class="btn btn-link btn-sm ms-auto p-0 text-decoration-none" id="atlNotifLimpiar" title="Solo para ti: a los demás usuarios les siguen saliendo"><i class="bi bi-check2-all me-1"></i>Limpiar</button><?php endif ?></div>
            <div style="max-height:420px;overflow-y:auto" id="atlNotifLista">
            <?php foreach ($ntf['items'] as $n): ?>
              <a class="dropdown-item d-flex gap-2 py-2 border-bottom text-wrap <?= $n['nueva'] ? 'bg-primary-subtle bg-opacity-25' : '' ?>" href="<?= e($n['url']) ?>">
                <i class="bi bi-<?= e($n['icono']) ?> text-<?= e($n['color']) ?> mt-1"></i>
                <span class="flex-grow-1" style="min-width:0"><span class="d-flex"><b class="small"><?= e($n['titulo']) ?></b><span class="ms-auto ps-2 text-body-secondary text-nowrap" style="font-size:.7rem"><?= fecha($n['fecha'], true) ?></span></span>
                  <span class="d-block small text-body-secondary text-truncate"><?= e($n['texto']) ?></span></span>
              </a>
            <?php endforeach ?>
            <?php if (!$ntf['items']): ?><div class="p-4 text-center small text-body-secondary"><i class="bi bi-bell-slash d-block fs-3 mb-1"></i>Nada nuevo en los últimos 7 días.</div><?php endif ?>
            </div>
            <div class="d-flex px-3 py-2 small"><a href="/cambios">Ver todos los cambios</a><?php if (puede('admin')): ?><a class="ms-auto" href="/admin/alertas"><i class="bi bi-gear me-1"></i>Alertas</a><?php endif ?></div>
          </div>
        </li>
        <?php endif ?>
        <li class="nav-item dropdown">
          <a class="nav-link" href="#" data-bs-toggle="dropdown" aria-label="Idioma" title="Idioma"><i class="bi bi-translate me-1"></i><span class="small fw-semibold"><?= strtoupper($lng) ?></span></a>
          <ul class="dropdown-menu dropdown-menu-end">
            <?php foreach (App\Core\I18n::IDIOMAS as $cl => $nom): ?>
              <li><a class="dropdown-item <?= $cl === $lng ? 'active' : '' ?>" href="/idioma?l=<?= $cl ?>&amp;volver=<?= e(urlencode($aqui)) ?>"><?= e($nom) ?></a></li>
            <?php endforeach ?>
          </ul>
        </li>
        <li class="nav-item"><a class="nav-link" href="#" id="atlTourBtn" title="Recorrido guiado de esta pantalla" aria-label="Recorrido guiado"><i class="bi bi-question-circle"></i></a></li>
        <li class="nav-item dropdown">
          <a class="nav-link" href="#" data-bs-toggle="dropdown" aria-label="Modo de color" title="Modo de color"><i class="bi bi-circle-half" id="atlModoIco"></i></a>
          <ul class="dropdown-menu dropdown-menu-end atl-modo">
            <li><button class="dropdown-item" data-modo="light"><i class="bi bi-sun me-2"></i>Claro</button></li>
            <li><button class="dropdown-item" data-modo="dark"><i class="bi bi-moon-stars me-2"></i>Oscuro</button></li>
            <li><button class="dropdown-item" data-modo="shikata"><i class="bi bi-fire me-2"></i>Shikata <small class="text-body-secondary">rojo</small></button></li>
            <li><button class="dropdown-item" data-modo="empresa"><i class="bi bi-briefcase me-2"></i>Empresarial <small class="text-body-secondary">ejecutivo</small></button></li>
            <li><hr class="dropdown-divider"></li>
            <li><button class="dropdown-item" data-modo="auto"><i class="bi bi-circle-half me-2"></i>Como el sistema</button></li>
          </ul>
        </li>
        <li class="nav-item dropdown user-menu">
          <a href="#" class="nav-link dropdown-toggle d-flex align-items-center gap-2" data-bs-toggle="dropdown">
            <?= avatar($yo) ?>
            <span class="d-none d-md-inline lh-sm text-start"><b class="d-block"><?= e($yo['nombre'] ?? '') ?></b><small class="text-body-secondary"><?= e($rolInfo[0]) ?></small></span>
          </a>
          <ul class="dropdown-menu dropdown-menu-lg dropdown-menu-end atl-user">
            <li class="atl-user-head">
              <?= avatar($yo, 'lg') ?>
              <b><?= e($yo['nombre'] ?? '') ?></b>
              <small><?= e($yo['usuario'] ?? '') ?> · <span class="badge text-bg-<?= $rolInfo[2] ?>"><?= e($rolInfo[0]) ?></span></small>
              <?php if (!empty($yo['ultimo_acceso'])): ?><small class="op">último acceso <?= fecha($yo['ultimo_acceso'], true) ?></small><?php endif ?>
            </li>
            <li><a class="dropdown-item" href="/perfil"><i class="bi bi-person-gear me-2"></i>Mi perfil y contraseña</a></li>
            <?php if (puede('admin')): ?><li><a class="dropdown-item" href="/admin/usuarios"><i class="bi bi-people me-2"></i>Usuarios y roles</a></li><?php endif ?>
            <li><hr class="dropdown-divider"></li>
            <li><form method="post" action="/logout" class="m-0"><?= csrf_field() ?><button class="dropdown-item text-danger"><i class="bi bi-box-arrow-right me-2"></i>Cerrar sesión</button></form></li>
          </ul>
        </li>
      </ul>
    </div>
  </nav>

  <aside class="app-sidebar shadow atl-sidebar" data-bs-theme="dark">
    <div class="sidebar-brand">
      <a href="/" class="brand-link atl-brand atl-brand-full" title="Shikata · Inicio">
        <img src="/assets/shikata-login-logo.png<?= $v('/assets/shikata-login-logo.png') ?>" alt="Shikata · Infrastructure · Security · Compliance" class="atl-logo-full">
      </a>
    </div>
    <div class="sidebar-wrapper">
      <div class="mn-buscar" role="search">
        <i class="bi bi-search"></i>
        <input type="search" id="mnBuscar" placeholder="Buscar en el menú" aria-label="Buscar en el menú" title="Alt + M" autocomplete="off">
      </div>
      <nav class="mt-1" aria-label="Menú principal">
        <ul class="nav sidebar-menu flex-column" data-lte-toggle="treeview" data-accordion="false" id="navigation">
          <?php foreach ($menu as $grupo => $items):
            $vis = array_filter($items, fn($i) => puede($i[3]));
            if (!$vis) continue;
            [$gIco, $gCol] = $grupoMeta[$grupo] ?? ['folder', '#94a3b8'];
            $gk = substr(md5($grupo), 0, 8); ?>
            <li class="nav-header mn-grp<?= $grupo === $grupoActivo ? ' mn-act' : '' ?>" data-g="<?= $gk ?>" style="--g:<?= $gCol ?>">
              <button type="button" class="mn-grp-b" aria-expanded="true"><i class="bi bi-<?= $gIco ?> mn-grp-i"></i><span><?= e($grupo) ?></span><b class="mn-grp-n"><?= count($vis) ?></b><i class="bi bi-chevron-down mn-grp-c"></i></button>
            </li>
            <?php foreach ($vis as [$r, $txt, $ico]): $cn = $menuCnt[$r] ?? null; ?>
              <li class="nav-item mn-it" data-g="<?= $gk ?>" style="--g:<?= $gCol ?>"><a href="<?= $r ?>" class="nav-link <?= $r === $mejor ? 'active' : '' ?>" title="<?= e($txt) ?>"<?= $r === $mejor ? ' aria-current="page"' : '' ?>><i class="nav-icon bi bi-<?= $ico ?>"></i><p><?= e($txt) ?></p><?php if ($cn): ?><span class="mn-cnt mn-<?= $cn[1] ?>"<?= isset($cn[2]) ? ' title="' . e($cn[2]) . '"' : '' ?>><?= $cn[1] === 'vivo' ? '<i></i>' : '' ?><?= number_format($cn[0]) ?></span><?php endif ?></a></li>
            <?php endforeach ?>
          <?php endforeach ?>
          <li class="mn-nada" hidden><i class="bi bi-emoji-neutral"></i> Nada coincide</li>
        </ul>
      </nav>
    </div>
    <?php if ($cta): ?>
    <div class="mn-pie">
      <span class="mn-pie-ico"><?php if (!empty($cta['logo'])): ?><img src="<?= e($cta['logo']) ?>" alt=""><?php else: ?><i class="bi bi-buildings"></i><?php endif ?></span>
      <span class="mn-pie-t"><b><?= e($cta['nombre']) ?></b><small><i class="atl-enlinea"></i> <?= number_format($tot) ?> <span>servidores activos</span></small></span>
      <button type="button" class="mn-pie-b" id="mnPlegar" title="Plegar o desplegar todas las secciones" aria-label="Plegar o desplegar todas las secciones"><i class="bi bi-arrows-collapse"></i></button>
    </div>
    <?php endif ?>
  </aside>

  <main class="app-main">
    <div class="app-content-header">
      <div class="container-fluid">
        <div class="atl-ph" style="--g:<?= e(($grupoMeta[$grupoActivo] ?? [null, '#64748b'])[1]) ?>">
          <span class="atl-ph-i" aria-hidden="true"><i class="bi bi-<?= e($ruta === '/' ? 'speedometer2' : $icoActivo) ?>"></i></span>
          <div class="atl-ph-t">
            <ol class="breadcrumb mb-0">
              <li class="breadcrumb-item"><a href="/"><i class="bi bi-house-door"></i> Shikata</a></li>
              <?php if ($grupoActivo && $ruta !== '/'): ?><li class="breadcrumb-item"><?= e($grupoActivo) ?></li><?php endif ?>
              <?php if ($ruta !== '/'): ?><li class="breadcrumb-item active" aria-current="page"><?= e($titulo ?? '') ?></li><?php endif ?>
            </ol>
            <h1 class="mb-0 atl-titulo"><?= e($titulo ?? '') ?></h1>
          </div>
          <span class="atl-ph-f d-none d-xl-inline"><i class="bi bi-calendar3 me-1"></i><?= date('d/m/Y') ?></span>
        </div>
      </div>
    </div>
    <div class="app-content">
      <div class="container-fluid">
        <?php if ($asis && $ruta !== '/ayuda'): ?>
          <div class="atl-asis atl-asis-<?= $asis['tipo'] ?>" data-tour="asistente">
            <div class="atl-asis-num"><small>Paso</small><b><?= $asis['paso'] ?></b><small>de <?= $asis['total'] ?></small></div>
            <div class="atl-asis-barra"><span style="width:<?= round(($asis['paso'] - 1) / $asis['total'] * 100) ?>%"></span></div>
            <div class="flex-grow-1"><div class="atl-asis-t"><i class="bi bi-<?= $asis['tipo'] === 'warning' ? 'exclamation-triangle-fill' : 'magic' ?> me-1"></i><?= e($asis['titulo']) ?></div><div class="atl-asis-x"><?= e($asis['texto']) ?></div></div>
            <?php if ($asis['url'] && parse_url($asis['url'], PHP_URL_PATH) !== $ruta): ?><a class="btn btn-<?= $asis['tipo'] === 'warning' ? 'warning' : 'primary' ?> btn-sm text-nowrap" href="<?= e($asis['url']) ?>"><?= e($asis['boton']) ?> <i class="bi bi-arrow-right"></i></a><?php endif ?>
          </div>
        <?php endif ?>
        <?php foreach (flash() as [$tipo, $msg]): ?>
          <div class="alert alert-<?= ['ok' => 'success', 'error' => 'danger', 'info' => 'info'][$tipo] ?? 'secondary' ?> alert-dismissible fade show atl-alerta" role="alert">
            <i class="bi bi-<?= ['ok' => 'check-circle', 'error' => 'exclamation-octagon', 'info' => 'info-circle'][$tipo] ?? 'bell' ?> me-2"></i><?= e($msg) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Cerrar"></button>
          </div>
        <?php endforeach ?>
        <?= $contenido ?>
      </div>
    </div>
  </main>

  <template id="cmdTxt">
    <span data-k="ph">Busca un servidor, una IP, un aplicativo o una pantalla…</span>
    <span data-k="srv">Servidores</span><span data-k="ir">Ir a</span><span data-k="acc">Acciones</span><span data-k="rec">Visitados hace poco</span>
    <span data-k="todos">Ver todos los resultados en Servidores</span><span data-k="nada">Nada coincide. Prueba con parte del nombre o de la IP.</span>
    <span data-k="buscando">Buscando…</span><span data-k="inactivo">inactivo</span>
    <span data-k="tema">Tema</span><span data-k="cuenta">Cambiar a la cuenta</span><span data-k="idioma">Idioma</span><span data-k="tour">Recorrido guiado de esta pantalla</span><span data-k="perfil">Mi perfil y contraseña</span>
    <span data-k="nav">navegar</span><span data-k="abrir">abrir</span><span data-k="cerrar">cerrar</span><span data-k="titulo">Centro de comando</span>
  </template>
  <footer class="app-footer atl-footer">
    <div class="float-end d-none d-sm-inline"><?= e($cta['nombre'] ?? '') ?></div>
    <strong>Shikata</strong> · inventario descubierto desde VMware y el sistema operativo <span class="atl-pie-k d-none d-lg-inline">· <kbd>Ctrl</kbd> <kbd>K</kbd> centro de comando</span>
    <span class="atl-autor">· by <?= autor_html() ?></span>
  </footer>
</div>
<script src="/vendor/jquery/jquery.min.js<?= $v('/vendor/jquery/jquery.min.js') ?>"></script>
<script src="/vendor/bootstrap/bootstrap.bundle.min.js<?= $v('/vendor/bootstrap/bootstrap.bundle.min.js') ?>"></script>
<script src="/vendor/overlayscrollbars/overlayscrollbars.browser.es6.min.js<?= $v('/vendor/overlayscrollbars/overlayscrollbars.browser.es6.min.js') ?>"></script>
<script src="/vendor/adminlte/js/adminlte.min.js<?= $v('/vendor/adminlte/js/adminlte.min.js') ?>"></script>
<script src="/vendor/datatables/dataTables.min.js<?= $v('/vendor/datatables/dataTables.min.js') ?>"></script>
<script src="/vendor/datatables/dataTables.bootstrap5.min.js<?= $v('/vendor/datatables/dataTables.bootstrap5.min.js') ?>"></script>
<script src="/assets/atalaya-dt.js<?= $v('/assets/atalaya-dt.js') ?>"></script>
<div id="shkAlcTxt" hidden><span data-k="donde">Dónde corre</span><span data-k="todos">Todos</span><span data-k="VMware">VMware</span><span data-k="fisicos">Físicos</span><span data-k="GCP">GCP</span><span data-k="otra">Otra virtual</span><span data-k="sindato">Sin dato</span><span data-k="datacenter">Datacenter</span><span data-k="sitio">Sitio</span><span data-k="ambgcp">Ambiente GCP</span><span data-k="proyecto">Proyecto de GCP</span><span data-k="proyectos">Todos los proyectos</span><span data-k="ambiente">Ambiente</span><span data-k="enalcance">servidor(es) en el alcance</span><span data-k="marcar">Marcar los del alcance</span><span data-k="limpiar">Quitar filtro</span><span data-k="ayuda">Elige dónde correr: VMware por datacenter, físicos o GCP</span><span data-k="cargando">Cargando alcance…</span><span data-k="desmarcados">marcas quitadas al cambiar el alcance</span></div>
<script src="/assets/shikata-alcance.js<?= $v('/assets/shikata-alcance.js') ?>"></script>
<script src="/assets/atalaya.js<?= $v('/assets/atalaya.js') ?>"></script>
<script src="/assets/shikata-menu.js<?= $v('/assets/shikata-menu.js') ?>"></script>
<script src="/assets/shikata-comando.js<?= $v('/assets/shikata-comando.js') ?>"></script>
<script>window.ATL_TOUR_USUARIO = <?= json_encode((string) ($yo['id'] ?? '0')) ?>;</script>
<script src="/assets/shikata-graficas.js<?= $v('/assets/shikata-graficas.js') ?>"></script>
<script src="/assets/atalaya-progreso.js<?= $v('/assets/atalaya-progreso.js') ?>"></script>
<script src="/assets/atalaya-tour.js<?= $v('/assets/atalaya-tour.js') ?>"></script>
<script>
// Campanita: al abrirla, lo que había queda como leído (el resaltado se conserva hasta la siguiente página)
document.getElementById('atlNotif')?.addEventListener('shown.bs.dropdown', () => {
  const n = document.querySelector('#atlNotif .atl-notif-n'); if (!n) return;
  fetch('/notificaciones/vistas', {method: 'POST', headers: {'Content-Type': 'application/x-www-form-urlencoded'}, body: '_csrf=' + encodeURIComponent(<?= json_encode(csrf_token()) ?>)})
    .then(r => { if (r.ok) { n.remove(); document.querySelector('#atlNotif .bi-bell-fill')?.classList.replace('bi-bell-fill', 'bi-bell'); } });
}, {once: true});
document.getElementById('atlNotifLimpiar')?.addEventListener('click', (ev) => {
  fetch('/notificaciones/limpiar', {method: 'POST', headers: {'Content-Type': 'application/x-www-form-urlencoded'}, body: '_csrf=' + encodeURIComponent(<?= json_encode(csrf_token()) ?>)})
    .then(r => { if (!r.ok) return;
      document.getElementById('atlNotifLista').innerHTML = '<div class="p-4 text-center small text-body-secondary"><i class="bi bi-bell-slash d-block fs-3 mb-1"></i>Sin notificaciones. Aquí saldrá lo que pase de ahora en adelante.</div>';
      document.querySelector('#atlNotif .atl-notif-n')?.remove(); document.querySelector('#atlNotif .bi-bell-fill')?.classList.replace('bi-bell-fill', 'bi-bell'); ev.target.closest('button')?.remove(); });
});
</script>
<?= $scripts ?? '' ?>
</body>
</html>
