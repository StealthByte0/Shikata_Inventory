/* Shikata · recorrido guiado (estilo "qué hay de nuevo" del iPhone). Sin dependencias.
   Se abre solo la primera vez que entras a cada pantalla; el botón (?) del encabezado lo repite. */
(function () {
  const Q = new URLSearchParams(location.search);
  const ruta = location.pathname.replace(/\/+$/, '') || '/';
  const clave = ruta + (Q.get('tipo') ? '?tipo=' + Q.get('tipo') : '');
  const s = (el, t, x) => ({ el, t, x });

  const TOURS = {
    '/': [
      s(null, '¡Bienvenido a Shikata! 👋', 'Shikata arma tu inventario solo: lee las VMs del vCenter y luego entra a cada Linux para sacar sus datos. Tú solo le das usuario, contraseña o llave. Te enseño dónde está cada cosa; son 8 pasos.'),
      s('[data-tour="asistente"]', 'Tu siguiente paso', 'Esta barra siempre te dice qué falta y te lleva directo. Si algo está mal configurado (por ejemplo un vCenter sin bastión) aquí te avisa.'),
      s('.atl-cuenta', 'Cuenta activa', 'Cada cuenta es un cliente. Aquí cambias de una a otra; solo ves las que te asignaron.'),
      s('.app-sidebar a[href="/conexiones"]', 'Conexiones', 'Aquí das de alta el vCenter, las credenciales SSH y, si hace falta, el bastión (jump). Todo se guarda cifrado.'),
      s('.app-sidebar a[href="/corridas"]', 'Barridos y recolección', 'Aquí lanzas el barrido de VMware y la recolección del sistema operativo, y ves su avance en vivo.'),
      s('.app-sidebar a[href="/vmware"]', 'VMs en VMware', 'Lo que dice el vCenter: Power, DNS Name, todas las IPs, Datacenter, SO según VMware y UUID.'),
      s('.app-sidebar a[href="/servidores"]', 'Servidores', 'El inventario final: una fila por máquina, identificada por su UUID. Puedes editar cualquier dato.'),
      s('.app-sidebar a[href="/sin-acceso"]', 'Sin acceso', 'Las VMs Linux a las que no se pudo entrar y por qué (sin red o credencial rechazada), con botón para reintentar.'),
      s('#atlTourBtn', '¿Te perdiste?', 'Este botón repite el recorrido de la pantalla donde estés. Y en «Manual de uso» está todo con calma.'),
    ],
    '/conexiones': [
      s(null, 'Conexiones', 'Tres cosas: de dónde salen las VMs (vCenter), con qué usuario se entra a los Linux (credenciales) y por dónde pasar si no hay red directa (bastión).'),
      s('a[href="/conexiones/editar?tipo=bastion"]', '1 · Bastión (si lo necesitas)', 'Si el vCenter o los servidores solo se alcanzan desde un jump, agrégalo primero. Si llegas directo, sáltate esto.'),
      s('a[href="/conexiones/editar?tipo=vcenter"]', '2 · vCenter', 'Host, usuario y contraseña del vCenter. Un usuario de solo lectura basta.'),
      s('.atl-probar', 'Probar', 'Antes de barrer, prueba la conexión. Si dice «timed out», casi siempre es que falta elegir el bastión.'),
      s('[data-tour="cadena"]', '3 · Usuarios SSH', 'Puedes poner 2, 3 o más usuarios. En cada VM se prueba el 1; si no entra, el 2, y así. Con las flechitas cambias el orden.'),
      s('.atl-probar-cred', 'Probar un usuario', 'Antes de lanzarlo a todas, pruébalo en UNA VM: te dice si entró y qué datos sacó. Si la contraseña está mal, se detiene al primer intento.'),
    ],
    '/conexiones/editar?tipo=bastion': [
      s('[name="nombre"]', 'Nombre', 'Cualquier etiqueta que reconozcas, ej. «Jump del cliente».'),
      s('label[for="mA"]', 'Modo alias', 'Si en la máquina de Shikata ya entras con «ssh nombre» (está en ~/.ssh/config, con saltos y llaves), elige esto y escribe solo ese nombre.'),
      s('label[for="mM"]', 'Modo manual', 'Si no, captura host, puerto, usuario y la llave o contraseña del jump.'),
    ],
    '/conexiones/editar?tipo=vcenter': [
      s('[name="host"]', 'Host del vCenter', 'Nombre o IP, tal como lo abrirías en el navegador (sin https://).'),
      s('[name="usuario"]', 'Usuario', 'Ej. usuario@vsphere.local o DOMINIO\\usuario. Con permisos de solo lectura basta.'),
      s('[name="secreto"]', 'Contraseña', 'Se guarda cifrada. Al editar, déjala vacía para conservar la que ya está.'),
      s('[name="bastion_id"]', 'Bastión ⚠️', 'Si el vCenter solo se ve desde un jump, elígelo aquí. Es el olvido más común: sin esto sale «Connection timed out».'),
    ],
    '/conexiones/editar?tipo=credencial': [
      s('[data-tour="tabs"]', 'Tus usuarios', 'Cada pestaña es un usuario, en el orden en que se prueban. «+» agrega otro.'),
      s('[name="usuario"]', 'Usuario SSH', 'El usuario con el que entras a los Linux de esta cuenta.'),
      s('[name="prioridad"]', 'Prioridad', 'Si tienes varias credenciales, la de número menor se prueba primero.'),
      s('label[for="aP"]', 'Contraseña o llave', 'Elige cómo entra: con contraseña, o con llave privada (pégala o súbela) y su passphrase si tiene.'),
      s('[name="become"]', 'sudo', 'Solo para leer el UUID y el último parche. Si sudo falla igual se recolecta y el UUID se toma de VMware.'),
      s('[name="bastion_id"]', 'Bastión ⚠️', 'Si los servidores solo se ven desde el jump, elígelo también aquí. Si no, todas saldrán «sin red».'),
    ],
    '/corridas': [
      s('[data-tour="barrer"]', '1 · Barrido VMware', 'Primero esto: trae la lista de VMs con sus IPs y UUID. No entra a ningún servidor.'),
      s('[data-tour="recolectar"]', '2 · Recolección', 'Entra por SSH a cada VM Linux encendida y lee sus datos. Solo lectura, no deja nada en los servidores.'),
      s('[data-tour="historial"]', 'Historial', 'Haz clic en una corrida para ver su bitácora en vivo.'),
    ],
    '/vmware': [
      s('[data-tour="filtros"]', 'Filtros', '«Encendidas sin inventario» te muestra lo que falta por recolectar.'),
      s('[data-tour="csv"]', 'Exportar', 'Bájalo a CSV con las mismas columnas del reporte de VMware.'),
    ],
    '/servidores': [
      s('[data-tour="cabecera"]', 'Dos fuentes, una fila', 'A la izquierda lo que dice VMware, a la derecha lo que dice el propio servidor. Se unen por el UUID de la máquina.'),
      s('[data-tour="csv"]', 'Exportar', 'Todo el inventario a CSV.'),
    ],
    '/servidores/ver': [
      s('[data-tour="uuid"]', 'UUID = identidad', 'Es la llave única: aunque cambie el nombre o la IP, el servidor es el mismo.'),
      s('[data-tour="editar"]', 'Editar', 'Corrige o completa datos. Lo que cambies a mano queda fijado 📌 y la recolección ya no lo pisa.'),
    ],
    '/sin-acceso': [
      s(null, 'Sin acceso', 'Aquí están las VMs Linux encendidas que todavía no están en el inventario, con el resultado de cada IP probada con cada credencial.'),
      s('[data-tour="sel"]', 'Elige', 'Marca algunas (o todas) para recolectarlas. Para la primera prueba te conviene marcar pocas.'),
      s('[data-tour="reintentar"]', 'Recolectar', 'Lanza la recolección solo de las marcadas.'),
    ],
    '/admin/cuentas/editar': [
      s('[name="nombre"]', 'Nombre de la cuenta', 'El cliente o proyecto, ej. «Cliente X».'),
      s('[data-tour="usuarios"]', 'Quién la ve', 'Marca a los compañeros que trabajarán en esta cuenta. Los administradores ven todas.'),
    ],
  };

  const pasos = (TOURS[clave] || TOURS[ruta] || []).filter(p => !p.el || document.querySelector(p.el));
  const kVisto = 'atl-tour:' + (window.ATL_TOUR_USUARIO || '0') + ':' + clave + (clave.startsWith('/conexiones') ? ':v2' : ':v1');   // subir la versión de una pantalla la vuelve a mostrar
  let i = 0, capa, foco, caja;

  function cerrar() {
    [capa, foco, caja].forEach(n => n && n.remove()); capa = foco = caja = null;
    try { localStorage.setItem(kVisto, '1'); } catch (e) {}
    window.removeEventListener('resize', colocar); window.removeEventListener('scroll', colocar, true);
    document.removeEventListener('keydown', teclas);
  }
  function teclas(e) { if (e.key === 'Escape') cerrar(); if (e.key === 'ArrowRight' || e.key === 'Enter') ir(1); if (e.key === 'ArrowLeft') ir(-1); }
  function ir(d) { const n = i + d; if (n < 0) return; if (n >= pasos.length) return cerrar(); i = n; pintar(); }

  function colocar() {
    if (!caja) return;
    const p = pasos[i], el = p.el && document.querySelector(p.el);
    if (!el) { foco.style.display = 'none'; capa.classList.add('solo');
      caja.style.left = Math.max(12, (innerWidth - caja.offsetWidth) / 2) + 'px'; caja.style.top = Math.max(12, (innerHeight - caja.offsetHeight) / 2.4) + 'px'; caja.dataset.flecha = ''; return; }
    capa.classList.remove('solo'); foco.style.display = '';
    const r = el.getBoundingClientRect(), m = 6;
    Object.assign(foco.style, { left: r.left - m + 'px', top: r.top - m + 'px', width: r.width + 2 * m + 'px', height: r.height + 2 * m + 'px' });
    const w = caja.offsetWidth, h = caja.offsetHeight;
    let top, left, fl;
    if (r.right + 16 + w < innerWidth && r.width < innerWidth / 3) { left = r.right + 16; top = r.top + r.height / 2 - h / 2; fl = 'izq'; }
    else if (r.bottom + 16 + h < innerHeight) { top = r.bottom + 16; left = r.left + r.width / 2 - w / 2; fl = 'arriba'; }
    else { top = r.top - 16 - h; left = r.left + r.width / 2 - w / 2; fl = 'abajo'; }
    caja.style.left = Math.min(Math.max(12, left), innerWidth - w - 12) + 'px';
    caja.style.top = Math.min(Math.max(12, top), innerHeight - h - 12) + 'px';
    caja.dataset.flecha = fl;
  }

  function pintar() {
    const p = pasos[i], el = p.el && document.querySelector(p.el);
    if (el) el.scrollIntoView({ block: 'center', behavior: 'instant' in document.documentElement.style ? 'instant' : 'auto' });
    const ult = i === pasos.length - 1;
    caja.innerHTML = '<div class="atl-tour-dots">' + pasos.map((_, k) => '<span class="' + (k === i ? 'on' : '') + '"></span>').join('') + '</div>'
      + '<h6></h6><p></p><div class="atl-tour-bot"><button class="btn btn-link btn-sm text-body-secondary px-0" data-a="x">Saltar</button>'
      + '<span class="ms-auto"></span>' + (i ? '<button class="btn btn-outline-secondary btn-sm" data-a="-1">Atrás</button>' : '')
      + '<button class="btn btn-primary btn-sm" data-a="1">' + (ult ? '¡Listo!' : 'Siguiente') + '</button></div>';
    caja.querySelector('h6').textContent = p.t; caja.querySelector('p').textContent = p.x;
    caja.querySelectorAll('button').forEach(b => b.onclick = () => b.dataset.a === 'x' ? cerrar() : ir(+b.dataset.a));
    caja.classList.remove('entra'); void caja.offsetWidth; caja.classList.add('entra');
    requestAnimationFrame(colocar);
  }

  function iniciar() {
    if (!pasos.length) { location.href = '/ayuda'; return; }
    if (caja) cerrar();
    i = 0;
    capa = document.createElement('div'); capa.className = 'atl-tour-capa'; capa.onclick = cerrar;
    foco = document.createElement('div'); foco.className = 'atl-tour-foco';
    caja = document.createElement('div'); caja.className = 'atl-tour-caja'; caja.setAttribute('role', 'dialog');
    document.body.append(capa, foco, caja);
    window.addEventListener('resize', colocar); window.addEventListener('scroll', colocar, true);
    document.addEventListener('keydown', teclas);
    pintar();
  }

  document.getElementById('atlTourBtn')?.addEventListener('click', e => { e.preventDefault(); iniciar(); });
  let visto = false; try { visto = localStorage.getItem(kVisto) === '1'; } catch (e) {}
  if (pasos.length && !visto) setTimeout(iniciar, 450);
})();
