# -*- coding: utf-8 -*-
# Shikata · healthcheck (SOLO LECTURA). Viaja dentro del comando (raw, como texto en «python -c»): no se copia ni se deja nada en el servidor
# y no cambia nada. Revisa CPU, memoria, swap, discos, montajes, hora, servicios, red, procesos y kernel; y si el servidor es
# nodo de un cluster (Pacemaker/Corosync, Oracle Grid/RAC o Veritas VCS), la salud del cluster. Con sudo ve más (crm_mon,
# mensajes del kernel); sin sudo marca «sin permiso» lo que no pudo leer.
# Variables: SALUD_MODO = todo | general | cluster ; SALUD_U = umbrales en JSON (los manda Shikata).
# Salida por tabulador: H=dato del servidor, R=revisión (grupo, clave, revisión, estado, valor, detalle), K=dato del cluster. Termina con ##FIN.
from __future__ import print_function, unicode_literals
import os, re, sys, io, json, time, socket, subprocess
NULO = open(os.devnull, 'rb')   # ningún comando hijo toca la terminal de la sesión (raw usa -tt)

try: texto = unicode
except NameError: texto = str
def u(s):
    if s is None: return ''
    if isinstance(s, bytes): return s.decode('utf-8', 'replace')
    return s if isinstance(s, texto) else texto(s)
if sys.version_info[0] < 3:
    import codecs; sys.stdout = codecs.getwriter('utf-8')(sys.stdout)
def limpia(s): return re.sub(r'[\t\r\n]+', ' ', u(s)).strip()

U = {'carga_warn': 1.5, 'carga_crit': 3.0, 'cpu_warn': 90, 'cpu_crit': 98, 'iowait_warn': 20, 'iowait_crit': 40,
     'mem_warn': 10, 'mem_crit': 5, 'swap_warn': 50, 'swap_crit': 80, 'disco_warn': 85, 'disco_crit': 95,
     'inodos_warn': 85, 'inodos_crit': 95, 'zombies_warn': 10, 'zombies_crit': 50, 'bloqueados_warn': 5,
     'offset_warn': 1.0, 'offset_crit': 30.0, 'uptime_info': 1, 'servicios_ignorar': ['insights-client.service']}
try: U.update(json.loads(os.environ.get('SALUD_U') or '{}'))
except Exception: pass
MODO = os.environ.get('SALUD_MODO', 'todo')
ROOT = os.geteuid() == 0

def leer(p, n=500000):
    try:
        with io.open(p, 'r', encoding='utf-8', errors='replace') as f: return f.read(n)
    except Exception: return None
def correr(cmd, t=15):
    """(rc, salida). rc 124 = se pasó del tiempo; 127 = no existe."""
    try:
        p = subprocess.Popen(['timeout', str(t)] + cmd, stdin=NULO, stdout=subprocess.PIPE, stderr=subprocess.STDOUT)
        o = u(p.communicate()[0]); return p.returncode, o
    except Exception as e: return 127, u(e)
def existe(b):
    for d in os.environ.get('PATH', '').split(':'):
        if d and os.access(os.path.join(d, b), os.X_OK): return os.path.join(d, b)
    return None
def H(k, v): print('H\t%s\t%s' % (k, limpia(v)))
KT = ['']
def K(k, v):
    if k == 'tipo': KT[0] = v
    print('K\t%s\t%s\t%s' % (KT[0], k, limpia(v)))
def R(grupo, clave, rev, estado, valor='', detalle=''):
    print('R\t%s\t%s\t%s\t%s\t%s\t%s' % (grupo, limpia(clave), limpia(rev), estado, limpia(valor)[:200], limpia(detalle)[:1500]))
def nivel(v, w, c, al_reves=False):
    if v is None: return 'NA'
    if al_reves: return 'CRIT' if v <= c else ('WARN' if v <= w else 'OK')
    return 'CRIT' if v >= c else ('WARN' if v >= w else 'OK')
def unicos(l):
    v = []
    for x in l:
        if x not in v: v.append(x)
    return v
def f1(x): return ('%.1f' % x).rstrip('0').rstrip('.')
def dur(seg):
    seg = int(seg); d, r = divmod(seg, 86400); h, r = divmod(r, 3600); m = r // 60
    return ('%d d %d h' % (d, h)) if d else (('%d h %d min' % (h, m)) if h else '%d min' % m)

H('hostname', socket.gethostname()); H('root', '1' if ROOT else '0')
osr = leer('/etc/os-release') or ''
m = re.search(r'^PRETTY_NAME="?([^"\n]+)', osr, re.M)
H('so', m.group(1) if m else (leer('/etc/redhat-release') or '').strip()); H('kernel', os.uname()[2])

# ------------------------------------------------------------------ revisiones generales
def generales():
    G = 'Sistema'
    # Uptime
    up = float((leer('/proc/uptime') or '0').split()[0])
    H('uptime', int(up))
    R(G, 'uptime', 'Tiempo encendido', 'INFO' if up < U['uptime_info'] * 86400 else 'OK', dur(up), 'Reinició hace poco' if up < U['uptime_info'] * 86400 else '')
    # CPU: dos muestras de /proc/stat con 2 s de diferencia
    def stat():
        l = (leer('/proc/stat') or 'cpu 0').splitlines()[0].split()[1:]
        return [int(x) for x in l] + [0] * (10 - len(l))
    a = stat(); time.sleep(2); b = stat()
    d = [y - x for x, y in zip(a, b)]; tot = float(sum(d[:8])) or 1.0
    ocupado = 100.0 * (tot - d[3] - d[4]) / tot; iow = 100.0 * d[4] / tot
    R(G, 'cpu', 'Uso de CPU', nivel(ocupado, U['cpu_warn'], U['cpu_crit']), f1(ocupado) + ' %', 'muestra de 2 s')
    R(G, 'iowait', 'Espera de disco (I/O wait)', nivel(iow, U['iowait_warn'], U['iowait_crit']), f1(iow) + ' %', 'muestra de 2 s')
    ncpu = len(re.findall(r'^processor', leer('/proc/cpuinfo') or '', re.M)) or 1
    la = [float(x) for x in (leer('/proc/loadavg') or '0 0 0').split()[:3]]
    R(G, 'carga', 'Carga del sistema', nivel(la[2] / ncpu, U['carga_warn'], U['carga_crit']), '%s / %d CPU' % (f1(la[2]), ncpu),
      'promedio 1/5/15 min: %s %s %s (por CPU: %s)' % (f1(la[0]), f1(la[1]), f1(la[2]), f1(la[2] / ncpu)))

    M = 'Memoria'
    mi = {}
    for l in (leer('/proc/meminfo') or '').splitlines():
        p = l.split()
        if len(p) >= 2: mi[p[0].rstrip(':')] = int(p[1])
    mt = mi.get('MemTotal', 0)
    disp = mi.get('MemAvailable', mi.get('MemFree', 0) + mi.get('Buffers', 0) + mi.get('Cached', 0))
    if mt:
        pd = 100.0 * disp / mt
        R(M, 'memoria', 'Memoria disponible', nivel(pd, U['mem_warn'], U['mem_crit'], True), f1(pd) + ' %',
          '%s GB libres de %s GB' % (f1(disp / 1048576.0), f1(mt / 1048576.0)))
    st = mi.get('SwapTotal', 0)
    if st:
        ps = 100.0 * (st - mi.get('SwapFree', 0)) / st
        R(M, 'swap', 'Swap en uso', nivel(ps, U['swap_warn'], U['swap_crit']), f1(ps) + ' %', '%s GB de %s GB' % (f1((st - mi.get('SwapFree', 0)) / 1048576.0), f1(st / 1048576.0)))
    else: R(M, 'swap', 'Swap en uso', 'INFO', 'sin swap', 'El servidor no tiene swap configurada')

    # Mensajes del kernel de las últimas 24 h (OOM y errores de disco/hardware): journal con root, o /var/log/messages si se puede leer
    kern = None; fuente = ''
    if existe('journalctl'):
        rc, o = correr(['journalctl', '-k', '--since', '-24h', '--no-pager', '-q', '-o', 'short'], 20)
        if rc == 0 and (o.strip() or ROOT): kern = o; fuente = 'journal'
    if kern is None:
        for f in ('/var/log/messages', '/var/log/kern.log', '/var/log/syslog'):
            t = leer(f, 30000000)
            if t is not None:
                lim = time.time() - 86400; dia = []
                for l in t.splitlines()[-200000:]:
                    if ' kernel:' not in l: continue
                    try:
                        ts = time.mktime(time.strptime(time.strftime('%Y ') + l[:15], '%Y %b %d %H:%M:%S'))
                        if ts > time.time() + 86400: ts = time.mktime(time.strptime(str(int(time.strftime('%Y')) - 1) + ' ' + l[:15], '%Y %b %d %H:%M:%S'))
                    except Exception: continue
                    if ts >= lim: dia.append(l)
                kern = '\n'.join(dia); fuente = f; break
    if kern is None:
        R(M, 'oom', 'OOM killer (24 h)', 'NA', 'sin permiso', 'No se pudo leer el journal ni /var/log/messages: corre con sudo para verlo')
        R('Kernel', 'errores_hw', 'Errores de disco / hardware (24 h)', 'NA', 'sin permiso', 'No se pudo leer el journal ni /var/log/messages')
    else:
        oom = [l for l in kern.splitlines() if re.search(r'Out of memory|oom-kill|Killed process', l)]
        mat = sorted(set(re.findall(r'Killed process \d+ \(([^)]+)\)', '\n'.join(oom))))
        R(M, 'oom', 'OOM killer (24 h)', 'CRIT' if oom else 'OK', '%d evento(s)' % len([l for l in oom if 'Killed process' in l] or oom) if oom else '0',
          ('mató a: ' + ', '.join(mat) if mat else oom[-1][-300:]) if oom else 'fuente: ' + fuente)
        hw = [l for l in kern.splitlines() if re.search(r'I/O error|blk_update_request|Buffer I/O|EXT4-fs error|XFS .*(error|Corruption|shutdown)|Medium Error|'
                                                      r'Hardware Error|Machine check|hung_task|blocked for more than|soft lockup|hard LOCKUP|NMI watchdog|'
                                                      r'task abort|SCSI error|rejecting I/O|remounting filesystem read-only', l, re.I)]
        R('Kernel', 'errores_hw', 'Errores de disco / hardware (24 h)', ('CRIT' if any(re.search(r'read-only|Corruption|shutdown|I/O error', l) for l in hw) else 'WARN') if hw else 'OK',
          '%d mensaje(s)' % len(hw) if hw else '0', ' | '.join(re.sub(r'^.*?kernel: ', '', l)[:160] for l in hw[-4:]) if hw else 'fuente: ' + fuente)

    # Discos: espacio e inodos de los sistemas de archivos locales (df -l y con tiempo límite: un NFS caído no lo cuelga)
    D = 'Discos'
    falsos = ('tmpfs', 'devtmpfs', 'squashfs', 'overlay', 'iso9660', 'udf', 'fuse.lxcfs', 'nsfs', 'ramfs')
    rc, o = correr(['df', '-PTl'], 20); rci, oi = correr(['df', '-PTli'], 20)
    ino = {}
    for l in oi.splitlines()[1:]:
        p = l.split()
        if len(p) >= 7 and p[5].endswith('%') and p[5][:-1].isdigit(): ino[' '.join(p[6:])] = int(p[5][:-1])
    ro_todos = set(x.split()[1] for x in (leer('/proc/mounts') or '').splitlines() if len(x.split()) >= 4 and 'ro' in x.split()[3].split(','))
    if rc == 124: R(D, 'df', 'Espacio en disco', 'CRIT', 'df no responde', 'df -l tardó más de 20 s')
    for l in o.splitlines()[1:]:
        p = l.split()
        if len(p) < 7 or p[1] in falsos or not p[5].endswith('%') or not p[5][:-1].isdigit() or not p[2].isdigit(): continue
        mp = ' '.join(p[6:]); pc = int(p[5][:-1]); ip = ino.get(mp)
        if mp in ro_todos: continue   # solo lectura a propósito (imágenes, ISO): lleno es normal
        e1 = nivel(pc, U['disco_warn'], U['disco_crit']); e2 = nivel(ip, U['inodos_warn'], U['inodos_crit']) if ip is not None else 'OK'
        libre = int(p[4]) / 1048576.0
        R(D, 'fs:' + mp, 'Espacio ' + mp, e1, '%d %%' % pc, '%s GB libres de %s GB (%s)' % (f1(libre), f1(int(p[2]) / 1048576.0), p[1]))
        if ip is not None and e2 != 'OK': R(D, 'ino:' + mp, 'Inodos ' + mp, e2, '%d %%' % ip, 'inodos en uso')
    # Sistemas de archivos que el kernel pasó a solo lectura
    fstab = leer('/etc/fstab') or ''
    mon = [l.split() for l in (leer('/proc/mounts') or '').splitlines() if len(l.split()) >= 4]
    ro = [x[1] for x in mon if x[2] in ('ext2', 'ext3', 'ext4', 'xfs', 'btrfs', 'jfs') and 'ro' in x[3].split(',') and not x[1].startswith('/sysroot')]
    ro_fstab = []
    for l in fstab.splitlines():
        p = l.split()
        if len(p) >= 4 and not p[0].startswith('#') and 'ro' in p[3].split(','): ro_fstab.append(p[1])
    ro = [x for x in ro if x not in ro_fstab]
    R(D, 'solo_lectura', 'Sistemas de archivos en solo lectura', 'CRIT' if ro else 'OK', ', '.join(ro) if ro else 'ninguno', 'El kernel los pasó a solo lectura (error de disco o del FS)' if ro else '')

    # Montajes: lo que /etc/fstab pide y no está montado; montajes de red que no responden
    N = 'Montajes'
    montados = set(x[1].replace('\\040', ' ') for x in mon)
    faltan = []
    for l in fstab.splitlines():
        p = l.split()
        if len(p) < 4 or p[0].startswith('#') or p[1] in ('none', 'swap') or p[2] in ('swap', 'none') or 'noauto' in p[3].split(','): continue
        if p[1].replace('\\040', ' ') not in montados: faltan.append(p[1])
    R(N, 'fstab', 'Montajes de /etc/fstab', 'WARN' if faltan else 'OK', '%d sin montar' % len(faltan) if faltan else 'todos montados', ', '.join(faltan[:20]))
    red = [x for x in mon if x[2].startswith(('nfs', 'cifs', 'smb', 'fuse.sshfs', 'glusterfs', 'ceph'))]
    colgados = []
    for x in red[:60]:
        rc, _ = correr(['stat', '-t', x[1].replace('\\040', ' ')], 5)
        if rc == 124: colgados.append(x[1] + ' (' + x[0] + ')')
    if red: R(N, 'red', 'Montajes de red', 'CRIT' if colgados else 'OK', ('%d de %d no responden' % (len(colgados), len(red))) if colgados else '%d responden' % len(red), ', '.join(colgados[:10]))

    # Hora sincronizada
    T = 'Hora'
    est = None; det = ''
    if existe('chronyc'):
        rc, o = correr(['chronyc', '-n', 'tracking'], 8)
        if rc == 0 and 'Leap status' in o:
            leap = re.search(r'Leap status\s*:\s*(.+)', o).group(1).strip()
            off = re.search(r'System time\s*:\s*([\d.]+) seconds (slow|fast)', o)
            ref = re.search(r'Reference ID\s*:\s*\S+\s*\(([^)]*)\)', o)
            offv = float(off.group(1)) if off else 0.0
            est = 'CRIT' if leap != 'Normal' else nivel(offv, U['offset_warn'], U['offset_crit'])
            R(T, 'ntp', 'Hora sincronizada (NTP)', est, 'sincronizada' if leap == 'Normal' else 'NO sincronizada', 'chrony · servidor %s · desfase %s s · %s' % (ref.group(1) if ref else '?', f1(offv), leap))
    if est is None and existe('ntpq'):
        rc, o = correr(['ntpq', '-pn'], 8)
        if rc == 0:
            sel = [l for l in o.splitlines() if l.startswith('*')]
            est = 'OK' if sel else 'CRIT'
            off = abs(float(sel[0].split()[8])) / 1000.0 if sel and len(sel[0].split()) > 8 else 0
            if sel: est = nivel(off, U['offset_warn'], U['offset_crit'])
            R(T, 'ntp', 'Hora sincronizada (NTP)', est, 'sincronizada' if sel else 'NO sincronizada', 'ntpd · ' + ('servidor %s · desfase %s s' % (sel[0].split()[0][1:], f1(off)) if sel else 'ningún servidor seleccionado'))
    if est is None and existe('timedatectl'):
        rc, o = correr(['timedatectl'], 8)
        s = re.search(r'(NTP synchronized|System clock synchronized)\s*:\s*(\w+)', o)
        if s: est = 'OK' if s.group(2) == 'yes' else 'CRIT'; R(T, 'ntp', 'Hora sincronizada (NTP)', est, 'sincronizada' if est == 'OK' else 'NO sincronizada', 'timedatectl')
    if est is None: R(T, 'ntp', 'Hora sincronizada (NTP)', 'CRIT', 'sin servicio', 'No hay chrony ni ntpd respondiendo')

    # Servicios systemd en estado failed
    S = 'Servicios'
    if existe('systemctl'):
        rc, o = correr(['systemctl', '--failed', '--no-legend', '--plain', '--no-pager'], 15)
        UNI = re.compile(r'^[\w@\\:.+-]+\.(service|mount|socket|timer|target|path|swap|scope|slice|automount|device)$')
        f = []
        for l in o.splitlines():
            t = l.replace('●', ' ').replace('*', ' ').split()
            if t and UNI.match(t[0]) and t[0] not in f: f.append(t[0])
        if rc == 124: f.append('(systemctl no respondió)')
        ign = [x for x in f if x in U.get('servicios_ignorar', [])]; f = [x for x in f if x not in ign]
        R(S, 'failed', 'Unidades systemd en falla', 'WARN' if f else 'OK', '%d' % len(f), ', '.join(f[:25]) + ((' · ' if f else '') + 'se ignoran: ' + ', '.join(ign) if ign else ''))
    # Reinicio pendiente (kernel o librerías actualizadas sin reiniciar)
    nr = existe('needs-restarting')
    if nr:
        rc, o = correr([nr, '-r'], 40)
        if rc in (0, 1) and ('Reboot' in o or 'reboot' in o):
            R('Kernel', 'reinicio', 'Reinicio pendiente', 'WARN' if rc == 1 else 'OK', 'sí' if rc == 1 else 'no', ' '.join(l.strip() for l in o.splitlines()[1:4] if l.strip())[:300] if rc == 1 else '')
            nr = 'ok'
    if nr != 'ok' and existe('rpm'):
        rc, o = correr(['rpm', '-q', '--last', 'kernel', 'kernel-uek'], 15)
        k = [l.split()[0] for l in o.splitlines() if l.startswith('kernel')]
        if k:
            nuevo = re.sub(r'^kernel(-uek)?-', '', k[0]); act = os.uname()[2]
            R('Kernel', 'reinicio', 'Reinicio pendiente', 'WARN' if nuevo != act else 'OK', 'sí' if nuevo != act else 'no', ('kernel instalado más nuevo: ' + nuevo + ' (corre ' + act + ')') if nuevo != act else '')

    # Red: gateway y nombre
    Rd = 'Red'
    gw = None
    for l in (leer('/proc/net/route') or '').splitlines()[1:]:
        p = l.split()
        if len(p) > 2 and p[1] == '00000000' and p[2] != '00000000':
            gw = '.'.join(str(int(p[2][i:i + 2], 16)) for i in (6, 4, 2, 0)); break
    if gw:
        rc, o = correr(['ping', '-c', '3', '-W', '2', '-i', '0.3', gw], 10)
        perd = re.search(r'(\d+)% packet loss', o)
        pv = int(perd.group(1)) if perd else 100
        if pv == 100:   # muchos gateways filtran ICMP: si contestó ARP (MAC completa) la red sí está
            arp = [l.split() for l in (leer('/proc/net/arp') or '').splitlines()[1:]]
            if any(x[0] == gw and x[2] == '0x2' for x in arp if len(x) >= 4):
                R(Rd, 'gateway', 'Gateway responde', 'OK', gw, 'no contesta ping (ICMP filtrado) pero responde en la red (ARP)'); pv = -1
        if pv >= 0: R(Rd, 'gateway', 'Gateway responde', 'CRIT' if pv == 100 else ('WARN' if pv > 0 else 'OK'), gw, ('%d %% de paquetes perdidos' % pv) if pv else re.sub(r'.*= ', 'rtt ', (o.strip().splitlines() or [''])[-1])[:80])
    else: R(Rd, 'gateway', 'Gateway responde', 'WARN', 'sin ruta por defecto', '')
    try:
        socket.getaddrinfo(socket.gethostname(), None); R(Rd, 'dns', 'Se resuelve su propio nombre', 'OK', socket.gethostname(), '')
    except Exception: R(Rd, 'dns', 'Se resuelve su propio nombre', 'WARN', socket.gethostname(), 'ni DNS ni /etc/hosts lo resuelven')

    # Procesos: zombies y bloqueados (estado D)
    P = 'Procesos'
    zomb = {}; dst = []; total = 0
    for pid in os.listdir('/proc'):
        if not pid.isdigit(): continue
        s = leer('/proc/%s/stat' % pid, 2000)
        if not s: continue
        total += 1
        m = re.match(r'\d+ \((.*)\) (\S) (\d+)', s)
        if not m: continue
        if m.group(2) == 'Z':
            pp = leer('/proc/%s/comm' % m.group(3), 200) or '?'
            zomb[pp.strip()] = zomb.get(pp.strip(), 0) + 1
        elif m.group(2) == 'D': dst.append(m.group(1))
    nz = sum(zomb.values())
    R(P, 'zombies', 'Procesos zombie', nivel(nz, U['zombies_warn'], U['zombies_crit']), '%d' % nz, ', '.join('%s: %d' % kv for kv in sorted(zomb.items(), key=lambda x: -x[1])[:6]) and 'padres → ' + ', '.join('%s: %d' % kv for kv in sorted(zomb.items(), key=lambda x: -x[1])[:6]))
    R(P, 'bloqueados', 'Procesos bloqueados en disco (D)', 'WARN' if len(dst) >= U['bloqueados_warn'] else 'OK', '%d' % len(dst), ', '.join(sorted(set(dst))[:10]))
    H('procesos', total)

# ------------------------------------------------------------------ clusters
def pacemaker():
    C = 'Cluster'
    conf = leer('/etc/corosync/corosync.conf')
    act = {}
    for svc in ('corosync', 'pacemaker', 'pcsd'):
        rc, o = correr(['systemctl', 'is-active', svc], 5); act[svc] = o.strip().splitlines()[0] if o.strip() else '?'
    if conf is None and act['pacemaker'] != 'active' and act['corosync'] != 'active': return False
    nombre = re.search(r'cluster_name\s*:\s*(\S+)', conf or '')
    K('tipo', 'pacemaker'); K('nombre', nombre.group(1) if nombre else '')
    nodos = re.findall(r'^\s*name\s*:\s*(\S+)', conf or '', re.M) or re.findall(r'ring0_addr\s*:\s*(\S+)', conf or '')
    K('nodos', ' '.join(nodos))
    R(C, 'servicios', 'Servicios corosync / pacemaker', 'OK' if act['corosync'] == act['pacemaker'] == 'active' else 'CRIT',
      'corosync %s · pacemaker %s' % (act['corosync'], act['pacemaker']), 'pcsd ' + act['pcsd'])
    if act['pacemaker'] != 'active':
        R(C, 'estado', 'Estado del cluster', 'CRIT', 'pacemaker detenido en este nodo', 'El nodo no participa en el cluster'); return True
    rc, M = correr(['crm_mon', '-1', '-r', '-f', '-A'], 20)
    if rc != 0 or 'Cluster Summary' not in M and 'Current DC' not in M and 'Stack:' not in M:
        R(C, 'estado', 'Estado del cluster', 'NA', 'sin permiso', 'crm_mon no se pudo leer sin root: lanza el healthcheck con sudo · ' + M.strip()[:200]); return True
    K('visible', '1')
    dc = re.search(r'Current DC:\s*(.+)', M); dcv = dc.group(1).strip() if dc else ''
    quorum = 'with quorum' in dcv or 'partition with quorum' in M
    R(C, 'quorum', 'Quórum', 'OK' if quorum else 'CRIT', 'con quórum' if quorum else 'SIN quórum', 'DC: ' + re.sub(r'\s*-\s*partition.*', '', dcv))
    if dcv.startswith('NONE'): R(C, 'dc', 'Coordinador (DC)', 'CRIT', 'ninguno', 'No hay nodo coordinador')
    K('dc', re.sub(r'\s*\(.*', '', dcv))
    on = re.search(r'Online:\s*\[\s*(.*?)\s*\]', M); off = re.search(r'OFFLINE:\s*\[\s*(.*?)\s*\]', M)
    online = on.group(1).split() if on else []; offline = off.group(1).split() if off else []
    # Formato nuevo (pacemaker 2.1): "* Node x: online/standby/UNCLEAN"
    for nd, est in re.findall(r'^\s*\*?\s*Node ([^:\s]+):\s*(\S+)', M, re.M):
        if est.lower().startswith('online') and nd not in online: online.append(nd)
        elif est.lower().startswith('offline') and nd not in offline: offline.append(nd)
    standby = re.findall(r'Node ([^:\s]+):\s*standby', M); unclean = re.findall(r'Node ([^:\s(]+)[^\n]*UNCLEAN', M)
    mant = re.findall(r'Node ([^:\s]+):\s*maintenance', M)
    K('online', ' '.join(online)); K('offline', ' '.join(offline))
    est = 'CRIT' if offline or unclean else ('WARN' if standby or mant else 'OK')
    R(C, 'nodos', 'Nodos', est, '%d en línea' % len(online) + (', %d fuera' % len(offline) if offline else ''),
      '; '.join(x for x in ['en línea: ' + ' '.join(online) if online else '', 'FUERA: ' + ' '.join(offline) if offline else '',
                             'standby: ' + ' '.join(standby) if standby else '', 'UNCLEAN: ' + ' '.join(unclean) if unclean else '',
                             'mantenimiento: ' + ' '.join(mant) if mant else ''] if x))
    if re.search(r'Resource management is DISABLED|maintenance-mode', M, re.I):
        R(C, 'mantenimiento', 'Modo mantenimiento del cluster', 'WARN', 'activo', 'Pacemaker no está administrando los recursos (maintenance-mode)')
    # Recursos
    sec = M.split('Full List of Resources')[-1] if 'Full List of Resources' in M else M
    sec = re.split(r'\n\s*(Migration Summary|Node Attributes|Failed Resource Actions|Failed Actions|Operations|Tickets)', sec)[0]
    fallidos = re.findall(r'^\s*\*?\s*(\S+)\s+\(([^)]*)\):\s*FAILED', sec, re.M)
    detenidos = [(n, t, r) for n, t, r in re.findall(r'^\s*\*?\s*(\S+)\s+\(([^)]*)\):\s*Stopped(.*)$', sec, re.M)]
    deshab = [n for n, t, r in detenidos if 'disabled' in r]
    detenidos = [n for n, t, r in detenidos if 'disabled' not in r]
    arriba = re.findall(r'^\s*\*?\s*(\S+)\s+\(([^)]*)\):\s*(Started|Promoted|Unpromoted|Master|Slave)\s*(\S*)', sec, re.M)
    nres = len(arriba) + len(fallidos) + len(detenidos) + len(deshab)
    R(C, 'recursos', 'Recursos', 'CRIT' if fallidos else ('WARN' if detenidos else 'OK'), '%d de %d arriba' % (len(arriba), nres),
      '; '.join(x for x in ['FALLIDOS: ' + ', '.join(unicos(n for n, _ in fallidos)) if fallidos else '', 'detenidos: ' + ', '.join(unicos(detenidos)) if detenidos else '',
                             'deshabilitados a propósito: ' + ', '.join(unicos(deshab)) if deshab else ''] if x))
    K('recursos', ' '.join('%s=%s@%s' % (n, e, h) for n, t, e, h in arriba)[:3000])
    # Acciones fallidas y conteo de fallas
    fa = re.split(r'\n\s*\*?\s*Failed (Resource )?Actions:?', M)
    acc = [l.strip(' *') for l in fa[-1].splitlines()[1:] if l.strip() and re.search(r"(on|'\S+' on)\s", l)] if len(fa) > 1 else []
    R(C, 'acciones', 'Acciones fallidas', 'WARN' if acc else 'OK', '%d' % len(acc), ' | '.join(a[:180] for a in acc[:5]) + (' · se limpian con «pcs resource cleanup»' if acc else ''))
    # Fencing (STONITH)
    rc, cib = correr(['cibadmin', '-Q'], 20)
    son = re.search(r'name="stonith-enabled"\s+value="(\w+)"', cib) if rc == 0 else None
    st = [x for x in arriba if x[1].startswith('stonith:')]
    st_mal = [n for n, t in fallidos if t.startswith('stonith:')] + [n for n, t, r in re.findall(r'^\s*\*?\s*(\S+)\s+\((stonith:[^)]*)\):\s*Stopped(.*)$', sec, re.M)]
    hay = bool(st or st_mal or re.search(r'class="stonith"', cib or ''))
    if son and son.group(1).lower() == 'false': R(C, 'fencing', 'Fencing (STONITH)', 'CRIT', 'deshabilitado', 'stonith-enabled=false: si un nodo se cuelga el cluster no puede recuperar los recursos con seguridad')
    elif not hay: R(C, 'fencing', 'Fencing (STONITH)', 'CRIT', 'sin dispositivo', 'No hay ningún recurso de fencing configurado')
    else: R(C, 'fencing', 'Fencing (STONITH)', 'CRIT' if st_mal else 'OK', ('%d dispositivo(s) con falla' % len(st_mal)) if st_mal else '%d dispositivo(s) arriba' % len(st),
            ', '.join(st_mal) if st_mal else ', '.join('%s (%s)' % (x[0], x[1].split(':')[-1]) for x in st))
    # Restricciones que deja un «pcs resource move/ban» y que nadie quitó
    if rc == 0:
        cli = sorted(set(re.findall(r'id="(cli-(?:ban|prefer)-[^"]+)"', cib)))
        R(C, 'restricciones', 'Restricciones temporales (move/ban)', 'WARN' if cli else 'OK', '%d' % len(cli), ', '.join(cli[:8]) + (' · se quitan con «pcs resource clear»' if cli else ''))
    # Anillos de corosync
    rc, o = correr(['corosync-cfgtool', '-s'], 10)
    if rc == 0:
        mal = re.findall(r'(FAULTY|disconnected|marked faulty)', o)
        R(C, 'anillos', 'Enlaces de corosync', 'CRIT' if mal else 'OK', '%d con falla' % len(mal) if mal else 'sin fallas', ' '.join(o.split())[:300] if mal else '')
    return True

def oracle_grid():
    C = 'Cluster'
    gh = None
    for f in ('/etc/oracle/olr.loc', '/etc/oracle/ocr.loc'):
        m = re.search(r'^crs_home=(\S+)', leer(f) or '', re.M)
        if m: gh = m.group(1); break
    if not gh:
        for l in (leer('/etc/oratab') or '').splitlines():
            if l.startswith('+ASM'): gh = l.split(':')[1]; break
    if not gh or not os.path.isdir(gh): return False
    local = re.search(r'^local_only=(\w+)', leer('/etc/oracle/ocr.loc') or '', re.M)
    if local and local.group(1).upper() == 'TRUE': return False   # Oracle Restart: un solo nodo, no es cluster
    b = gh + '/bin/'
    K('tipo', 'rac'); rc, o = correr([b + 'cemutlo', '-n'], 10); K('nombre', o.strip() if rc == 0 else '')
    rc, o = correr([b + 'crsctl', 'check', 'crs'], 30)
    if rc == 124 or not re.search(r'CRS-\d+', o):
        R(C, 'crs', 'Clusterware (CRS)', 'CRIT' if rc == 124 else 'NA', 'no responde' if rc == 124 else 'sin permiso', o.strip()[:300]); return True
    mal = [l for l in o.splitlines() if re.search(r'CRS-\d+', l) and re.search(r'not|cannot|Could not|offline', l, re.I)]
    R(C, 'crs', 'Clusterware (CRS)', 'CRIT' if mal else 'OK', 'con fallas' if mal else 'en línea', ' | '.join(l.strip() for l in (mal or o.splitlines())[:4]))
    rc, o = correr([b + 'olsnodes', '-s'], 20)
    if rc == 0:
        nod = [l.split() for l in o.splitlines() if len(l.split()) >= 2]
        ina = [n for n, e in nod if e.lower() != 'active']
        K('nodos', ' '.join(n for n, e in nod)); K('online', ' '.join(n for n, e in nod if e.lower() == 'active')); K('offline', ' '.join(ina))
        R(C, 'nodos', 'Nodos', 'CRIT' if ina else 'OK', '%d activos' % (len(nod) - len(ina)) + (', %d inactivos' % len(ina) if ina else ''), ' '.join('%s=%s' % (n, e) for n, e in nod))
    rc, o = correr([b + 'crsctl', 'stat', 'res'], 40)
    if rc == 0 and 'NAME=' in o:
        abajo = []; n = 0
        for blq in o.split('\n\n'):
            nm = re.search(r'NAME=(\S+)', blq); tg = re.search(r'TARGET=(.+)', blq); se = re.search(r'STATE=(.+)', blq)
            if not (nm and tg and se): continue
            n += 1
            ts = [x.strip() for x in tg.group(1).split(',')]; ss = [x.strip() for x in se.group(1).split(',')]
            for i, t in enumerate(ts):
                if t == 'ONLINE' and not (i < len(ss) and ss[i].startswith('ONLINE')):
                    if nm.group(1).endswith(('.gsd', '.ons.offline')): continue
                    abajo.append('%s (%s)' % (nm.group(1), ss[i] if i < len(ss) else '?'))
        R(C, 'recursos', 'Recursos', 'CRIT' if abajo else 'OK', ('%d abajo' % len(abajo)) if abajo else '%d en su estado' % n, '; '.join(abajo[:10]))
        K('visible', '1')
    return True

def vcs():
    C = 'Cluster'
    if not os.path.exists('/etc/llthosts'): return False
    K('tipo', 'vcs'); m = re.search(r'^cluster\s+(\S+)', leer('/etc/VRTSvcs/conf/config/main.cf') or '', re.M); K('nombre', m.group(1) if m else '')
    K('nodos', ' '.join(l.split()[1] for l in (leer('/etc/llthosts') or '').splitlines() if len(l.split()) > 1))
    hs = existe('hastatus') or '/opt/VRTSvcs/bin/hastatus'
    rc, o = correr([hs, '-sum'], 30)
    if rc != 0 or 'SYSTEM STATE' not in o:
        R(C, 'estado', 'Estado del cluster', 'NA', 'sin permiso', 'hastatus no se pudo leer sin root: lanza el healthcheck con sudo'); return True
    K('visible', '1')
    sis = re.findall(r'^A\s+(\S+)\s+(\S+)', o, re.M); malos = [s for s, e in sis if e != 'RUNNING']
    R(C, 'nodos', 'Nodos', 'CRIT' if malos else 'OK', '%d de %d RUNNING' % (len(sis) - len(malos), len(sis)), ' '.join('%s=%s' % x for x in sis))
    fal = re.findall(r'^B\s+(\S+)\s+(\S+)\s+\S+\s+\S+\s+(\S*FAULTED\S*)', o, re.M)
    R(C, 'recursos', 'Grupos de servicio', 'CRIT' if fal else 'OK', '%d con falla' % len(fal) if fal else 'sin fallas', ', '.join('%s en %s' % (g, s) for g, s, e in fal))
    return True

try:
    if MODO in ('todo', 'general'): generales()
    if MODO in ('todo', 'cluster'):
        hay = False
        for f in (pacemaker, oracle_grid, vcs):
            try: hay = f() or hay
            except Exception as e: R('Cluster', 'error_' + f.__name__, 'Revisión de cluster', 'NA', 'error', '%s: %s' % (f.__name__, e))
        H('cluster', '1' if hay else '0')
except Exception as e:
    import traceback
    H('error', 'falló el healthcheck: %s · %s' % (e, ' / '.join(l.strip() for l in traceback.format_exc().splitlines()[-5:-1])))
print('##FIN')
