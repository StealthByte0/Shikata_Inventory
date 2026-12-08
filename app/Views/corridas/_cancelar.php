<?php
/* Botón «Cancelar» de una corrida (cualquier tipo). Va junto al badge #est de cada página de corrida.
   Se esconde solo cuando el estado deja de ser en_cola/corriendo. */
if (puede('operador') && in_array($c['estado'], ['en_cola', 'corriendo'], true)):
  $parC = json_decode((string) ($c['parametros'] ?? ''), true) ?: [];
  $avisoC = $c['tipo'] === 'cis' && ($parC['modo'] ?? '') === 'aplicar'
    ? '¿Cancelar la corrida #' . (int) $c['id'] . '? Está APLICANDO CIS: los servidores que vayan a medias quedan como estén (revisa sus respaldos).'
    : '¿Cancelar la corrida #' . (int) $c['id'] . '? Se detienen el playbook y sus conexiones; lo que ya terminó se conserva.'; ?>
<form method="post" action="/corridas/cancelar" class="ms-2" id="atlCancelar" onsubmit="return confirm(this.dataset.aviso)" data-aviso="<?= e($avisoC) ?>">
  <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $c['id'] ?>"><input type="hidden" name="volver" value="<?= e(strtok($_SERVER['REQUEST_URI'] ?? '', '#')) ?>">
  <button class="btn btn-outline-danger btn-sm"><i class="bi bi-stop-circle me-1"></i>Cancelar</button>
</form>
<script>
(() => {
  const est = document.getElementById('est'), f = document.getElementById('atlCancelar');
  if (!est || !f) return;
  new MutationObserver(() => { if (!['en_cola', 'corriendo'].includes(est.textContent.trim())) f.remove(); }).observe(est, {childList: true, characterData: true, subtree: true});
})();
</script>
<?php endif ?>
