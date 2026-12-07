<?php
use App\Services\Accesos;
$tab = 'vigencias'; $repTipo = 'vigencias'; $repQs = '&dias=' . (int) $dias; require __DIR__ . '/_tabs.php';
$cnt = array_count_values(array_column($rows, 'vig'));
$dd = fn($d) => $d === null ? '' : ($d < 0 ? 'hace ' . -$d . ' d' : ($d === 0 ? 'hoy' : "en $d d"));
?>
<div class="row g-3 mb-3">
  <?php foreach ([['cuenta_vencida', 'person-x'], ['pass_vencida', 'key'], ['por_vencer', 'hourglass-split'], ['debe_cambiar', 'arrow-repeat']] as [$k, $ic]): [$t, $c] = Accesos::VIGENCIAS[$k]; ?>
    <div class="col-6 col-md-3"><div class="sg-kpi"><i class="bi bi-<?= $ic ?> ico" style="background:var(--bs-<?= $c ?>-bg-subtle);color:var(--bs-<?= $c ?>)"></i><div><div class="v"><?= (int) ($cnt[$k] ?? 0) ?></div><div class="t"><?= e($t) ?></div></div></div></div>
  <?php endforeach ?>
</div>
<div class="atl-card">
  <div class="card-header d-flex flex-wrap align-items-center gap-2">
    <span><i class="bi bi-calendar-x me-2"></i>Vencidas y por vencer</span>
    <form class="d-flex align-items-center gap-1 small ms-auto" method="get"><label for="dias" class="text-body-secondary">Próximos</label>
      <input type="number" id="dias" name="dias" value="<?= (int) $dias ?>" min="1" max="3650" class="form-control form-control-sm" style="width:80px"><span class="text-body-secondary">días</span>
      <button class="btn btn-sm btn-outline-secondary">Aplicar</button></form>
  </div>
  <div class="px-3 py-2 small text-body-secondary border-bottom">Cuentas con shell válida, UID 0 o nombradas en sudo. Fechas de <code>/etc/shadow</code>: contraseña = último cambio + días máximos; cuenta = fecha de caducidad. Una contraseña bloqueada que vence no impide entrar con llave SSH.</div>
  <table class="table table-sm table-hover mb-0 small align-middle atl-dt atl-izq" data-pagina="50">
    <thead class="table-light"><tr><th>Servidor</th><th>Cuenta</th><th>Estado</th><th>Contraseña vence</th><th>Cuenta vence</th><th>Contraseña</th><th>Privilegio</th><th>Último acceso</th></tr></thead>
    <tbody><?php foreach ($rows as $u): [$vn, $vc] = Accesos::VIGENCIAS[$u['vig']]; $m = $map[$u['servidor_id']] ?? []; ?>
      <tr>
        <td><a class="fw-semibold text-decoration-none" href="/accesos/servidor?id=<?= (int) $u['servidor_id'] ?>&dias=<?= (int) $dias ?>"><?= e($u['host']) ?></a><?= !empty($m['prod']) ? ' <span class="badge text-bg-danger">PROD</span>' : '' ?><div class="text-body-secondary"><?= e($m['sitio'] ?? '') ?></div></td>
        <td><b><?= e($u['usuario']) ?></b><?= $u['gecos'] ? '<div class="text-body-secondary text-truncate" style="max-width:220px">' . e($u['gecos']) . '</div>' : '' ?></td>
        <td data-order="<?= min($u['dias_pass'] ?? 99999, $u['dias_cuenta'] ?? 99999) ?>"><span class="badge text-bg-<?= $vc ?>"><?= e($vn) ?></span><?= !empty($u['vig_nota']) ? '<div class="text-body-secondary">' . e($u['vig_nota']) . '</div>' : '' ?></td>
        <td data-order="<?= e((string) $u['pass_vence']) ?>"><?= e((string) $u['pass_vence']) ?> <span class="text-body-secondary"><?= $dd($u['dias_pass']) ?></span></td>
        <td data-order="<?= e((string) $u['cuenta_vence']) ?>"><?= e((string) $u['cuenta_vence']) ?> <span class="text-body-secondary"><?= $dd($u['dias_cuenta']) ?></span></td>
        <td><?= e(strtolower((string) $u['contrasena'])) ?></td>
        <td><?php [$nn, $nc] = Accesos::NIVELES[$u['nivel']] ?? [$u['nivel'], 'secondary']; ?><span class="badge text-bg-<?= $nc ?><?= $nc === 'light' ? ' border' : '' ?>"><?= e($nn) ?></span></td>
        <td class="text-body-secondary" style="max-width:200px;white-space:normal"><?= e(str_contains((string) $u['ultimo_login'], 'Never') ? 'nunca' : (string) $u['ultimo_login']) ?></td>
      </tr>
    <?php endforeach ?></tbody>
  </table>
</div>
