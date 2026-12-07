<?php /* Pestañas de Cuentas y sudo. Antes del require: $tab = servidores | cuentas | vigencias | sfit | roles */ ?>
<div class="d-flex flex-wrap align-items-center gap-2 mb-3">
<ul class="nav nav-pills gap-1 mb-0">
  <li class="nav-item"><a class="nav-link py-1 <?= $tab === 'servidores' ? 'active' : '' ?>" href="/accesos"><i class="bi bi-hdd-stack me-1"></i>Servidores</a></li>
  <li class="nav-item"><a class="nav-link py-1 <?= $tab === 'cuentas' ? 'active' : '' ?>" href="/accesos/cuentas"><i class="bi bi-person-exclamation me-1"></i>Cuentas privilegiadas</a></li>
  <li class="nav-item"><a class="nav-link py-1 <?= $tab === 'vigencias' ? 'active' : '' ?>" href="/accesos/vigencias"><i class="bi bi-calendar-x me-1"></i>Por vencer</a></li>
  <li class="nav-item"><a class="nav-link py-1 <?= $tab === 'sfit' ? 'active' : '' ?>" href="/accesos/sfit"><i class="bi bi-clipboard-check me-1"></i>Lineamientos de sudo (SFIT)</a></li>
  <li class="nav-item"><a class="nav-link py-1 <?= $tab === 'roles' ? 'active' : '' ?>" href="/accesos/roles"><i class="bi bi-person-gear me-1"></i>Roles esperados</a></li>
</ul>
<?php $repTipo = $repTipo ?? 'completo'; $repQs = $repQs ?? ''; require __DIR__ . '/_reportes.php'; ?>
</div>
