/* Shikata · progreso de corridas en vivo (encabezado, historial y detalle). */
(function () {
  const fmt = s => { if (s == null) return '—'; s = Math.max(0, s | 0); const h = s / 3600 | 0, m = (s % 3600) / 60 | 0, x = s % 60;
    return (h ? h + ' h ' : '') + (h || m ? m + ' min ' : '') + (h ? '' : x + ' s'); };
  const color = e => ({ terminada: 'success', fallida: 'danger', cancelada: 'warning', en_cola: 'secondary' }[e] || 'primary');

  // Barra: con porcentaje si se conoce; si no, rayada y animada
  window.atlBarra = function (p, estado, alto) {
    const vivo = estado === 'corriendo' || estado === 'en_cola';
    const pct = p && p.pct != null ? p.pct : null;
    const w = pct == null ? 100 : Math.max(pct, vivo ? 2 : 0);
    const cls = 'progress-bar bg-' + color(estado) + (vivo ? ' progress-bar-striped progress-bar-animated' : '') + (pct == null && vivo ? ' opacity-50' : '');
    return '<div class="progress atl-prog" style="height:' + (alto || 8) + 'px" role="progressbar" aria-valuenow="' + (pct ?? 0) + '" aria-valuemin="0" aria-valuemax="100">'
      + '<div class="' + cls + '" style="width:' + w + '%">' + (alto >= 18 && pct != null ? pct + ' %' : '') + '</div></div>';
  };
  window.atlTiempo = fmt;

  // Indicador del encabezado: aparece en cualquier pantalla mientras haya una corrida activa
  const pill = document.getElementById('atlCorridaPill');
  async function encabezado() {
    if (!pill) return;
    try {
      const r = await (await fetch('/corridas/en-curso', { headers: { 'X-Requested-With': 'fetch' } })).json();
      const c = r.filter(x => x.estado === 'corriendo' || x.estado === 'en_cola').pop();
      if (c) {
        const p = c.prog || {}, pct = p.pct != null ? p.pct + ' %' : '…';
        pill.href = '/corridas/ver?id=' + c.id;
        pill.innerHTML = '<span class="spinner-grow spinner-grow-sm me-2 text-info"></span><b>' + (c.tipo === 'vmware' ? 'Barriendo VMware' : 'Recolectando') + '</b>'
          + '<span class="mx-2">' + pct + '</span><span class="atl-prog-mini">' + atlBarra(p, c.estado, 6) + '</span>';
        pill.classList.remove('d-none');
      } else pill.classList.add('d-none');
      // historial: actualiza las filas en curso
      r.forEach(c => {
        const celda = document.querySelector('[data-prog-corrida="' + c.id + '"]'); if (!celda) return;
        const p = c.prog || {};
        celda.innerHTML = atlBarra(p, c.estado, 8) + '<div class="small text-body-secondary mt-1">'
          + (p.total ? p.procesadas + ' / ' + p.total + ' VMs · ' + p.ok + ' recolectadas' : (p.fase || '')) + (p.eta ? ' · faltan ~' + fmt(p.eta) : '') + '</div>';
        const est = document.querySelector('[data-est-corrida="' + c.id + '"]');
        if (est) { est.className = 'badge text-bg-' + color(c.estado); est.textContent = c.estado; }
        if (!['corriendo', 'en_cola'].includes(c.estado)) document.querySelector('[data-cancelar-corrida="' + c.id + '"]')?.remove();
      });
      const activo = r.some(x => x.estado === 'corriendo' || x.estado === 'en_cola');
      setTimeout(encabezado, activo ? 3000 : 15000);
    } catch (e) { setTimeout(encabezado, 20000); }
  }
  encabezado();
})();
