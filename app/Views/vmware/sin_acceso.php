<?php use App\Services\Marcas; $tip = ['red' => ['No responde por SSH en esa IP (firewall, ruta o puerto 22)', 'secondary'], 'auth' => ['La credencial fue rechazada', 'danger'], 'error' => ['Entró pero falló la recolección', 'warning'], 'fallo' => ['Sin respuesta de Ansible', 'secondary']];
// Resultado que resume cada VM (para filtrar): rechazada > falló la lectura > sin red > nunca intentada
$CAT = ['auth' => ['Credencial rechazada', 'danger', 'key'], 'error' => ['Falló la lectura', 'warning', 'exclamation-triangle'], 'red' => ['Sin red / sin respuesta', 'secondary', 'wifi-off'], 'nuevo' => ['Sin intentar', 'info', 'hourglass']];
$cat = function (array $v) { $r = array_column($v['intentos'], 'resultado'); return !$r ? 'nuevo' : (in_array('auth', $r, true) ? 'auth' : (in_array('error', $r, true) ? 'error' : 'red')); };
$porCat = array_count_values(array_map($cat, $filas)); ?>
<form method="post" action="/corridas/lanzar">
<?= csrf_field() ?><input type="hidden" name="tipo" value="recoleccion">
<div class="atl-card">
  <div class="card-header d-flex align-items-center"><span><i class="bi bi-shield-lock me-2"></i>VMs Linux encendidas que aún no están en el inventario (<?= count($filas) ?>)</span>
    <?php if (puede('operador') && $filas): ?><span class="ms-auto small text-body-secondary me-2" id="selCuenta"></span>
      <button type="button" data-tour="reintentar" class="btn btn-sm btn-primary me-2" data-bs-toggle="modal" data-bs-target="#mReint"><i class="bi bi-arrow-repeat me-1"></i>Reintentar las marcadas</button>
      <?php foreach (Marcas::CLASES as $clase => [$sing, $plur, $ico, $color]): ?>
      <button type="button" class="btn btn-sm btn-outline-<?= $color ?> ms-1 btnMarca" data-clase="<?= $clase ?>" data-tour="<?= $clase ?>" data-bs-toggle="modal" data-bs-target="#mMarca" disabled title="Las marcadas pasan a Servidores › <?= e($plur) ?> y ya no se intentan en ninguna recolección"><i class="bi bi-<?= $ico ?> me-1"></i>Enviar a <?= e($plur) ?></button>
      <?php endforeach ?>
    <?php endif ?></div>
  <?php if ($filas): ?>
  <div class="px-3 pt-3 d-flex flex-wrap gap-2 align-items-center small" id="chipsSin">
    <span class="text-body-secondary"><i class="bi bi-funnel me-1"></i>Resultado</span>
    <button type="button" class="btn btn-sm py-0 btn-primary" data-cat="">Todas <span class="badge rounded-pill text-bg-light"><?= count($filas) ?></span></button>
    <?php foreach ($CAT as $k => [$txt, $col, $ico]): if (empty($porCat[$k])) continue; ?>
      <button type="button" class="btn btn-sm py-0 btn-outline-<?= $col ?>" data-cat="<?= $k ?>"><i class="bi bi-<?= $ico ?> me-1"></i><?= e($txt) ?> <span class="badge rounded-pill text-bg-<?= $col ?>"><?= $porCat[$k] ?></span></button>
    <?php endforeach ?>
  </div>
  <?php endif ?>
  <div id="selInputs"></div>
  <div class="table-responsive"><table class="table table-sm align-middle mb-0 small atl-dt" id="tSin" data-pagina="50">
    <thead class="table-light"><tr><th data-tour="sel" class="no-orden"><input type="checkbox" class="form-check-input" id="selTodas" title="Marcar todas las que coinciden con el filtro (todas las páginas)"></th><th>VM</th><th>Resultado</th><th>DNS Name</th><th>IPs (VMware)</th><th>OS según VMware</th><th>Último intento (cada IP × cada credencial)</th></tr></thead><tbody>
    <?php foreach ($filas as $v): $k = $cat($v); ?>
      <tr data-cat="<?= $k ?>"><td><input type="checkbox" class="form-check-input selvm" value="<?= $v['id'] ?>" data-nombre="<?= e($v['nombre']) ?>" data-ip="<?= e($v['ip_primaria'] ?? '') ?>"></td><td><b><?= e($v['nombre']) ?></b></td>
        <td data-order="<?= array_search($k, array_keys($CAT)) ?>"><span class="badge text-bg-<?= $CAT[$k][1] ?>"><?= e($CAT[$k][0]) ?></span></td><td><?= e($v['dns_name']) ?></td>
        <td><?= implode(' ', array_map(fn($i) => '<code>' . e($i) . '</code>', json_decode((string) $v['ips'], true) ?: [])) ?></td><td><?= e($v['os_vmware']) ?></td>
        <td><?php if (!$v['intentos']): ?><span class="text-body-secondary">Todavía no se intenta</span><?php endif ?>
          <?php foreach ($v['intentos'] as $i): [$d, $c] = $tip[$i['resultado']] ?? [$i['resultado'], 'secondary']; ?>
            <div><code><?= e($i['ip']) ?></code> · <?= e($i['cred']) ?> · <span class="badge text-bg-<?= $c ?>" title="<?= e($i['detalle']) ?>"><?= e($d) ?></span></div>
          <?php endforeach ?></td></tr>
    <?php endforeach ?>
    <?php if (!$filas): ?><tr><td colspan="7" class="p-4 text-body-secondary">Nada pendiente: todas las VMs Linux encendidas con IP están en el inventario.</td></tr><?php endif ?>
  </tbody></table></div>
  <?php $hayMarcas = array_filter($marcadas); if ($hayMarcas): ?><p class="small text-body-secondary px-3 py-2 mb-0 border-top"><i class="bi bi-funnel me-1"></i>No se muestran aquí ni se intentan al recolectar:
    <?= implode(' · ', array_map(fn($c, $n) => '<a href="/servidores?vista=' . $c . 's"><b>' . $n . '</b> ' . e(Marcas::CLASES[$c][1]) . '</a>', array_keys($hayMarcas), $hayMarcas)) ?>. Desde esas pestañas de Servidores se pueden regresar.</p><?php endif ?>
</div>

<?php if (puede('operador') && $filas): ?>
<div class="modal fade" id="mReint" tabindex="-1" aria-labelledby="mReintT" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content">
  <div class="modal-header"><h5 class="modal-title" id="mReintT"><i class="bi bi-arrow-repeat text-primary me-2"></i>Reintentar <span class="mReN">0</span> VM(s)</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button></div>
  <div class="modal-body">
    <label class="form-label fw-semibold" for="mReCred"><i class="bi bi-person-badge me-1"></i>¿Con qué usuario intentar?</label>
    <select class="form-select" name="credencial_id" id="mReCred" disabled>
      <option value="">Automático: todas las credenciales en orden de prioridad</option>
      <?php foreach ($creds ?? [] as $c): ?><option value="<?= (int) $c['id'] ?>"><?= e($c['nombre']) ?> — <?= e($c['usuario']) ?> · <?= $c['auth'] === 'llave' ? 'llave' : 'contraseña' ?></option><?php endforeach ?>
    </select>
    <div class="form-text" id="mReTxt">Prueba cada credencial activa, de menor a mayor prioridad, contra cada IP de la VM.</div>
    <div class="alert alert-info small py-2 mt-3 mb-0"><i class="bi bi-info-circle me-1"></i>Solo lectura: entra, lee los datos del sistema operativo y sale. Para cuidar el bloqueo por intentos fallidos (faillock), cada credencial se prueba primero en pocas VMs.</div>
  </div>
  <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button>
    <button class="btn btn-primary" id="mReGo"><i class="bi bi-arrow-repeat me-1"></i>Reintentar</button></div>
</div></div></div>
<div class="modal fade" id="mMarca" tabindex="-1" aria-labelledby="mMarcaT" aria-hidden="true"><div class="modal-dialog modal-dialog-centered modal-lg"><div class="modal-content">
  <input type="hidden" name="clase" id="mMaClase" disabled>
  <div class="modal-header"><h5 class="modal-title" id="mMarcaT"><i class="bi me-2" id="mMaIco"></i>Enviar <span class="mMaN">0</span> VM(s) a <span class="mMaPlur"></span></h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button></div>
  <div class="modal-body">
    <div class="alert d-flex small py-2 mb-3" id="mMaAviso"><i class="bi bi-info-circle-fill me-2 mt-1"></i><div>
      Estas VMs <b>dejarán de aparecer en «Sin acceso»</b> y <b>ninguna recolección las volverá a intentar</b> (tampoco consumen intentos de faillock).
      La marca se respeta en todos los barridos. Si te equivocas, se regresan desde <b>Servidores › <span class="mMaPlur"></span></b>.</div></div>
    <label class="form-label small fw-semibold">VMs seleccionadas</label>
    <div id="mMaLista" class="border rounded p-2 mb-3 d-flex flex-wrap gap-1" style="max-height:9.5rem;overflow:auto"></div>
    <div class="row g-3">
      <div class="col-md-5"><label class="form-label small fw-semibold" for="mMaTipo">Tipo de <span class="mMaSing"></span> <span class="text-body-secondary fw-normal">(opcional)</span></label>
        <input name="marca_tipo" id="mMaTipo" class="form-control form-control-sm" maxlength="60" disabled>
        <?php foreach (Marcas::CLASES as $clase => $c): ?><datalist id="tipos-<?= $clase ?>"><?php foreach ($c[4] as $t): ?><option value="<?= e($t) ?>"><?php endforeach ?></datalist><?php endforeach ?>
        <div class="form-text">Se aplica a todas las seleccionadas; sirve para agruparlas en la pestaña.</div></div>
      <div class="col-md-7"><label class="form-label small fw-semibold" for="mMaNota">Nota <span class="text-body-secondary fw-normal">(opcional)</span></label>
        <textarea name="marca_nota" id="mMaNota" rows="2" class="form-control form-control-sm" maxlength="300" placeholder="Por qué no se recolecta, quién la administra, ticket…" disabled></textarea></div>
    </div>
  </div>
  <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button>
    <button class="btn" formaction="/marcas/marcar" id="mMaGo"><i class="bi me-1" id="mMaIco2"></i>Enviar <span class="mMaN">0</span> a <span class="mMaPlur"></span></button></div>
</div></div></div>
<?php endif ?>
</form>
<?php ob_start() ?>
<script>
const CLASES = <?= json_encode(array_map(fn($c) => ['sing' => $c[0], 'plur' => $c[1], 'ico' => $c[2], 'color' => $c[3]], Marcas::CLASES), JSON_UNESCAPED_UNICODE) ?>;
const PH = { appliance: 'F5 BIG-IP, Veeam, VCSA…', template: 'Golden image RHEL 9, clon base…' };
// La selección vive aquí (no en el DOM): con paginación, las filas de otras páginas no están en la página
const SEL = new Map();   // id → {nombre, ip}
const dt = window.jQuery && jQuery.fn.dataTable && jQuery.fn.dataTable.isDataTable('#tSin') ? jQuery('#tSin').DataTable() : null;
const marcadas = () => [...SEL.entries()].map(([id, d]) => ({ value: id, dataset: d }));
const filtradas = () => dt ? dt.rows({ search: 'applied' }).nodes().toArray().map(tr => tr.querySelector('.selvm')) : [...document.querySelectorAll('.selvm')];
const cuenta = () => {
  const n = SEL.size, s = document.getElementById('selCuenta');
  if (s) s.textContent = n ? n + ' marcadas' : 'Marca las VMs a recolectar o a clasificar';
  document.querySelector('[data-tour="reintentar"]')?.toggleAttribute('disabled', !n);
  document.querySelectorAll('.btnMarca').forEach(b => b.toggleAttribute('disabled', !n));
  const f = filtradas(), todas = document.getElementById('selTodas');
  if (todas) { const k = f.filter(c => SEL.has(c.value)).length; todas.checked = f.length > 0 && k === f.length; todas.indeterminate = k > 0 && k < f.length; }
};
const poner = (c, on) => { c.checked = on; on ? SEL.set(c.value, { nombre: c.dataset.nombre, ip: c.dataset.ip }) : SEL.delete(c.value); };
document.addEventListener('change', e => { if (e.target.classList.contains('selvm')) { poner(e.target, e.target.checked); cuenta(); } });
document.getElementById('selTodas')?.addEventListener('change', e => { filtradas().forEach(c => poner(c, e.target.checked)); cuenta(); });
// Filtro por resultado (chips)
let catSel = '';
if (dt) {
  DataTable.ext.search.push((s, d, i) => s.nTable.id !== 'tSin' || !catSel || dt.row(i).node().dataset.cat === catSel);
  dt.on('draw', cuenta);
}
document.querySelectorAll('#chipsSin [data-cat]').forEach(b => b.addEventListener('click', () => {
  catSel = b.dataset.cat;
  document.querySelectorAll('#chipsSin [data-cat]').forEach(x => { const on = x === b, col = x.className.match(/btn-(?:outline-)?(primary|danger|warning|secondary|info)/)?.[1] || 'primary';
    x.className = x.className.replace(/btn-(outline-)?(primary|danger|warning|secondary|info)/, on ? 'btn-' + (x.dataset.cat ? col : 'primary') : 'btn-outline-' + (x.dataset.cat ? col : 'primary')); });
  dt?.draw();
}));
// Al enviar (Reintentar o Enviar a…): todas las marcadas, aunque estén en otra página
document.getElementById('tSin')?.closest('form').addEventListener('submit', () => {
  document.getElementById('selInputs').innerHTML = [...SEL.keys()].map(id => `<input type="hidden" name="vms[]" value="${Number(id)}">`).join('');
});
cuenta();
const esc = t => String(t).replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
const modal = document.getElementById('mMarca');
const campos = () => ['mMaClase', 'mMaTipo', 'mMaNota'].map(id => document.getElementById(id));
modal?.addEventListener('show.bs.modal', e => {
  const sel = marcadas(), clase = e.relatedTarget?.dataset.clase, c = CLASES[clase];
  if (!sel.length || !c) { e.preventDefault(); return; }
  // Los campos solo se envían con este modal (así «Reintentar» no manda clase/tipo/nota)
  campos().forEach(x => x.disabled = false);
  document.getElementById('mMaClase').value = clase;
  const tipo = document.getElementById('mMaTipo'); tipo.value = ''; tipo.setAttribute('list', 'tipos-' + clase); tipo.placeholder = PH[clase] || '';
  document.getElementById('mMaNota').value = '';
  document.querySelectorAll('.mMaN').forEach(x => x.textContent = sel.length);
  document.querySelectorAll('.mMaPlur').forEach(x => x.textContent = c.plur);
  document.querySelectorAll('.mMaSing').forEach(x => x.textContent = c.sing.toLowerCase());
  document.getElementById('mMaIco').className = `bi bi-${c.ico} text-${c.color} me-2`;
  document.getElementById('mMaIco2').className = `bi bi-${c.ico} me-1`;
  document.getElementById('mMaGo').className = `btn btn-${c.color}`;
  document.getElementById('mMaAviso').className = `alert alert-${c.color} d-flex small py-2 mb-3`;
  document.getElementById('mMaLista').innerHTML = sel.map(x => `<span class="badge text-bg-light border fw-normal"><i class="bi bi-${c.ico} me-1 text-${c.color}"></i>${esc(x.dataset.nombre)}${x.dataset.ip ? ' <code class="ms-1">' + esc(x.dataset.ip) + '</code>' : ''}</span>`).join('');
});
modal?.addEventListener('shown.bs.modal', () => document.getElementById('mMaTipo').focus());
modal?.addEventListener('hidden.bs.modal', () => campos().forEach(x => x.disabled = true));
// Reintentar: el usuario solo se envía desde su modal
const mRe = document.getElementById('mReint');
mRe?.addEventListener('show.bs.modal', e => { const n = marcadas().length; if (!n) { e.preventDefault(); return; }
  document.querySelectorAll('.mReN').forEach(x => x.textContent = n); document.getElementById('mReCred').disabled = false; });
mRe?.addEventListener('hidden.bs.modal', () => { document.getElementById('mReCred').disabled = true; });
document.getElementById('mReCred')?.addEventListener('change', e => {
  document.getElementById('mReTxt').textContent = e.target.value ? 'Solo se usa este usuario en las VMs marcadas; las demás credenciales no se prueban.' : 'Prueba cada credencial activa, de menor a mayor prioridad, contra cada IP de la VM.';
});
// Enter en el tipo = enviar (si no, el formulario usaría su primer botón: Reintentar)
document.getElementById('mMaTipo')?.addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); document.getElementById('mMaGo').click(); } });
document.querySelector('[data-tour="reintentar"]')?.closest('form').addEventListener('submit', e => {
  if (!SEL.size) { e.preventDefault(); return; }
  const b = e.submitter; if (b) { b.disabled = true; b.insertAdjacentHTML('afterbegin', '<span class="spinner-border spinner-border-sm me-1"></span>'); }
});
</script>
<?php $scripts = ob_get_clean() ?>
