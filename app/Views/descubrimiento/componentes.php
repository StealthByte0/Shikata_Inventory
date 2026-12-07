<?php
use App\Services\Descubrimiento;
$tab = 'componentes'; $repTipo = $cat === 'Sin clasificar' ? 'completo' : 'inventario'; require __DIR__ . '/_tabs.php'; require __DIR__ . '/_comp.php';
$ordenCat = array_keys(Descubrimiento::CATEGORIAS);
?>
<div class="d-flex flex-wrap gap-1 mb-3">
  <a class="btn btn-sm <?= !$cat && !$prod ? 'btn-primary' : 'btn-outline-secondary' ?>" href="/descubrimiento/componentes">Todo (<?= array_sum($cats) ?>)</a>
  <?php foreach ($ordenCat as $k): if (empty($cats[$k])) continue; ?>
    <a class="btn btn-sm <?= $cat === $k ? 'btn-primary' : 'btn-outline-secondary' ?>" href="/descubrimiento/componentes?categoria=<?= rawurlencode($k) ?>"><?= e($k) ?> (<?= (int) $cats[$k] ?>)</a>
  <?php endforeach ?>
</div>

<?php if ($prod || $cat): ?>
<div class="atl-card mb-3"><div class="card-header"><i class="bi bi-collection me-2"></i>Resumen <?= $prod ? '· ' . e($prod) : '· ' . e($cat) ?>
  <?php if ($prod): ?><a class="small ms-2" href="/descubrimiento/componentes">quitar filtro</a><?php endif ?></div>
  <table class="table table-sm mb-0 small align-middle atl-izq"><thead class="table-light"><tr><th>Producto</th><th>Servidores</th><th>Instancias</th><th>Corriendo</th><th>Detenido / instalado</th><th>Versiones</th></tr></thead><tbody>
  <?php foreach (array_slice($prods, 0, 60) as $p): ?>
    <tr><td><a href="/descubrimiento/componentes?producto=<?= rawurlencode($p['producto']) ?>" class="fw-semibold text-decoration-none"><?= e($p['producto']) ?></a></td><td><?= count($p['srv']) ?></td><td><?= $p['instancias'] ?></td>
      <td><?= $p['corriendo'] ?></td><td><?= $p['detenido'] + $p['instalado'] ?></td>
      <td style="white-space:normal"><?php foreach (array_slice($p['versiones'], 0, 10, true) as $v => $n): ?><span class="badge text-bg-light border fw-normal me-1"><?= e($v) ?> <span class="text-body-secondary"><?= $n ?></span></span><?php endforeach ?></td></tr>
  <?php endforeach ?>
  </tbody></table></div>
<?php endif ?>

<div class="atl-card">
  <div class="card-header d-flex"><span><i class="bi bi-list-ul me-2"></i><?= count($rows) ?> instancia(s)</span>
    <small class="ms-auto text-body-secondary">Del último descubrimiento de cada servidor · busca por servidor, versión, usuario, ruta o puerto</small></div>
  <table class="table table-sm table-hover align-middle mb-0 small atl-dt atl-izq" data-pagina="50">
    <thead class="table-light"><tr><th>Servidor</th><th>Sitio</th><th>Categoría</th><th>Producto</th><th>Versión</th><th>Instancia</th><th>Usuario</th><th>Ruta</th><th>Puertos</th><th>Estado</th><th>Detalle</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): ?>
      <tr>
        <td><a class="fw-semibold text-decoration-none text-nowrap" href="/descubrimiento/servidor?id=<?= (int) $r['servidor_id'] ?>"><?= e($r['host']) ?></a><?= $r['prod'] ? ' <span class="badge text-bg-danger">PROD</span>' : '' ?></td>
        <td><?= e($r['sitio']) ?></td>
        <td data-order="<?= array_search($r['categoria'], $ordenCat) ?>"><?= $badgeCat($r['categoria']) ?></td>
        <td class="fw-semibold"><?= e($r['producto']) ?><?= $r['procesos'] > 1 ? ' <span class="text-body-secondary fw-normal" title="procesos">×' . (int) $r['procesos'] . '</span>' : '' ?></td>
        <td><?= e((string) $r['version']) ?></td>
        <td><?= e((string) $r['instancia']) ?></td>
        <td><?= e((string) $r['usuario']) ?></td>
        <td><?= $r['ruta'] ? '<code class="small" style="word-break:break-all">' . e($r['ruta']) . '</code>' : '' ?></td>
        <td><?= e((string) $r['puertos']) ?></td>
        <td><?= $badgeEst($r['estado']) ?></td>
        <td class="text-body-secondary" style="max-width:340px;white-space:normal;word-break:break-word"><?= e(mb_strimwidth((string) $r['detalle'], 0, 220, '…')) ?></td>
      </tr>
    <?php endforeach ?>
    </tbody>
  </table>
</div>
