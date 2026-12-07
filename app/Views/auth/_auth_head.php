<!doctype html>
<html lang="<?= App\Core\I18n::idioma() ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($tituloPagina) ?> · Shikata</title>
<link rel="icon" href="/assets/shikata-icon.png" type="image/png">
<script>(function(){try{var m=localStorage.getItem('atalaya-modo')||'empresa';var T={shikata:'dark',empresa:'light'};var d=T[m]?T[m]:m==='auto'?(matchMedia('(prefers-color-scheme: dark)').matches?'dark':'light'):m;document.documentElement.setAttribute('data-bs-theme',d);}catch(e){}})();</script>
<link rel="preload" href="/vendor/fuentes/inter-latin-400-normal.woff2" as="font" type="font/woff2" crossorigin>
<link rel="preload" href="/vendor/fuentes/inter-latin-600-normal.woff2" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="/vendor/fuentes/fuentes.css?v=<?= @filemtime(BASE_PATH . '/public/vendor/fuentes/fuentes.css') ?>">
<link rel="stylesheet" href="/vendor/bootstrap-icons/bootstrap-icons.min.css?v=<?= @filemtime(BASE_PATH . '/public/vendor/bootstrap-icons/bootstrap-icons.min.css') ?>">
<link rel="stylesheet" href="/vendor/adminlte/css/adminlte.min.css?v=<?= @filemtime(BASE_PATH . '/public/vendor/adminlte/css/adminlte.min.css') ?>">
<link rel="stylesheet" href="/assets/atalaya.css?v=<?= @filemtime(BASE_PATH . '/public/assets/atalaya.css') ?>">
<link rel="stylesheet" href="/assets/atalaya-login.css?v=<?= @filemtime(BASE_PATH . '/public/assets/atalaya-login.css') ?>">
</head>
<body class="atl-login">
<div class="atl-login-wrap">
  <section class="atl-hero" aria-hidden="true">
    <canvas id="atlRadar"></canvas>
    <div class="atl-hero-top">
      <?php require BASE_PATH . '/app/Views/layout/_logo.php' ?>
      <div><b>Shikata</b><small class="atl-lema-shikata">Inventario multicuenta</small><small class="atl-lema-empresa">Infrastructure · Security · Compliance</small></div>
    </div>
    <div class="atl-hero-main">
      <h1>Toda tu flota Linux,<br><span>a la vista.</span></h1>
      <p>Centraliza tu infraestructura Linux. Descubre activos en VMware y GCP, consolida el inventario con Ansible y supervisa el cumplimiento desde una sola plataforma.</p>
      <ul class="atl-feats">
        <li><i class="bi bi-hdd-stack"></i><span><b>Inventario vivo</b>VMware, GCP y Ansible en una sola vista</span></li>
        <li><i class="bi bi-shield-check"></i><span><b>Cumplimiento</b>CIS Benchmark por servidor, sitio y flota</span></li>
        <li><i class="bi bi-heart-pulse"></i><span><b>Healthcheck</b>Estado operativo de servidores y clusters</span></li>
      </ul>
    </div>
    <div class="atl-hero-term"><span class="p">shikata@infra:~$</span> <span id="atlTyping"></span><i class="c"></i></div>
  </section>
  <section class="atl-panel">
