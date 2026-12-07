<?php /* Pestañas de Aplicar CIS. Antes del require: $tab = 'servidores' | 'perfiles' */ ?>
<ul class="nav nav-pills gap-1 mb-3">
  <li class="nav-item"><a class="nav-link py-1 <?= $tab === 'servidores' ? 'active' : '' ?>" href="/cis"><i class="bi bi-hdd-stack me-1"></i>Servidores</a></li>
  <li class="nav-item"><a class="nav-link py-1 <?= $tab === 'perfiles' ? 'active' : '' ?>" href="/cis/perfiles"><i class="bi bi-ui-checks me-1"></i>Perfiles (qué reglas se aplican)</a></li>
  <li class="nav-item ms-auto"><a class="nav-link py-1" href="/csd"><i class="bi bi-shield-check me-1"></i>Medir en Cumplimiento</a></li>
</ul>
