#!/usr/bin/env python3
"""
Shikata · preparación postcuántica del SSH de cada servidor (SOLO LECTURA, solo librería estándar).

No inicia sesión: abre el puerto SSH, intercambia el saludo y lee el mensaje KEXINIT, en el que el servidor anuncia
(en claro, antes de pedir usuario) sus algoritmos de intercambio de llaves, llaves de host, cifrados y MAC. Luego cierra.
No pide usuario ni contraseña, así que no cuenta como intento fallido (faillock) ni deja nada en el servidor.
En el log del servidor queda a lo más «Connection closed by <ip> [preauth]».

Entrada (stdin, JSON): {"hosts": [{"id": 1, "ip": "10.0.0.1", "puerto": 22, "via": null | ["ssh", ..., "-W", "%h:%p", "alias"]}],
                        "hilos": 10, "timeout": 12}
Salida (stdout): una línea JSON por servidor: {"id", "ok", "error" | "banner", "kex", "hostkey", "cifrados", "macs"}
"""
import json, os, signal, socket, struct, subprocess, sys, threading, time
from concurrent.futures import ThreadPoolExecutor

MI_BANNER = b'SSH-2.0-Shikata_PQCheck_1.0\r\n'


class Canal:
    """Socket directo o la salida de «ssh -W host:puerto bastión» (mismo camino que usa Ansible)."""
    def __init__(self, h, timeout):
        self.t, self.fin = timeout, time.time() + timeout
        self.p = self.s = None
        pto = str(h.get('puerto') or 22)
        if h.get('via'):
            argv = [a.replace('%h', h['ip']).replace('%p', pto) for a in h['via']]
            self.p = subprocess.Popen(argv, stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=subprocess.PIPE, bufsize=0, start_new_session=True)
        elif (cfg := camino_de_config(h['ip'], pto)):
            # Sin bastión en la app: respeta el ProxyCommand / ProxyJump de ~/.ssh/config, igual que ssh y Ansible
            self.p = subprocess.Popen(cfg, shell=isinstance(cfg, str), stdin=subprocess.PIPE, stdout=subprocess.PIPE,
                                      stderr=subprocess.PIPE, bufsize=0, start_new_session=True)
        else:
            self.s = socket.create_connection((h['ip'], int(h.get('puerto') or 22)), timeout=timeout)

    def leer(self, n):
        b = b''
        while len(b) < n:
            if time.time() > self.fin: raise TimeoutError('el servidor no respondió a tiempo')
            if self.s:
                c = self.s.recv(n - len(b))
            else:
                c = self._leer_proc(n - len(b))
            if not c: raise ConnectionError(self._por_que())
            b += c
        return b

    def _leer_proc(self, n):
        r = []
        th = threading.Thread(target=lambda: r.append(self.p.stdout.read(n)), daemon=True)
        th.start(); th.join(max(0.1, self.fin - time.time()))
        if th.is_alive(): raise TimeoutError('el servidor no respondió a tiempo')
        return r[0] if r else b''

    def _por_que(self):
        if self.p:
            try: self.p.wait(2)
            except Exception: pass
            e = (self.p.stderr.read() or b'').decode('utf-8', 'replace').strip().splitlines()
            e = [x for x in e if x.strip() and not x.startswith(('Warning: Permanently', '**', 'Authorized', 'This system'))]
            if e: return 'el bastión no pudo llegar: ' + e[-1][:200]
        return 'el servidor cerró la conexión'

    def escribir(self, b):
        if self.s: self.s.sendall(b)
        else: self.p.stdin.write(b); self.p.stdin.flush()

    def cerrar(self):
        try:
            if self.s: self.s.close()
            if self.p:
                self.p.stdin.close()
                try: os.killpg(self.p.pid, signal.SIGTERM)   # ProxyCommand por /bin/sh: termina también a sus hijos
                except Exception: self.p.terminate()
                try: self.p.wait(3)
                except Exception: self.p.kill()
        except Exception: pass


def camino_de_config(ip, pto):
    """ProxyCommand (cadena para /bin/sh) o ProxyJump (argv de ssh -W) que ~/.ssh/config da a ip:puerto; None = directo."""
    try:
        o = subprocess.run(['ssh', '-G', '-p', pto, ip], capture_output=True, text=True, timeout=5).stdout
    except Exception:
        return None
    v = {}
    for l in o.splitlines():
        k, _, r = l.partition(' ')
        if k in ('proxycommand', 'proxyjump', 'hostname'): v[k] = r.strip()
    pc, pj, ip = v.get('proxycommand', 'none'), v.get('proxyjump', 'none'), v.get('hostname') or ip   # %h = nombre ya resuelto por la config
    if pc and pc.lower() != 'none':
        return 'exec ' + pc.replace('%%', '\0').replace('%h', ip).replace('%p', pto).replace('%n', ip).replace('\0', '%')
    if pj and pj.lower() != 'none':
        *antes, ultimo = pj.split(',')
        return ['ssh', '-o', 'BatchMode=yes', '-o', 'ConnectTimeout=10'] + (['-J', ','.join(antes)] if antes else []) + ['-W', ip + ':' + pto, ultimo]
    return None


def nombres(p, i):
    n = struct.unpack('>I', p[i:i + 4])[0]
    return [x for x in p[i + 4:i + 4 + n].decode('ascii', 'replace').split(',') if x], i + 4 + n


def revisar(h, timeout):
    c = None
    try:
        c = Canal(h, timeout)
        # 1) saludo del servidor (puede mandar líneas antes de la que empieza con «SSH-»)
        banner = None
        for _ in range(30):
            l = b''
            while not l.endswith(b'\n') and len(l) < 300: l += c.leer(1)
            if l.startswith(b'SSH-'): banner = l.strip().decode('ascii', 'replace'); break
        if not banner: return {'id': h['id'], 'ok': False, 'error': 'no contestó como servidor SSH'}
        c.escribir(MI_BANNER)
        # 2) primer paquete binario: KEXINIT (tipo 20), sin cifrar
        largo, relleno = struct.unpack('>IB', c.leer(5))
        if largo > 35000: return {'id': h['id'], 'ok': False, 'error': 'respuesta SSH inválida'}
        p = c.leer(largo - 1)[:largo - 1 - relleno]
        if not p or p[0] != 20: return {'id': h['id'], 'ok': False, 'error': 'el servidor no mandó KEXINIT', 'banner': banner}
        i = 17   # tipo + cookie de 16 bytes
        kex, i = nombres(p, i); hk, i = nombres(p, i); enc, i = nombres(p, i); _, i = nombres(p, i); mac, i = nombres(p, i)
        return {'id': h['id'], 'ok': True, 'banner': banner, 'kex': kex, 'hostkey': hk, 'cifrados': enc, 'macs': mac}
    except Exception as e:
        m = str(e) or e.__class__.__name__
        if isinstance(e, ConnectionRefusedError): m = 'puerto SSH cerrado'
        elif isinstance(e, (socket.timeout, TimeoutError)): m = 'el servidor no respondió a tiempo'
        return {'id': h['id'], 'ok': False, 'error': m[:300]}
    finally:
        if c: c.cerrar()


def main():
    e = json.load(sys.stdin)
    lock = threading.Lock()
    def uno(h):
        r = revisar(h, float(e.get('timeout', 12)))
        with lock: print(json.dumps(r, ensure_ascii=False), flush=True)
    with ThreadPoolExecutor(max_workers=int(e.get('hilos', 10))) as ex:
        list(ex.map(uno, e['hosts']))


if __name__ == '__main__':
    main()
