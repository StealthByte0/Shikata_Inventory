<?php /* Pestañas de Vulnerabilidades. Antes del require: $tab = 'servidores' | 'avisos' | 'fuentes' */ ?>
<ul class="nav nav-pills gap-1 mb-3">
  <li class="nav-item"><a class="nav-link py-1 <?= $tab === 'servidores' ? 'active' : '' ?>" href="/cve"><i class="bi bi-hdd-stack me-1"></i>Servidores</a></li>
  <li class="nav-item"><a class="nav-link py-1 <?= $tab === 'avisos' ? 'active' : '' ?>" href="/cve/avisos"><i class="bi bi-bug me-1"></i>Avisos y CVE en la flota</a></li>
  <li class="nav-item"><a class="nav-link py-1 <?= $tab === 'fuentes' ? 'active' : '' ?>" href="/cve/fuentes"><i class="bi bi-cloud-download me-1"></i>Fuentes</a></li>
</ul>
