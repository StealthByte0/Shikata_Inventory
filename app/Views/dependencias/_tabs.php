<?php /* Pestañas de Dependencias. Antes del require: $tab = mapa | flujos | hallazgos | servidores */ ?>
<div class="d-flex flex-wrap align-items-center gap-2 mb-3">
<ul class="nav nav-pills small gap-1 mb-0">
  <li class="nav-item"><a class="nav-link py-1 <?= $tab === 'mapa' ? 'active' : '' ?>" href="/dependencias"><i class="bi bi-diagram-2 me-1"></i>Mapa de comunicación</a></li>
  <li class="nav-item"><a class="nav-link py-1 <?= $tab === 'flujos' ? 'active' : '' ?>" href="/dependencias/flujos"><i class="bi bi-arrow-left-right me-1"></i>Flujos</a></li>
  <li class="nav-item"><a class="nav-link py-1 <?= $tab === 'hallazgos' ? 'active' : '' ?>" href="/dependencias/hallazgos"><i class="bi bi-shield-exclamation me-1"></i>Hallazgos</a></li>
  <li class="nav-item"><a class="nav-link py-1 <?= $tab === 'servidores' ? 'active' : '' ?>" href="/dependencias/servidores"><i class="bi bi-hdd-stack me-1"></i>Servidores y corridas</a></li>
</ul>
<?php if (!empty($extraTabs)) echo $extraTabs ?>
</div>
