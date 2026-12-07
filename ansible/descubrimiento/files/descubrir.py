# -*- coding: utf-8 -*-
# shikata-descubridor
# Shikata · descubridor de software (SOLO LECTURA). Viaja dentro del comando (raw, como texto en «python -c»): no se copia ni se deja nada
# en el servidor, no usa sudo y no cambia nada. Solo lee /proc, archivos de versión y ejecuta «--version» de lo que encuentra.
# Salida: líneas separadas por tabulador. H=dato del servidor, C=componente, L=puerto en escucha. Termina con ##FIN.
from __future__ import print_function
import os, re, sys, pwd, glob, subprocess, io
NULO = open(os.devnull, 'rb')   # ningún comando hijo toca la terminal de la sesión (raw usa -tt)

TAB = '\t'
def limpia(s):
    return re.sub(r'[\t\r\n]+', ' ', u(s)).strip()

try: texto = unicode
except NameError: texto = str
def u(s):
    if s is None: return ''
    if isinstance(s, bytes): return s.decode('utf-8', 'replace')
    return s if isinstance(s, texto) else texto(s)
if sys.version_info[0] < 3:
    import codecs; sys.stdout = codecs.getwriter('utf-8')(sys.stdout)

OCULTA = [(re.compile(r'((pass(word)?|passwd|pwd|secret|token|apikey|api_key|credential)[A-Za-z_.-]*[=: ]+)[^ ,;&]+', re.I), r'\1****'),
          (re.compile(r'(://[^:/@ ]+:)[^@ ]+@'), r'\1****@')]
def oculta(s):
    s = u(s)
    for rx, rep in OCULTA: s = rx.sub(rep, s)
    return s

def leer(p, n=200000):
    try:
        with io.open(p, 'r', encoding='utf-8', errors='replace') as f: return f.read(n)
    except Exception: return ''

def correr(cmd, t=15, env=None):
    try:
        e = dict(os.environ); e.update(env or {})
        p = subprocess.Popen(['timeout', str(t)] + cmd, stdin=NULO, stdout=subprocess.PIPE, stderr=subprocess.STDOUT, env=e)
        return u(p.communicate()[0])
    except Exception: return ''

def busca(rx, txt, g=1, f=0):
    m = re.search(rx, txt or '', f)
    return m.group(g) if m else ''

# ---------------------------------------------------------------- procesos (de /proc: sin partir mal los argumentos)
usuarios = {}
def usuario(uid):
    if uid not in usuarios:
        try: usuarios[uid] = pwd.getpwuid(uid).pw_name
        except Exception: usuarios[uid] = str(uid)
    return usuarios[uid]

P = {}
for d in os.listdir('/proc'):
    if not d.isdigit(): continue
    try:
        argv = [u(x) for x in open('/proc/%s/cmdline' % d, 'rb').read().split(b'\0') if x]
        if not argv: continue                       # hilos del kernel
        st = leer('/proc/%s/status' % d, 4000)
        P[int(d)] = {'pid': int(d), 'comm': leer('/proc/%s/comm' % d, 100).strip(), 'argv': argv, 'args': ' '.join(argv),
                     'ppid': int(busca(r'PPid:\s+(\d+)', st) or 0), 'user': usuario(int(busca(r'Uid:\s+(\d+)', st) or -1))}
    except Exception: pass
yo = os.getpid()
while yo in P or yo == os.getpid():                     # el descubridor y su cadena de padres (sh -c con este mismo texto, sudo, sshd…)
    q = P.pop(yo, None)
    if not q: break
    yo = q['ppid']
for k in [k for k, v in P.items() if 'SHIKATA_PY' in v['args'] or 'descubrir.sh' in v['args'] or 'shikata-descubridor' in v['args']]: P.pop(k, None)
usados = set()
def padre_comm(p): return P.get(p['ppid'], {}).get('comm', '')

# ---------------------------------------------------------------- paquetes
RPM = {}
for l in correr(['rpm', '-qa', '--qf', '%{NAME}\t%{VERSION}-%{RELEASE}\n'], 60).splitlines():
    x = l.split('\t')
    if len(x) == 2: RPM[x[0]] = x[1]
def rpm(rx):
    for k in sorted(RPM):
        if re.match(rx + '$', k): return k, RPM[k]
    return '', ''

# ---------------------------------------------------------------- salida
COMP = {}
rutas_vistas = set()
def add(cat, prod, ver='', inst='', user='', ruta='', puertos='', estado='corriendo', det=''):
    k = (cat, prod, inst, ruta)
    if k in COMP:
        c = COMP[k]
        if not c[2] and ver: c[2] = ver
        if estado == 'corriendo': c[7] = 'corriendo'
        c[9] += 1
        return
    COMP[k] = [cat, prod, ver, inst, user, ruta, puertos, estado, oculta(det)[:400], 1]
    if ruta: rutas_vistas.add(ruta.rstrip('/'))

def D(argv):
    r = {}
    for a in argv:
        if a.startswith('-D') and '=' in a:
            k, v = a[2:].split('=', 1); r[k] = v
    return r

JAVAS = {}
def java_version(b):
    if not b.startswith('/'): return ''
    if b not in JAVAS:
        o = correr([b, '-version'], 15)
        v = busca(r'version "([^"]+)"', o)
        JAVAS[b] = (v + (' (OpenJDK)' if 'OpenJDK' in o else (' (IBM)' if 'IBM J9' in o or 'OpenJ9' in o else ''))) if v else ''
    return JAVAS[b]

def jar_ver(rx, txt): return busca(rx, txt)

# ---------------------------------------------------------------- Java
def tomcat_version(home):
    t = leer(os.path.join(home, 'RELEASE-NOTES'), 4000) or leer(os.path.join(home, 'RUNNING.txt'), 4000)
    v = busca(r'Apache Tomcat Version ([\d.]+)', t) or busca(r'Tomcat ([\d.]+)', t)
    if not v:
        try:
            import zipfile
            z = zipfile.ZipFile(os.path.join(home, 'lib', 'catalina.jar'))
            v = busca(r'server\.number=([\d.]+)', u(z.read('org/apache/catalina/util/ServerInfo.properties')))
        except Exception: pass
    return v

def tomcat_puertos(base):
    x = leer(os.path.join(base, 'conf', 'server.xml'))
    x = re.sub(r'<!--.*?-->', '', x, flags=re.S)
    return ','.join(sorted(set(re.findall(r'<Connector[^>]*?\sport="(\d+)"', x)), key=int))

def was_version(root):
    for f in ('WAS.product', 'ND.product', 'BASE.product', 'EXPRESS.product'):
        v = busca(r'<version>([^<]+)</version>', leer(os.path.join(root, 'properties', 'version', f), 5000))
        if v: return v
    return ''

def bpm_producto(root):
    for f in glob.glob(os.path.join(root, 'properties', 'version', '*.product')):
        n = os.path.basename(f)
        if re.search(r'BPM|BAW|WBM|WPS', n):
            t = leer(f, 5000)
            return (busca(r'<name>([^<]+)</name>', t) or n[:-8]), busca(r'<version>([^<]+)</version>', t)
    return '', ''

CLASES = [  # clase/jar principal → (categoría, producto) · productos de terceros conocidos
    (r'com\.bmc\.|/ctm_em/|/ctm_server/|/ctm_agent/|/ctm/|controlm', 'Planificador de tareas', 'Control-M (servicios Java)'),
    (r'oracle\.sysman\.gcagent', 'Monitoreo', 'Oracle Enterprise Manager Agent'),
    (r'machineagent\.jar', 'Monitoreo', 'AppDynamics Machine Agent'),
    (r'com\.tripwire', 'Seguridad', 'Tripwire'),
    (r'com\.ibm\.websphere\.client\.applicationclient', 'Servidor de aplicaciones', 'IBM WebSphere Application Client'),
    (r'org\.eclipse\.equinox\.launcher', 'Aplicación Java', 'Aplicación Eclipse / Equinox'),
    (r'com\.eviware\.soapui', 'DevOps', 'SoapUI'),
    (r'jenkins\.war', 'DevOps', 'Jenkins'),
    (r'org\.sonar', 'DevOps', 'SonarQube'),
    (r'org\.sonatype\.nexus|nexus-main', 'DevOps', 'Sonatype Nexus'),
    (r'artifactory', 'DevOps', 'JFrog Artifactory'),
    (r'keycloak|org\.jboss\.keycloak', 'Seguridad', 'Keycloak'),
    (r'com\.infa\.|Informatica', 'Integración', 'Informatica'),
    (r'com\.iflex\.fic', 'Aplicación Java', 'Oracle Financial Services (OFSAA)'),
    (r'org\.apache\.nifi', 'Integración', 'Apache NiFi'),
    (r'org\.apache\.camel', 'Integración', 'Apache Camel'),
    (r'org\.mule|mule-', 'Integración', 'MuleSoft Mule'),
    (r'logstash', 'Monitoreo', 'Logstash'),
    (r'org\.apache\.hadoop', 'Base de datos', 'Apache Hadoop'),
    (r'org\.apache\.cassandra', 'Base de datos', 'Apache Cassandra'),
    (r'org\.apache\.solr|solr', 'Base de datos', 'Apache Solr'),
]

def java(p):
    a, s = p['argv'], p['args']; d = D(a)
    jb = a[0] if a[0].startswith('/') else ''
    jv = java_version(jb)
    det = 'Java ' + jv if jv else ''
    if 'org.apache.catalina.startup.Bootstrap' in s:
        home = d.get('catalina.home', ''); base = d.get('catalina.base', home)
        if base in ('', '.'): base = home
        add('Servidor de aplicaciones', 'Apache Tomcat', tomcat_version(home) or busca(r'tomcat-?([\d]+\.[\d.]+\d)', home + ' ' + base), os.path.basename(base.rstrip('/')), p['user'], base, tomcat_puertos(base), det=det + (' · home ' + home if home != base else ''))
        rutas_vistas.add(home.rstrip('/'))
    elif 'jboss-modules.jar' in s:
        home = d.get('jboss.home.dir', '') or busca(r'(\S+)/jboss-modules\.jar', s)
        t = leer(os.path.join(home, 'version.txt'), 500)
        prod = 'JBoss EAP' if 'JBoss' in t or 'EAP' in t else 'WildFly'
        modo = busca(r'-D\[(Standalone|Host Controller|Process Controller|Server:[^\]]+)\]', s) or 'standalone'
        if modo in ('Process Controller',): usados.add(p['pid']); return
        bd = d.get('jboss.server.base.dir', '') or os.path.join(home, 'standalone' if modo == 'Standalone' else 'domain')
        add('Servidor de aplicaciones', prod, busca(r'Version ([\w.\-]+)', t) or busca(r'([\d]+\.[\d.]+\w*)', t) or busca(r'(?:wildfly|eap)-?([\d]+\.[\d.]+\w*)', home, 1, re.I), (modo + ' · ' if modo not in ('Standalone', 'standalone') else '') + os.path.basename(bd.rstrip('/')), p['user'], bd, '', det=det)
        rutas_vistas.add(home.rstrip('/'))
    elif 'com.ibm.ws.runtime.WsServer' in s:
        root = d.get('was.install.root', ''); n = [x for x in a if not x.startswith('-')]
        inst = '/'.join(n[-2:]) if len(n) >= 3 else ''
        bp, bv = bpm_producto(root)
        prof = os.path.basename(d.get('user.install.root', '').rstrip('/'))
        add('Servidor de aplicaciones', bp or 'IBM WebSphere Application Server', bv or was_version(root), inst, p['user'], root, '', det=(det + ' · perfil ' + prof).strip(' ·') + (' · WAS ' + was_version(root) if bp else ''))
        rutas_vistas.add(root.rstrip('/'))
    elif 'ws-server.jar' in s or '/wlp/' in s:
        root = busca(r'(\S*/wlp)/', s)
        t = leer(os.path.join(root, 'lib', 'versions', 'WebSphereApplicationServer.properties'), 3000) or leer(os.path.join(root, 'lib', 'versions', 'openliberty.properties'), 3000)
        n = [x for x in a if not x.startswith('-')]
        add('Servidor de aplicaciones', 'IBM WebSphere Liberty' if 'WebSphere' in t else 'Open Liberty', busca(r'productVersion=([\d.]+)', t), n[-1] if n else '', p['user'], root, '', det=det)
        rutas_vistas.add(root.rstrip('/'))
    elif 'weblogic.Server' in s or 'weblogic.NodeManager' in s:
        wh = d.get('weblogic.home', '') or d.get('wls.home', '')
        oh = os.path.dirname(os.path.dirname(wh.rstrip('/'))) if wh else ''
        v = busca(r'name="WebLogic Server" version="([\d.]+)', leer(os.path.join(oh, 'inventory', 'registry.xml'))) or busca(r'version="(1[\d.]+)"', leer(os.path.join(oh, 'inventory', 'registry.xml')))
        add('Servidor de aplicaciones', 'Oracle WebLogic Server' if 'weblogic.Server' in s else 'Oracle WebLogic NodeManager', v, d.get('weblogic.Name', ''), p['user'], oh or wh, '', det=det)
    elif 'kafka.Kafka' in s:
        cfg = [x for x in a if x.endswith('.properties')]
        x = leer(cfg[-1]) if cfg else ''
        add('Mensajería', 'Apache Kafka' + (' (embebido en Control-M)' if 'bmc.' in s else ''), busca(r'kafka_[\d.]+-([\d.]+)\.jar', s), os.path.basename(cfg[-1]) if cfg else '', p['user'], busca(r'(\S+?)/libs/', s.replace(':', ' ')), ','.join(re.findall(r':(\d+)', busca(r'(?m)^listeners=(.*)$', x))), det=det)
    elif 'QuorumPeerMain' in s:
        add('Mensajería', 'Apache ZooKeeper', busca(r'zookeeper-([\d.]+)\.jar', s), '', p['user'], busca(r'(\S+?)/(lib|libs)/', s.replace(':', ' ')), '', det=det)
    elif 'activemq' in s.lower() and 'artemis' not in s.lower():
        home = d.get('activemq.home', '') or busca(r'(\S+?)/bin/activemq\.jar', s)
        jars = glob.glob(os.path.join(home, 'activemq-all-*.jar')) + glob.glob(os.path.join(home, 'lib', 'activemq-client-*.jar'))
        add('Mensajería', 'Apache ActiveMQ', busca(r'-([\d.]+)\.jar$', jars[0]) if jars else busca(r'activemq-?([\d]+\.[\d.]+\d)', home), os.path.basename(home.rstrip('/')), p['user'], home, '', det=det)
    elif 'artemis' in s.lower():
        add('Mensajería', 'ActiveMQ Artemis / AMQ', busca(r'artemis-[a-z-]*([\d.]+)', s), d.get('artemis.instance', ''), p['user'], d.get('artemis.home', ''), '', det=det)
    elif 'org.elasticsearch.bootstrap' in s or 'org.opensearch.bootstrap' in s:
        prod = 'OpenSearch' if 'opensearch' in s else 'Elasticsearch'
        add('Base de datos', prod, busca(r'(?:elasticsearch|opensearch)-([\d.]+)\.jar', s), '', p['user'], d.get('es.path.home', '') or d.get('opensearch.path.home', ''), '9200,9300', det=det)
    else:
        for rx, cat, prod in CLASES:
            if re.search(rx, s):
                jar = busca(r'-jar\s+(\S+)', s); mc = re.findall(r'(?:^|\s)([a-zA-Z_][\w$]*(?:\.[\w$]+){2,})(?:\s|$)', s)
                add(cat, prod, busca(r'/([\d]+\.[\d.]+)/', s), p['user'], p['user'], '', '', det=(det + ' · ' + (os.path.basename(jar) if jar else (mc[-1] if mc else ''))).strip(' ·')); break
        else:
            m = re.findall(r'(?:^|\s)([a-zA-Z_][\w$]*(?:\.[\w$]+){2,})(?:\s|$)', s)
            jar = busca(r'-jar\s+(\S+)', s)
            inst = os.path.basename(jar) if jar else (m[-1] if m else '')
            agentes = sorted(set(os.path.basename(x).split('.jar')[0] for x in re.findall(r'-javaagent:(\S+?\.jar)', s)))
            add('Aplicación Java', 'Aplicación Java' + (' (jar)' if jar else ''), '', inst, p['user'], os.path.dirname(jar) if jar.startswith('/') else '', '',
                det=(det + (' · agentes ' + ', '.join(agentes) if agentes else '')).strip(' ·'))
    if jb: RUNTIMES.setdefault(jb, set()).add(p['user'])
    usados.add(p['pid'])

RUNTIMES = {}
for p in list(P.values()):
    if p['comm'] == 'java' or p['argv'][0].endswith('/java'): java(p)

# ---------------------------------------------------------------- SAP
def sapcontrol(nr, fn):
    sc = '/usr/sap/hostctrl/exe/sapcontrol'
    return correr([sc, '-nr', nr, '-function', fn], 15) if os.path.exists(sc) else ''

SAPTIPO = {'DVEBMGS': 'SAP NetWeaver AS ABAP (central)', 'D': 'SAP NetWeaver AS ABAP', 'J': 'SAP NetWeaver AS Java', 'ASCS': 'SAP ABAP Central Services (ASCS)',
           'SCS': 'SAP Java Central Services (SCS)', 'ERS': 'SAP Enqueue Replication (ERS)', 'W': 'SAP Web Dispatcher', 'G': 'SAP Gateway', 'SMDA': 'SAP Diagnostics Agent',
           'TRX': 'SAP TREX', 'HDB': 'SAP HANA'}
SAPPTOS = {'DVEBMGS': '32{n},33{n},5{n}13', 'D': '32{n},33{n},5{n}13', 'J': '5{n}00,5{n}04,5{n}13', 'ASCS': '36{n},5{n}13', 'SCS': '39{n},5{n}13', 'ERS': '5{n}13',
           'W': '5{n}13', 'G': '33{n},5{n}13', 'SMDA': '5{n}13', 'HDB': '3{n}13,3{n}15,5{n}13'}
SAPINST = {}
if os.path.isdir('/usr/sap'):
    try: sids = os.listdir('/usr/sap')
    except Exception: sids = []
    for sid in sids:
        if not re.match(r'^[A-Z][A-Z0-9]{2}$', sid) or sid in ('SYS', 'TMP'): continue
        try: SAPINST.setdefault(sid, set()).update(os.listdir('/usr/sap/' + sid))
        except Exception: SAPINST.setdefault(sid, set())
txt_sap = leer('/usr/sap/sapservices', 50000) + '\n' + '\n'.join(p['args'] for p in P.values() if 'pf=' in p['args'])
for sid, di in re.findall(r'pf=/usr/sap/([A-Z][A-Z0-9]{2})/SYS/profile/[A-Z][A-Z0-9]{2}_([A-Z]+\d\d)_', txt_sap):
    SAPINST.setdefault(sid, set()).add(di)
if SAPINST:
    for sid in sorted(SAPINST):
        perfil = leer('/usr/sap/%s/SYS/profile/DEFAULT.PFL' % sid, 30000)
        bd = busca(r'(?m)^\s*dbms/type\s*=\s*(\w+)', perfil) or busca(r'(?m)^\s*j2ee/dbtype\s*=\s*(\w+)', perfil)
        dirs = sorted(SAPINST[sid])
        for di in dirs:
            m = re.match(r'^(DVEBMGS|D|J|ASCS|SCS|ERS|W|G|SMDA|TRX|HDB)(\d\d)$', di)
            if not m: continue
            tipo, nr = m.groups()
            if tipo == 'HDB': continue                  # HANA se reporta aparte
            marca = '%s_%s' % (sid, di)
            proc = [p for p in P.values() if ('/usr/sap/%s/' % sid in p['args'] and di in p['args']) or marca in p['args'] or (p['comm'].endswith('.sap' + marca))]
            corre = [p for p in proc if p['comm'] != 'sapstartsrv']
            for p in proc: usados.add(p['pid'])
            vi = sapcontrol(nr, 'GetVersionInfo') if proc else ''
            kr = busca(r'(?:^|,)\s*(\d{3,4}),\s*patch (\d+)', vi, 1, re.M); kp = busca(r'(?:^|,)\s*\d{3,4},\s*patch (\d+)', vi, 1, re.M)
            add('SAP', SAPTIPO[tipo], ('kernel %s PL%s' % (kr, kp)) if kr else '', '%s %s' % (sid, di), sid.lower() + 'adm', '/usr/sap/%s/%s' % (sid, di),
                SAPPTOS.get(tipo, '').replace('{n}', nr), 'corriendo' if corre else ('detenido (sapstartsrv arriba)' if proc else 'detenido'), det=('BD ' + bd) if bd else '')

if os.path.exists('/usr/sap/hostctrl/exe/saphostexec'):
    o = correr(['/usr/sap/hostctrl/exe/saphostexec', '-version'], 15)
    v = ('%s PL%s' % (busca(r'kernel release\s+(\d+)', o), busca(r'patch number\s+(\d+)', o))) if busca(r'kernel release\s+(\d+)', o) else rpm('saphostagent')[1]
    hp = [p for p in P.values() if p['comm'] in ('saphostexec', 'sapstartsrv') and '/hostctrl/' in p['args']]
    for p in hp: usados.add(p['pid'])
    add('SAP', 'SAP Host Agent', v, '', 'sapadm', '/usr/sap/hostctrl', '1128,1129', 'corriendo' if hp else 'detenido')
for p in P.values():
    if p['comm'] in ('saposcol', 'sapstartsrv', 'gwrd', 'icman', 'jstart', 'sapstart', 'jcontrol', 'jlaunch') or p['comm'].startswith(('igs', 'gw.sap', 'ig.sap', 'icm.sap', 'jc.sap', 'ms.sap', 'en.sap', 'er.sap', 'dw.sap', 'enq.sap', 'enqr.sap', 'wd.sap', 'sapwebdisp')): usados.add(p['pid'])
    if p['comm'] in ('saprouter',): add('SAP', 'SAP Router', '', '', p['user'], os.path.dirname(p['argv'][0]), '3299'); usados.add(p['pid'])

# HANA
for p in P.values():
    if p['comm'] == 'hdbindexserver' or (p['comm'] == 'hdbnameserver' and not any(q['comm'] == 'hdbindexserver' and q['user'] == p['user'] for q in P.values())):
        sid = p['user'][:3].upper()
        man = leer('/hana/shared/%s/exe/linuxx86_64/hdb/manifest' % sid, 3000)
        nr = busca(r'HDB(\d\d)', ' '.join(glob.glob('/usr/sap/%s/HDB??' % sid)))
        add('Base de datos', 'SAP HANA', busca(r'fullversion:\s*(\S+)', man), sid + (' HDB' + nr if nr else ''), p['user'], '/hana/shared/' + sid, ('3%s13,3%s15' % (nr, nr)) if nr else '')
for p in P.values():
    if p['comm'].startswith('hdb') or p['comm'] in ('sapstartsrv',): usados.add(p['pid'])

# ---------------------------------------------------------------- Bases de datos
oratab = {}
for l in leer('/etc/oratab', 20000).splitlines():
    x = l.strip().split(':')
    if len(x) >= 2 and x[0] and not x[0].startswith('#'): oratab[x[0]] = x[1]
def ora_version(oh):
    if not oh: return ''
    o = correr([os.path.join(oh, 'bin', 'oraversion'), '-compositeVersion'], 10, {'ORACLE_HOME': oh})
    return busca(r'^(\d+\.[\d.]+)\s*$', o.strip(), 1, re.M) or busca(r'/product/(\d+[\d.]*)', oh)
ora_corren = set()
for p in P.values():
    c = p['comm']
    if c.startswith('ora_pmon_') or c.startswith('asm_pmon_'):
        sid = c[9:]; ol = dict((k.lower(), v) for k, v in oratab.items())
        homes = sorted(set(v for k, v in oratab.items() if not k.startswith('+')))
        oh = ol.get(sid.lower(), '') or ol.get(sid.lower().rstrip('0123456789'), '') or (homes[0] if len(homes) == 1 and not c.startswith('asm') else '')
        if c.startswith('asm'): oh = ol.get('+asm', '') or ol.get(sid.lower(), '')
        add('Base de datos', 'Oracle ASM' if c.startswith('asm') else 'Oracle Database', ora_version(oh), sid, p['user'], oh)
        ora_corren.add(sid.lower())
    if c.startswith(('ora_', 'asm_', 'apx_', 'mdb_', 'oracle_', 'oracle+')) or c in ('oracle', 'init.ohasd', 'odl_rotatelogs', 'sqlplus', 'rman', 'emagent', 'perl') or c.endswith('.bin') and '/grid' in p['args']: usados.add(p['pid'])
for sid, oh in oratab.items():
    if sid.lower() not in ora_corren and not sid.startswith('+') and sid != '*': add('Base de datos', 'Oracle Database', ora_version(oh), sid, '', oh, estado='detenido', det='en /etc/oratab')
for p in P.values():
    if p['comm'] == 'tnslsnr':
        oh = os.path.dirname(os.path.dirname(p['argv'][0])) if p['argv'][0].startswith('/') else ''
        nombre = p['argv'][1] if len(p['argv']) > 1 else 'LISTENER'
        lo = leer(os.path.join(oh, 'network', 'admin', 'listener.ora'), 30000)
        add('Base de datos', 'Oracle Listener', ora_version(oh), nombre, p['user'], oh, ','.join(sorted(set(re.findall(r'PORT\s*=\s*(\d+)', lo, re.I)))))
        usados.add(p['pid'])
    if p['comm'] == 'ohasd.bin':
        gh = os.path.dirname(os.path.dirname(p['argv'][0])) if p['argv'][0].startswith('/') else ''
        add('Cluster', 'Oracle Grid Infrastructure', ora_version(gh), '', p['user'], gh); usados.add(p['pid'])
    if re.search(r'oracle.*(\.bin|agent)$|^(ocssd|crsd|evmd|gipcd|gpnpd|mdnsd|octssd|osysmond|ologgerd|cssdagent|cssdmonitor|diskmon)', p['comm']) or 'tfa' in p['args'].lower() and 'oracle' in p['args'].lower(): usados.add(p['pid'])

# Db2
db2inst = {}
for l in correr(['/usr/local/bin/db2ls', '-c'], 20).splitlines():
    x = l.split(':')
    if len(x) > 2 and x[0].startswith('/'): db2inst[x[0]] = x[1]
db2_corren = set()
for p in P.values():
    if p['comm'] == 'db2sysc' and p['user'] not in db2_corren:
        inst = p['user']; db2_corren.add(inst)
        try: home = pwd.getpwnam(inst).pw_dir
        except Exception: home = ''
        ruta = os.path.dirname(os.path.realpath(os.path.join(home, 'sqllib', 'bin'))) if home else ''
        ver = db2inst.get(ruta, '') or busca(r'V(\d+\.\d+)', ruta)
        svc = leer('/etc/services', 400000)
        ptos = sorted(set(re.findall(r'(?mi)^(?:db2c_%s|DB2_%s)\s+(\d+)/tcp' % (re.escape(inst), re.escape(inst)), svc)))
        add('Base de datos', 'IBM Db2', ver, inst, inst, ruta, ','.join(ptos))
for p in P.values():
    if p['comm'].startswith('db2') or p['comm'] in ('db2fmcd', 'db2fmd'): usados.add(p['pid'])
for ruta, ver in db2inst.items():
    if ruta not in rutas_vistas: add('Base de datos', 'IBM Db2 (instalación)', ver, '', '', ruta, estado='instalado', det='sin instancia corriendo de esta ruta' if not db2_corren else '')

def maestro(p, nombres): return p['comm'] in nombres and padre_comm(p) not in nombres
for p in P.values():
    c, a, s = p['comm'], p['argv'], p['args']
    b = a[0] if a[0].startswith('/') else ''
    if maestro(p, ('postgres', 'postmaster')):
        o = correr([b or 'postgres', '--version'], 10)
        dd = a[a.index('-D') + 1] if '-D' in a and a.index('-D') + 1 < len(a) else busca(r'-D\s*(\S+)', s)
        pt = a[a.index('-p') + 1] if '-p' in a and a.index('-p') + 1 < len(a) else ''
        add('Base de datos', 'EDB Postgres' if 'edb' in s.lower() else 'PostgreSQL', busca(r'(\d+[\d.]*)', o), dd, p['user'], os.path.dirname(os.path.dirname(b)) if b else '', pt or '5432?')
    elif maestro(p, ('mysqld', 'mariadbd', 'mysqld_safe')) and c != 'mysqld_safe':
        o = correr([b or c, '--version'], 10)
        add('Base de datos', 'MariaDB' if 'MariaDB' in o else 'MySQL', busca(r'Ver\s+([\d.]+)', o), busca(r'--datadir=(\S+)', s), p['user'], '', busca(r'--port=(\d+)', s) or '3306?')
    elif c in ('mongod', 'mongos'):
        add('Base de datos', 'MongoDB', busca(r'v(\d+\.[\d.]+)', correr([b or c, '--version'], 10)), busca(r'--dbpath[= ](\S+)', s), p['user'], '', busca(r'--port[= ](\d+)', s) or '27017?')
    elif c == 'redis-server':
        add('Base de datos', 'Redis', busca(r'v=([\d.]+)', correr([b or 'redis-server', '-v'], 10)), busca(r':(\d+)', s), p['user'], '', busca(r':(\d+)', s))
    elif c == 'sqlservr':
        add('Base de datos', 'Microsoft SQL Server', rpm('mssql-server')[1], '', p['user'], '/opt/mssql', '1433?')
    elif c in ('dataserver',):
        add('Base de datos', 'SAP ASE (Sybase)', busca(r'ASE(\d+_\d+)', s), busca(r'-s(\S+)', s), p['user'], '')
    else: continue
    usados.add(p['pid'])
for p in P.values():
    if p['comm'] in ('postgres', 'postmaster', 'mysqld', 'mariadbd', 'mysqld_safe', 'redis-server', 'mongod'): usados.add(p['pid'])

# ---------------------------------------------------------------- Web, mensajería, integración, planificadores
EMUSERS = set(p['user'] for p in P.values() if '/ctm_em/' in p['args'])
for p in P.values():
    c, a, s = p['comm'], p['argv'], p['args']
    b = a[0] if a[0].startswith('/') else ''
    if maestro(p, ('httpd', 'apache2')):
        o = correr([b or '/usr/sbin/httpd', '-v'], 10)
        ihs = 'HTTPServer' in s or 'IBM_HTTP' in o
        conf = a[a.index('-f') + 1] if '-f' in a and a.index('-f') + 1 < len(a) else ('/etc/httpd/conf/httpd.conf' if not ihs else os.path.join(os.path.dirname(os.path.dirname(b)), 'conf', 'httpd.conf'))
        txt = leer(conf) + ''.join(leer(f) for f in glob.glob('/etc/httpd/conf.d/*.conf') if not ihs)
        ptos = sorted(set(re.findall(r'(?mi)^\s*Listen\s+(?:[\d.:\[\]]+:)?(\d+)', txt)), key=int)
        raiz = os.path.dirname(os.path.dirname(b)) if b else ''
        vih = busca(r'([\d]+\.[\d.]+)', leer(os.path.join(raiz, 'version.signature'), 300)) if ihs else ''
        add('Servidor web', 'IBM HTTP Server' if ihs else 'Apache HTTP Server', vih or busca(r'Server version:\s*\S+?/([\d.]+)', o), os.path.basename(os.path.dirname(os.path.dirname(conf))) if ihs else '', p['user'], conf, ','.join(ptos))
    elif c == 'nginx' and 'master process' in s:
        nb = busca(r'master process (\S+)', s) or '/usr/sbin/nginx'
        add('Servidor web', 'Nginx', busca(r'nginx/([\d.]+)', correr([nb, '-v'], 10)), busca(r'-c (\S+)', s), p['user'], nb)
    elif maestro(p, ('haproxy',)):
        add('Servidor web', 'HAProxy', busca(r'version ([\d.]+)', correr([b or 'haproxy', '-v'], 10)), '', p['user'], '')
    elif c.startswith('php-fpm') and 'master' in s:
        add('Servidor web', 'PHP-FPM', rpm('php-fpm')[1] or rpm(r'php\d*-php-fpm')[1], busca(r'\((\S+)\)', s), p['user'], '')
    elif c in ('node', 'nodejs') or (c.startswith('PM2') and 'God Daemon' in s):
        sc = next((x for x in a[1:] if not x.startswith('-')), '')
        add('Aplicación Node.js', 'PM2' if c.startswith('PM2') else 'Node.js', busca(r'v([\d.]+)', correr([b or 'node', '-v'], 10)) if c != 'PM2' else '', os.path.basename(sc), p['user'], os.path.dirname(sc) if sc.startswith('/') else '')
    elif c in ('gunicorn', 'uwsgi', 'uvicorn') or re.search(r'python[\d.]*\s.*\b(gunicorn|uwsgi|uvicorn)\b', s):
        add('Aplicación Python', busca(r'\b(gunicorn|uwsgi|uvicorn)\b', s), '', busca(r'(\S+:\S*app\S*)', s), p['user'], '')
    elif c == 'amqzxma0':
        add('Mensajería', 'IBM MQ', busca(r'Version:\s*([\d.]+)', correr(['/opt/mqm/bin/dspmqver', '-f', '2'], 10)), busca(r'-m\s*(\S+)', s), p['user'], '/opt/mqm')
    elif c in ('bipservice', 'bipbroker') or 'IntegrationServer' == c:
        add('Integración', 'IBM App Connect / IIB', busca(r'/(?:ace|iib)-([\d.]+)', s), a[1] if len(a) > 1 else '', p['user'], busca(r'(\S*/(?:ace|iib)-[\d.]+)', s))
    elif c == 'beam.smp' and 'rabbit' in s:
        add('Mensajería', 'RabbitMQ', rpm('rabbitmq-server')[1], busca(r'-sname (\S+)', s), p['user'], '', '5672,15672')
    elif re.match(r'^(p_ctm\w*|ctmag|ctmsrv|ctm\w*)$', c) or (re.match(r'^em\w+$', c) and p['user'] in EMUSERS) or '/ctm_agent/' in s or '/ctm/' in s or '/ctm_em/' in s:
        try: home = pwd.getpwnam(p['user']).pw_dir
        except Exception: home = ''
        if '/ctm_em/' in s or (re.match(r'^em\w*$', c) and p['user'] in EMUSERS):
            add('Planificador de tareas', 'Control-M/Enterprise Manager', '', p['user'], p['user'], os.path.join(home, 'ctm_em')); usados.add(p['pid']); continue
        es_srv = re.match(r'^(p_ctmce|p_ctmsu|p_ctmtr|p_ctmwd|p_ctmls|p_ctmns|p_ctmcs|p_ctmrt|p_ctmsl|ctmsrv)$', c) or '/ctm_server/' in s
        v = busca(r'(\d+\.\d+\.\d+[\.\d]*)', leer(os.path.join(home, 'installed-versions.txt'), 20000)[-3000:]) if home else ''
        add('Planificador de tareas', 'Control-M/Server' if es_srv else 'Control-M/Agent', v, p['user'], p['user'], home)
    elif p['user'] == 'redwood' or 'redwood' in s.lower():
        add('Planificador de tareas', 'Redwood Platform Agent', '', '', p['user'], '')
    elif c in ('pmserver', 'pmrepagent', 'infa_shared') or 'Informatica' in s:
        add('Integración', 'Informatica', busca(r'Informatica/([\d.]+)', s), '', p['user'], busca(r'(\S*/Informatica/[\d.]+)', s))
    elif c in ('sterling', 'cdpmgr', 'ndmcmgr') or 'Connect:Direct' in s:
        add('Integración', 'IBM Sterling Connect:Direct', '', '', p['user'], '')
    else: continue
    usados.add(p['pid'])
for p in P.values():
    if p['comm'] in ('httpd', 'apache2', 'nginx', 'haproxy', 'rotatelogs') or p['comm'].startswith(('php-fpm', 'p_ctm', 'ctm')) or p['comm'] == 'node': usados.add(p['pid'])

# ---------------------------------------------------------------- agentes y servicios de plataforma (paquete y/o proceso)
AGENTES = [
    ('Monitoreo', 'Zabbix Agent', r'zabbix-agent2?', r'^zabbix_agent'),
    ('Monitoreo', 'Datadog Agent', r'datadog-agent', r'^(agent|trace-agent|process-agent|system-probe|security-agent|dd-procmgrd)$', 'dd-agent|root', r'/opt/datadog'),
    ('Monitoreo', 'Splunk Universal Forwarder', r'splunkforwarder', r'^splunkd$'),
    ('Monitoreo', 'IBM Tivoli Monitoring (ITM)', None, r'^k\w\wagent$|^kcawd$'),
    ('Monitoreo', 'Nagios NRPE', r'nrpe', r'^nrpe$'),
    ('Monitoreo', 'Performance Co-Pilot (PCP)', None, r'^pmcd$'),
    ('Monitoreo', 'New Relic Infrastructure', r'newrelic-infra', r'^newrelic-infra'),
    ('Monitoreo', 'Foglight Agent', None, r'foglight|^fglam'),
    ('Monitoreo', 'nmon', r'nmon', r'^nmon$'),
    ('Monitoreo', 'Cloudamize Agent', None, r'cloudamiz'),
    ('Monitoreo', 'Oracle Trace File Analyzer', None, r'^tfa|tfactl'),
    ('Monitoreo', 'Prometheus node_exporter', r'.*node.exporter', r'^node_exporter$'),
    ('Gestión', 'HCL BigFix Agent', r'BESAgent', r'^BESClient$'),
    ('Gestión', 'Red Hat Satellite / Capsule', r'foreman-proxy|pulpcore.*', r'^pulpcore|smart-proxy|foreman'),
    ('Gestión', 'Google Cloud guest agent', r'google-guest-agent', r'^google_guest_ag'),
    ('Seguridad', 'Qualys Cloud Agent', r'qualys-cloud-agent', r'^qualys'),
    ('Seguridad', 'Palo Alto Cortex XDR', r'cortex-agent|traps.*', r'^(pmd|lted|clad|dypdng|pyxd|sandboxd)$'),
    ('Seguridad', 'Trellix / McAfee Endpoint Security', r'McAfeeESP|McAfeeTP|MFEcma', r'^(mfeespd|mfetpd|masvc|macmnsvc|macompatsvc)$'),
    ('Seguridad', 'Trellix Application Control', r'solidcoreS3', r'^scsrvc$'),
    ('Seguridad', 'Tripwire', r'axon-agent|tw-eg-service|TWeagent', r'^(twfim|twexec|twloader|tw-ebpf-loader|twdaemon|twagent)$'),
    ('Seguridad', 'CyberArk EPM', r'cyberark-epm', r'cyberark|^epm'),
    ('Seguridad', 'Trend Micro Deep Security', r'ds_agent', r'^ds_'),
    ('Seguridad', 'CrowdStrike Falcon', r'falcon-sensor', r'^falcon'),
    ('Seguridad', 'Tenable Nessus Agent', r'NessusAgent', r'^nessus'),
    ('Seguridad', 'Rapid7 Scan Assistant', r'R7ScanAssistant', r'R7|rapid7'),
    ('Seguridad', 'Imperva Agent', r'ragent', r'^r(a)?agent|^raserv'),
    ('Seguridad', 'IBM Guardium S-TAP', None, r'^guard_'),
    ('Seguridad', 'Entrust nShield (HSM)', None, r'^(hardserver|ncsnmpd|nfast)'),
    ('Respaldo', 'Veeam Agent', r'veeam', r'^veeam'),
    ('Respaldo', 'IBM Storage Protect (TSM)', r'TIVsm-BA', r'^dsm(cad|c|sched)$'),
    ('Contenedores y virtualización', 'Docker', r'docker-ce|docker', r'^dockerd$'),
    ('Contenedores y virtualización', 'containerd', r'containerd\.io', r'^containerd$'),
    ('Contenedores y virtualización', 'Podman (contenedores corriendo)', None, r'^conmon$'),
    ('Contenedores y virtualización', 'K3s', r'k3s.*', r'^k3s'),
    ('Contenedores y virtualización', 'Kubernetes (kubelet)', r'kubelet', r'^kubelet$'),
    ('Contenedores y virtualización', 'libvirt / KVM', None, r'^libvirtd$'),
    ('Cluster', 'Pacemaker / Corosync', r'pacemaker', r'^(pacemakerd|corosync)$'),
    ('DevOps', 'GitLab', r'gitlab-[ce]e', r'gitlab|^puma', None, r'/opt/gitlab/'),
    ('Servicio de archivos', 'Samba', r'samba', r'^smbd$'),
    ('Servicio de archivos', 'vsftpd', r'vsftpd', r'^vsftpd$'),
    ('Servicio de archivos', 'ProFTPD', r'proftpd', r'^proftpd$'),
    ('Correo', 'Postfix (relay)', None, None),
]
for t in AGENTES:
    cat, prod, rrx, prx = t[:4]
    if prx is None: continue
    pk, pv = rpm(rrx) if rrx else ('', '')
    urx = t[4] if len(t) > 4 else None; arx = t[5] if len(t) > 5 else None
    ps = [p for p in P.values() if (re.search(prx, p['comm']) and (not urx or re.match(urx, p['user']))) or (arx and re.search(arx, p['argv'][0]))]
    for p in ps: usados.add(p['pid'])
    if ps or pk:
        add(cat, prod, pv, '', ps[0]['user'] if ps else '', '', '', 'corriendo' if ps else 'instalado', det=('paquete ' + pk) if pk else '')

# NFS (los nfsd son hilos del kernel: se pregunta a systemd)
if correr(['systemctl', 'is-active', 'nfs-server'], 10).strip() == 'active':
    ex = [l.split()[0] for f in ['/etc/exports'] + glob.glob('/etc/exports.d/*.exports') for l in leer(f, 50000).splitlines() if l.strip() and not l.strip().startswith('#')]
    if ex: add('Servicio de archivos', 'Servidor NFS', rpm('nfs-utils')[1], '', 'root', '/etc/exports', '2049', det=('%d exportaciones: %s' % (len(ex), ', '.join(ex[:8]))) if ex else 'sin /etc/exports (¿solo por systemd?)')

# ---------------------------------------------------------------- instalado pero no corriendo (búsqueda acotada)
vistos = 0
RED = [l.split()[1] for l in leer('/proc/mounts', 200000).splitlines() if len(l.split()) > 2 and re.match(r'(nfs|cifs|smb|fuse|glusterfs|gfs2|ocfs2|autofs)', l.split()[2])]
def explora(raiz, prof):
    global vistos
    if prof < 0 or vistos > 20000: return
    if raiz.rstrip('/') in RED: return
    try: hijos = os.listdir(raiz)
    except Exception: return
    for h in hijos:
        r = os.path.join(raiz, h); vistos += 1
        if not os.path.isdir(r) or os.path.islink(r): continue
        rr = r.rstrip('/')
        if rr in rutas_vistas or rr in RED: continue
        if os.path.exists(os.path.join(r, 'lib', 'catalina.jar')):
            add('Servidor de aplicaciones', 'Apache Tomcat', tomcat_version(r), h, '', r, tomcat_puertos(r), 'instalado'); continue
        if os.path.exists(os.path.join(r, 'jboss-modules.jar')):
            t = leer(os.path.join(r, 'version.txt'), 300)
            add('Servidor de aplicaciones', 'JBoss EAP' if 'JBoss' in t else 'WildFly', busca(r'([\d]+\.[\d.]+\w*)', t), h, '', r, '', 'instalado'); continue
        if os.path.exists(os.path.join(r, 'properties', 'version', 'WAS.product')):
            bp, bv = bpm_producto(r)
            add('Servidor de aplicaciones', bp or 'IBM WebSphere Application Server', bv or was_version(r), '', '', r, '', 'instalado'); continue
        if h == 'wlp' and os.path.isdir(os.path.join(r, 'lib', 'versions')):
            add('Servidor de aplicaciones', 'IBM WebSphere Liberty', '', '', '', r, '', 'instalado'); continue
        if os.path.exists(os.path.join(r, 'bin', 'kafka-server-start.sh')):
            add('Mensajería', 'Apache Kafka' + (' (embebido en Control-M)' if 'bmc.' in s else ''), busca(r'kafka_[\d.]+-([\d.]+)', h), h, '', r, '', 'instalado'); continue
        if os.path.exists(os.path.join(r, 'bin', 'activemq')) and os.path.isdir(os.path.join(r, 'lib')):
            add('Mensajería', 'Apache ActiveMQ', busca(r'([\d]+\.[\d.]+)', h), h, '', r, '', 'instalado'); continue
        if os.path.exists(os.path.join(r, 'wlserver')):
            add('Servidor de aplicaciones', 'Oracle WebLogic Server', '', '', '', r, '', 'instalado'); continue
        if h in ('proc', 'sys', 'dev', 'lost+found', 'node_modules', '.cache', 'log', 'logs', 'tmp', 'sapdata1', 'sapdata2', 'sapdata3', 'sapdata4', 'data', 'backup'): continue
        explora(r, prof - 1)
for raiz, prof in (('/opt', 3), ('/u01', 3), ('/app', 3), ('/apps', 3), ('/aplicaciones', 3), ('/usr/local', 2), ('/srv', 2), ('/middleware', 3), ('/IBM', 3), ('/usr/IBM', 3), ('/data', 1), ('/home', 2)):
    if os.path.isdir(raiz): explora(raiz, prof)
for pk, prod, cat in (('httpd', 'Apache HTTP Server', 'Servidor web'), ('nginx', 'Nginx', 'Servidor web'), ('tomcat', 'Apache Tomcat', 'Servidor de aplicaciones'),
                      ('postgresql-server', 'PostgreSQL', 'Base de datos'), ('mariadb-server', 'MariaDB', 'Base de datos'), ('mysql-server', 'MySQL', 'Base de datos'),
                      ('haproxy', 'HAProxy', 'Servidor web'), ('redis', 'Redis', 'Base de datos')):
    n, v = rpm(pk + r'(\d+)?')
    if n and not any(k[0] == cat and k[1] == prod for k in COMP): add(cat, prod, v, '', '', '', '', 'instalado', det='paquete ' + n + ' sin proceso')

# Java instalados (runtimes que usan los procesos)
for jb, us in sorted(RUNTIMES.items()):
    add('Runtime', 'Java', java_version(jb), '', ','.join(sorted(us))[:120], jb)

# ---------------------------------------------------------------- todo lo demás que corre (para que no se escape nada)
BASE = set('''systemd systemd-journal systemd-logind systemd-udevd systemd-machine systemd-userdbd systemd-resolve systemd-hostnam systemd-timedat systemd-localed systemd-oomd
dbus-daemon dbus-broker dbus-broker-lau sshd sshd-session bash sh ksh csh zsh sudo su login agetty crond atd anacron auditd audispd sedispatch rsyslogd chronyd ntpd tuned irqbalance polkitd
pkla-check-auth NetworkManager nm-dispatcher dhclient firewalld gssproxy sssd sssd_be sssd_nss sssd_pam sssd_pac sssd_ssh sssd_kcm sssd_autofs sssd_sudo sssd_ifp vmtoolsd VGAuthService
lsmd smartd rngd mcelog abrtd abrt-dump-journ abrt-watch-log abrt-dbg ModemManager accounts-daemon rtkit-daemon upowerd udisksd gdm gdm-session-wor gdm-wayland-ses gdm-x-session wpa_supplicant
packagekitd master pickup qmgr tlsmgr anvil showq cleanup trivial-rewrite smtpd rpcbind rpc.statd rpc.gssd rpc.idmapd rpc.mountd nfsdcld NFSv4 watchdog avahi-daemon alsactl ksmtuned
atop sleep gnome-shell pulseaudio Xorg X Xwayland colord fwupd boltd dnsmasq usbguard-daemon kdumpctl lvmetad dmeventd multipathd iscsid oddjobd certmonger timeout rhsmcertd rhsmd rhsm-service
goa-daemon goa-identity-se ibus-daemon ibus-dconf ibus-x11 ibus-portal ibus-engine-sim dconf-service gnome-keyring-d mission-control uuidd mdadm nscd rhnsd cupsd geoclue setroubleshootd
(sd-pam) pmpause pmie pmdaroot pmdaproc pmdaxfs pmdalinux pmdadm pmdakvm pmlogger pmproxy pmdaxfs ps awk sed grep cut sort cat tail less vi vim top htop python python3 platform-python perl
nslookup ping passwd tee xargs find nohup screen tmux script ssh scp sftp-server systemd-inhibit at-spi-bus-laun at-spi2-registr gvfsd xdg-permission- tracker-miner-f evolution-sourc
pipewire wireplumber gsd-housekeepin gnome-session-b vmware-vmblock- vmhgfs-fuse cpuid wscanhw piud tesvc dcservice dcondemand system-probe-li fapolicyd blkmapd mount.nfs automount
lvmpolld lvmlockd sanlock wdmd scsi_eh nfsd lockd gdm-smartcard update-notifier fprintd cockpit-ws cockpit-bridge systemd-coredum switcheroo-cont power-profiles- low-memory-moni
smartd thermald iprinit iprupdate iprdump kthreadd udisksd snmpd tcsd pcscd
abrt-applet dbus-launch gconfd-2 nautilus-deskto nautilus rhsm-icon ssh-agent gpg-agent dbus-run-sessio tmux: server tmux tail less gnome-terminal- mate-session caja marco
runsv runsvdir runuser installer'''.split())
otros = {}
for p in P.values():
    if p['pid'] in usados or p['pid'] == os.getpid() or p['comm'] in BASE or p['comm'].startswith(('gsd-', 'kworker', 'gvfs', 'evolution', 'tracker', 'xdg-', 'gnome-', 'ibus-', 'at-spi', 'tmux')): continue
    if padre_comm(p) == p['comm']: continue
    if any(q['ppid'] == p['pid'] and q['pid'] in usados for q in P.values()): continue      # envoltorio de algo ya identificado (startup.sh, runuser…)
    k = (p['user'], p['comm'])
    if k not in otros: otros[k] = p
for (us, cm), p in sorted(otros.items()):
    add('Sin clasificar', cm, '', '', us, os.path.dirname(p['argv'][0]) if p['argv'][0].startswith('/') else '', '', det=' '.join(p['argv'])[:300])

# ---------------------------------------------------------------- servidor y puertos
os_rel = leer('/etc/os-release', 3000)
print('H' + TAB + 'so' + TAB + limpia(busca(r'PRETTY_NAME="?([^"\n]+)', os_rel) or leer('/etc/redhat-release', 200)))
print('H' + TAB + 'kernel' + TAB + limpia(os.uname()[2]))
print('H' + TAB + 'python' + TAB + limpia(sys.version.split()[0]))
print('H' + TAB + 'procesos' + TAB + str(len(P)))
for l in correr(['ss', '-H', '-tln'], 10).splitlines():
    x = l.split()
    if len(x) >= 4: print('L' + TAB + 'tcp' + TAB + x[3].rsplit(':', 1)[-1] + TAB + limpia(x[3].rsplit(':', 1)[0]))
for c in sorted(COMP.values(), key=lambda c: (c[0], c[1], c[3])):
    print('C' + TAB + TAB.join(limpia(x) for x in c))
print('##FIN')
