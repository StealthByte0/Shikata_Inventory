#!/usr/bin/env python3
"""
Barrido de VMs de un vCenter para Shikata (solo lectura, solo librería estándar).

Entrada (stdin, JSON):
  {"host": "vcenter.ejemplo", "puerto": 443, "usuario": "...", "password": "...", "verificar_tls": false,
   "bastion": null | {"modo": "alias", "alias": "jump"}
                   | {"modo": "manual", "host": "...", "puerto": 22, "usuario": "...", "auth": "llave"|"password",
                      "password": "...", "llave_path": "/ruta", "passphrase": "..."},
   "known_hosts": "/ruta/known_hosts", "tmp": "/ruta/tmp", "solo_probar": false,
   "eventos_desde": "2026-01-01T00:00:00Z" | null}
Salida (stdout, JSON): {"ok": true, "version": "...", "vms": [...], "eventos": [...] | null, "eventos_error": null | "...",
                        "permisos": {"usuario": "...", "extra": [...], "error": null}} o {"ok": false, "error": "..."}
Eventos: solo los de VMs (creación, borrado, encendido/apagado, renombre, reconfiguración, migración) desde
«eventos_desde», para saber QUIÉN hizo cada cambio y ver lo que pasó entre dos barridos.
Permisos: los privilegios de la cuenta en la raíz y en cada datacenter; «extra» = todo lo que no sea de solo lectura.
"""
import base64, functools, hashlib, http.client, http.cookiejar, ipaddress, json, os, socket, ssl, subprocess, sys, time, urllib.error, urllib.request
import xml.etree.ElementTree as ET
from xml.sax.saxutils import escape

NS = '{urn:vim25}'
XSI = '{http://www.w3.org/2001/XMLSchema-instance}type'
# Eventos de VM que interesan (los DRS/vMotion automáticos no: serían ruido)
EVENTOS_VM = ['VmCreatedEvent', 'VmClonedEvent', 'VmDeployedEvent', 'VmRegisteredEvent', 'VmRemovedEvent', 'VmRenamedEvent',
              'VmPoweredOnEvent', 'VmPoweredOffEvent', 'VmSuspendedEvent', 'VmResettingEvent', 'VmGuestShutdownEvent',
              'VmGuestRebootEvent', 'VmReconfiguredEvent', 'VmMigratedEvent', 'VmRelocatedEvent', 'VmUuidChangedEvent']
# Privilegios que no cambian nada (un rol «Read-only» de vCenter solo tiene estos)
PRIV_LECTURA = {'System.Anonymous', 'System.View', 'System.Read'}
PROPS_VM = ['name', 'runtime.powerState', 'guest.hostName', 'guest.ipAddress', 'guest.net', 'config.uuid',
            'config.instanceUuid', 'config.guestFullName', 'guest.guestFullName', 'guest.toolsRunningStatus',
            'config.template', 'runtime.host', 'config.hardware.numCPU', 'config.hardware.memoryMB', 'config.version']


def salir(ok, **kw):
    print(json.dumps({'ok': ok, **kw}, ensure_ascii=False))
    sys.exit(0)


def puerto_libre():
    s = socket.socket(); s.bind(('127.0.0.1', 0)); p = s.getsockname()[1]; s.close(); return p


class Tunel:
    """ssh -N -L hacia el vCenter a través del bastión. Contraseña/passphrase por SSH_ASKPASS (sin sshpass)."""
    def __init__(self, b, destino, dport, known_hosts, tmp):
        self.proc, self.askpass, self.mux = None, None, None
        self.port = puerto_libre()
        spec = f'127.0.0.1:{self.port}:{destino}:{dport}'
        env = dict(os.environ)
        if b['modo'] == 'alias':
            alias = b['alias']
            # Si hay sesión maestra viva (ControlMaster del ~/.ssh/config), el reenvío es instantáneo
            if subprocess.run(['ssh', '-O', 'check', alias], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL).returncode == 0 and \
               subprocess.run(['ssh', '-O', 'forward', '-L', spec, alias], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL).returncode == 0:
                self.mux = (alias, spec); self._esperar(); return
            cmd = ['ssh', '-N', '-o', 'ControlMaster=no', '-o', 'ControlPath=none', '-o', 'ExitOnForwardFailure=yes',
                   '-o', 'BatchMode=yes', '-o', 'ConnectTimeout=30', '-L', spec, alias]
        else:
            cmd = ['ssh', '-N', '-F', '/dev/null', '-o', 'ExitOnForwardFailure=yes', '-o', 'ConnectTimeout=20',
                   '-o', 'StrictHostKeyChecking=accept-new', '-o', f'UserKnownHostsFile={known_hosts}',
                   '-o', 'ServerAliveInterval=30', '-p', str(b.get('puerto') or 22), '-L', spec]
            secreto = None
            if b.get('auth') == 'llave':
                cmd += ['-i', b['llave_path'], '-o', 'IdentitiesOnly=yes', '-o', 'PreferredAuthentications=publickey']
                secreto = b.get('passphrase') or None
                if not secreto: cmd += ['-o', 'BatchMode=yes']
            else:
                cmd += ['-o', 'PreferredAuthentications=password,keyboard-interactive', '-o', 'PubkeyAuthentication=no',
                        '-o', 'NumberOfPasswordPrompts=1']
                secreto = b.get('password') or ''
            if secreto is not None:
                os.makedirs(tmp, mode=0o700, exist_ok=True)
                self.askpass = os.path.join(tmp, f'askpass_{os.getpid()}.sh')
                with open(os.open(self.askpass, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o700), 'w') as f:
                    f.write('#!/bin/sh\nprintf "%s\\n" "$ATL_ASKPASS"\n')
                env.update({'SSH_ASKPASS': self.askpass, 'SSH_ASKPASS_REQUIRE': 'force', 'ATL_ASKPASS': secreto, 'DISPLAY': env.get('DISPLAY', ':0')})
            cmd.append(f"{b['usuario']}@{b['host']}")
        self.proc = subprocess.Popen(cmd, stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL, stderr=subprocess.PIPE, env=env, start_new_session=True)
        self._esperar()

    def _esperar(self):
        for _ in range(240):
            if self.proc and self.proc.poll() is not None:
                err = (self.proc.stderr.read() or b'').decode(errors='replace').strip().splitlines()
                self.cerrar()
                raise RuntimeError('No se pudo abrir el túnel por el bastión: ' + (err[-1] if err else 'ssh terminó'))
            try:
                socket.create_connection(('127.0.0.1', self.port), 1).close(); return
            except OSError:
                time.sleep(0.5)
        self.cerrar(); raise RuntimeError('Tiempo agotado abriendo el túnel por el bastión')

    def cerrar(self):
        if self.mux:
            subprocess.run(['ssh', '-O', 'cancel', '-L', self.mux[1], self.mux[0]], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        if self.proc and self.proc.poll() is None:
            self.proc.terminate()
            try: self.proc.wait(5)
            except Exception: self.proc.kill()
        if self.askpass and os.path.exists(self.askpass):
            os.unlink(self.askpass)


class HuellaDistinta(Exception):
    pass


class _ConexionFijada(http.client.HTTPSConnection):
    """HTTPS que revisa la huella SHA-256 del certificado en la MISMA conexión que lleva los datos (sin hueco entre revisar y usar)."""
    def __init__(self, *a, vc=None, **kw):
        super().__init__(*a, **kw); self._vc = vc

    def connect(self):
        super().connect()
        h = hashlib.sha256(self.sock.getpeercert(binary_form=True) or b'').hexdigest()
        self._vc.huella_vista = h
        if self._vc.huella and h != self._vc.huella:
            self.sock.close()
            raise HuellaDistinta(f'el certificado del vCenter NO es el registrado (huella {h[:16]}…, esperada {self._vc.huella[:16]}…). '
                                 'Puede ser otro equipo ocupando el puerto o un certificado renovado: si lo renovaron, en Conexiones marca «Olvidar huella» y vuelve a probar.')


class _HandlerFijado(urllib.request.HTTPSHandler):
    def __init__(self, ctx, vc):
        super().__init__(context=ctx); self._vc = vc

    def https_open(self, req):
        return self.do_open(functools.partial(_ConexionFijada, vc=self._vc), req, context=self._context)


class VC:
    def __init__(self, host, port, verificar, huella=None):
        ctx = ssl.create_default_context()
        if not verificar:
            ctx.check_hostname = False; ctx.verify_mode = ssl.CERT_NONE
        self.base = f'https://{host}:{port}'
        self.huella = (huella or '').replace(':', '').lower() or None   # SHA-256 del certificado fijado (vacío = se fija en el primer barrido)
        self.huella_vista = None
        self.op = urllib.request.build_opener(_HandlerFijado(ctx, self),
                                              urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))

    def soap(self, body, timeout=300):
        x = ('<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/" '
             'xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns="urn:vim25"><soapenv:Body>' + body +
             '</soapenv:Body></soapenv:Envelope>')
        r = urllib.request.Request(self.base + '/sdk', data=x.encode(), headers={'Content-Type': 'text/xml; charset=utf-8', 'SOAPAction': 'urn:vim25/7.0'})
        try:
            txt = self.op.open(r, timeout=timeout).read().decode()
        except urllib.error.HTTPError as e:
            txt = e.read().decode(errors='replace')
        root = ET.fromstring(txt)
        f = root.find('.//faultstring')
        if f is not None:
            raise RuntimeError(f.text or 'Fault de vCenter')
        return root

    def iniciar(self, usuario, password):
        sc = self.soap('<RetrieveServiceContent><_this type="ServiceInstance">ServiceInstance</_this></RetrieveServiceContent>')
        rv = sc.find(f'.//{NS}returnval')
        g = lambda t: rv.find(f'{NS}{t}').text
        self.root, self.pc, self.vm = g('rootFolder'), g('propertyCollector'), g('viewManager')
        self.em = rv.findtext(f'{NS}eventManager'); self.am = rv.findtext(f'{NS}authorizationManager')
        sm = g('sessionManager')
        about = rv.find(f'{NS}about')
        self.version = f"{about.findtext(NS + 'fullName')}" if about is not None else '?'
        try:
            self.soap(f'<Login><_this type="SessionManager">{sm}</_this><userName>{escape(usuario)}</userName>'
                      f'<password>{escape(password)}</password></Login>')
        except RuntimeError as e:
            raise RuntimeError('Login rechazado por el vCenter: ' + str(e))
        self.sm = sm

    def cerrar(self):
        try: self.soap(f'<Logout><_this type="SessionManager">{self.sm}</_this></Logout>', 20)
        except Exception: pass

    def vista(self, contenedor, tipo, ctype='Folder'):
        r = self.soap(f'<CreateContainerView><_this type="ViewManager">{self.vm}</_this><container type="{ctype}">{contenedor}</container>'
                      f'<type>{tipo}</type><recursive>true</recursive></CreateContainerView>')
        return r.find(f'.//{NS}returnval').text

    def objetos(self, vista, tipo, paths):
        ps = ''.join(f'<pathSet>{p}</pathSet>' for p in paths)
        body = (f'<RetrievePropertiesEx><_this type="PropertyCollector">{self.pc}</_this><specSet>'
                f'<propSet><type>{tipo}</type>{ps}</propSet>'
                f'<objectSet><obj type="ContainerView">{vista}</obj><skip>true</skip>'
                f'<selectSet xsi:type="TraversalSpec"><name>tv</name><type>ContainerView</type><path>view</path><skip>false</skip></selectSet>'
                f'</objectSet></specSet><options><maxObjects>500</maxObjects></options></RetrievePropertiesEx>')
        out, r = [], self.soap(body)
        while True:
            rv = r.find(f'.//{NS}returnval')
            if rv is None: break
            for o in rv.findall(f'{NS}objects'):
                props = {p.findtext(f'{NS}name'): p.find(f'{NS}val') for p in o.findall(f'{NS}propSet')}
                out.append((o.findtext(f'{NS}obj'), props))
            tok = rv.findtext(f'{NS}token')
            if not tok: break
            r = self.soap(f'<ContinueRetrievePropertiesEx><_this type="PropertyCollector">{self.pc}</_this><token>{tok}</token></ContinueRetrievePropertiesEx>')
        return out


    def usuario_sesion(self):
        r = self.soap(f'<RetrievePropertiesEx><_this type="PropertyCollector">{self.pc}</_this><specSet><propSet><type>SessionManager</type>'
                      f'<pathSet>currentSession</pathSet></propSet><objectSet><obj type="SessionManager">{self.sm}</obj></objectSet></specSet><options/></RetrievePropertiesEx>')
        return r.findtext(f'.//{NS}userName')

    def permisos(self, entidades):
        """Privilegios de la cuenta del barrido en cada entidad; devuelve los que no son de solo lectura."""
        u = self.usuario_sesion()
        ents = ''.join(f'<entities type="{t}">{mo}</entities>' for t, mo in entidades)
        r = self.soap(f'<FetchUserPrivilegeOnEntities><_this type="AuthorizationManager">{self.am}</_this>{ents}'
                      f'<userName>{escape(u or "")}</userName></FetchUserPrivilegeOnEntities>', 60)
        privs = {p.text for p in r.iter(f'{NS}privileges') if p.text}
        return {'usuario': u, 'total': len(privs), 'extra': sorted(privs - PRIV_LECTURA), 'error': None}

    def eventos(self, desde, maximo=20000):
        """Eventos de VMs desde «desde» (ISO UTC), en páginas de 1000 con un EventHistoryCollector que se destruye al final."""
        tipos = ''.join(f'<eventTypeId>{t}</eventTypeId>' for t in EVENTOS_VM)
        r = self.soap(f'<CreateCollectorForEvents><_this type="EventManager">{self.em}</_this><filter>'
                      f'<time><beginTime>{escape(desde)}</beginTime></time>{tipos}</filter></CreateCollectorForEvents>', 120)
        col = r.findtext(f'.//{NS}returnval')
        out = []
        try:
            # El collector nace parado DESPUÉS de su «latest page»: sin rebobinar, ReadNextEvents se salta lo más reciente
            self.soap(f'<RewindCollector><_this type="EventHistoryCollector">{col}</_this></RewindCollector>', 60)
            while len(out) < maximo:
                r = self.soap(f'<ReadNextEvents><_this type="EventHistoryCollector">{col}</_this><maxCount>1000</maxCount></ReadNextEvents>', 120)
                lote = r.findall(f'.//{NS}returnval')
                if not lote: break
                for e in lote:
                    vm = e.find(f'{NS}vm')
                    out.append({
                        'key': int(e.findtext(f'{NS}key') or 0), 'tipo': e.get(XSI) or '?', 'fecha': e.findtext(f'{NS}createdTime'),
                        'usuario': e.findtext(f'{NS}userName') or None,
                        'vm_moref': vm.findtext(f'{NS}vm') if vm is not None else None,
                        'vm_nombre': vm.findtext(f'{NS}name') if vm is not None else None,
                        'antes': e.findtext(f'{NS}oldName'), 'despues': e.findtext(f'{NS}newName'),
                        'mensaje': (e.findtext(f'{NS}fullFormattedMessage') or '')[:500],
                    })
                if len(lote) < 1000: break
        finally:
            try: self.soap(f'<DestroyCollector><_this type="EventHistoryCollector">{col}</_this></DestroyCollector>', 30)
            except Exception: pass
        return out


def txt(v):
    return v.text if v is not None and v.text is not None else None


def ips_de(net, extra):
    """Todas las IPv4 útiles de guest.net (todas las NIC, todas las direcciones) sin duplicar, en orden."""
    vistas, out = set(), []
    cand = ([extra] if extra else []) + ([e.text for e in net.iter() if e.tag == f'{NS}ipAddress' and e.text and len(e) == 0] if net is not None else [])
    for c in cand:
        try:
            ip = ipaddress.ip_address(c.strip())
        except ValueError:
            continue
        if ip.version != 4 or ip.is_loopback or ip.is_link_local or str(ip) in vistas:
            continue
        vistas.add(str(ip)); out.append(str(ip))
    return out


def main():
    cfg = json.load(sys.stdin)
    tunel = None
    try:
        host, port = cfg['host'], int(cfg.get('puerto') or 443)
        if cfg.get('bastion'):
            tunel = Tunel(cfg['bastion'], host, port, cfg.get('known_hosts') or os.devnull, cfg.get('tmp') or '/tmp')
            vc = VC('127.0.0.1', tunel.port, False, cfg.get('huella'))  # por túnel el nombre no corresponde a 127.0.0.1, pero la huella sí
        else:
            vc = VC(host, port, bool(cfg.get('verificar_tls')), cfg.get('huella'))
        vc.iniciar(cfg['usuario'], cfg['password'])
        if cfg.get('solo_probar'):
            vc.cerrar(); salir(True, version=vc.version, vms=[], huella=vc.huella_vista)
        # nombres de hosts ESXi y su cluster
        hv = vc.vista(vc.root, 'HostSystem')
        hosts = {mo: (txt(p.get('name')), p.get('parent')) for mo, p in vc.objetos(hv, 'HostSystem', ['name', 'parent'])}
        cv = vc.vista(vc.root, 'ComputeResource')
        clusters = {mo: txt(p.get('name')) for mo, p in vc.objetos(cv, 'ComputeResource', ['name'])}
        vms = []
        dv = vc.vista(vc.root, 'Datacenter')
        dcs = vc.objetos(dv, 'Datacenter', ['name'])
        # Permisos de la cuenta (para avisar si no es de solo lectura). Si falla, el barrido sigue.
        try: permisos = vc.permisos([('Folder', vc.root)] + [('Datacenter', mo) for mo, _ in dcs])
        except Exception as e: permisos = {'usuario': None, 'total': None, 'extra': [], 'error': str(e)[:300]}
        for dc_mo, dp in dcs:
            dc = txt(dp.get('name'))
            vv = vc.vista(dc_mo, 'VirtualMachine', 'Datacenter')
            for mo, p in vc.objetos(vv, 'VirtualMachine', PROPS_VM):
                h = txt(p.get('runtime.host'))
                hn, hparent = hosts.get(h, (None, None))
                ips = ips_de(p.get('guest.net'), txt(p.get('guest.ipAddress')))
                vms.append({
                    'moref': mo, 'nombre': txt(p.get('name')), 'power': txt(p.get('runtime.powerState')),
                    'dns_name': txt(p.get('guest.hostName')), 'ip_primaria': txt(p.get('guest.ipAddress')), 'ips': ips,
                    'datacenter': dc, 'cluster': clusters.get(txt(hparent)) if hparent is not None else None, 'host_esx': hn,
                    'os_vmware': txt(p.get('guest.guestFullName')) or txt(p.get('config.guestFullName')),
                    'os_config': txt(p.get('config.guestFullName')),
                    'bios_uuid': (txt(p.get('config.uuid')) or '').lower() or None,
                    'instance_uuid': (txt(p.get('config.instanceUuid')) or '').lower() or None,
                    'tools': txt(p.get('guest.toolsRunningStatus')),
                    'es_template': 1 if txt(p.get('config.template')) == 'true' else 0,
                    'cpu': int(txt(p.get('config.hardware.numCPU')) or 0) or None,
                    'ram_mb': int(txt(p.get('config.hardware.memoryMB')) or 0) or None,
                    'hw_version': txt(p.get('config.version')),
                })
        eventos, eventos_error = None, None
        if cfg.get('eventos_desde'):
            try: eventos = vc.eventos(cfg['eventos_desde'])
            except Exception as e: eventos_error = str(e)[:300]
        vc.cerrar()
        salir(True, version=vc.version, vms=vms, eventos=eventos, eventos_error=eventos_error, permisos=permisos, huella=vc.huella_vista)
    except SystemExit:
        raise
    except Exception as e:
        r = getattr(e, 'reason', None)
        if isinstance(e, HuellaDistinta) or isinstance(r, HuellaDistinta): salir(False, error=str(r or e), huella_distinta=True)
        salir(False, error=str(e))
    finally:
        if tunel: tunel.cerrar()


if __name__ == '__main__':
    main()
