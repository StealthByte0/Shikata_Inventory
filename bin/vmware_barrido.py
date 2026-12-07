#!/usr/bin/env python3
"""
Barrido de VMs de un vCenter para Shikata (solo lectura, solo librería estándar).

Entrada (stdin, JSON):
  {"host": "vcenter.ejemplo", "puerto": 443, "usuario": "...", "password": "...", "verificar_tls": false,
   "bastion": null | {"modo": "alias", "alias": "jump"}
                   | {"modo": "manual", "host": "...", "puerto": 22, "usuario": "...", "auth": "llave"|"password",
                      "password": "...", "llave_path": "/ruta", "passphrase": "..."},
   "known_hosts": "/ruta/known_hosts", "tmp": "/ruta/tmp", "solo_probar": false}
Salida (stdout, JSON): {"ok": true, "version": "...", "vms": [...]} o {"ok": false, "error": "..."}
"""
import base64, http.cookiejar, ipaddress, json, os, socket, ssl, subprocess, sys, time, urllib.error, urllib.request
import xml.etree.ElementTree as ET
from xml.sax.saxutils import escape

NS = '{urn:vim25}'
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


class VC:
    def __init__(self, host, port, verificar):
        ctx = ssl.create_default_context()
        if not verificar:
            ctx.check_hostname = False; ctx.verify_mode = ssl.CERT_NONE
        self.base = f'https://{host}:{port}'
        self.op = urllib.request.build_opener(urllib.request.HTTPSHandler(context=ctx),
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
            vc = VC('127.0.0.1', tunel.port, False)  # por túnel el certificado no corresponde a 127.0.0.1
        else:
            vc = VC(host, port, bool(cfg.get('verificar_tls')))
        vc.iniciar(cfg['usuario'], cfg['password'])
        if cfg.get('solo_probar'):
            vc.cerrar(); salir(True, version=vc.version, vms=[])
        # nombres de hosts ESXi y su cluster
        hv = vc.vista(vc.root, 'HostSystem')
        hosts = {mo: (txt(p.get('name')), p.get('parent')) for mo, p in vc.objetos(hv, 'HostSystem', ['name', 'parent'])}
        cv = vc.vista(vc.root, 'ComputeResource')
        clusters = {mo: txt(p.get('name')) for mo, p in vc.objetos(cv, 'ComputeResource', ['name'])}
        vms = []
        dv = vc.vista(vc.root, 'Datacenter')
        for dc_mo, dp in vc.objetos(dv, 'Datacenter', ['name']):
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
        vc.cerrar()
        salir(True, version=vc.version, vms=vms)
    except SystemExit:
        raise
    except Exception as e:
        salir(False, error=str(e))
    finally:
        if tunel: tunel.cerrar()


if __name__ == '__main__':
    main()
