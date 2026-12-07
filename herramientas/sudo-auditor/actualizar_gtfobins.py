#!/usr/bin/env python3
# -*- coding: utf-8 -*-
#
# Actualiza la lista de GTFOBins que va dentro de sudo_shikata_auditor.py (la herramienta sigue siendo un solo archivo
# y funciona sin red). Solo hace falta correrlo cuando se quiera traer lo nuevo de GTFOBins.
#
# GTFOBins (https://gtfobins.org, https://github.com/GTFOBins/GTFOBins.github.io) se publica bajo GPL-3.0,
# compatible con sudo-auditor (GPL-3.0-or-later). Se toma solo el nombre de cada programa y qué funciones
# tiene con sudo; los ejemplos de explotación no se copian.
#
#   python3 actualizar_gtfobins.py                   # baja de GitHub (respeta HTTPS_PROXY y SSL_CERT_FILE)
#   python3 actualizar_gtfobins.py --local CARPETA   # desde una copia del repositorio (carpeta _gtfobins), sin red
#
# SPDX-License-Identifier: GPL-3.0-or-later
import argparse
import io
import json
import os
import re
import sys
import time
import urllib.request

REPO = 'https://api.github.com/repos/GTFOBins/GTFOBins.github.io'
RAW = 'https://raw.githubusercontent.com/GTFOBins/GTFOBins.github.io/master/_gtfobins/'
AQUI = os.path.dirname(os.path.abspath(__file__))
DESTINO = os.path.join(AQUI, 'sudo_shikata_auditor.py')
INICIO, FIN = '# --- GTFOBINS INICIO (generado por actualizar_gtfobins.py; no editar a mano) ---', '# --- GTFOBINS FIN ---'


def bajar(url):
    req = urllib.request.Request(url, headers={'User-Agent': 'sudo-auditor-actualizador', 'Accept': 'application/vnd.github+json'})
    with urllib.request.urlopen(req, timeout=60) as r:
        return r.read().decode('utf-8')


def analizar(texto):
    """Lee el YAML de un programa de GTFOBins (formato fijo) sin depender de PyYAML.
    Devuelve ({funcion: bool_con_sudo}, [programas de los que hereda con sudo])."""
    funciones, hereda = {}, []
    func = None
    entrada = None
    en_contextos = False

    def cerrar():
        if entrada is None:
            return
        if func == 'inherit':
            if entrada.get('sudo') and entrada.get('from'):
                hereda.append(entrada['from'])
        elif func:
            funciones[func] = funciones.get(func, False) or entrada.get('sudo', False)

    for l in texto.splitlines():
        if l.strip() in ('---', '...') or not l.strip():
            continue
        m = re.match(r'^  ([a-z-]+):\s*$', l)
        if m:
            cerrar(); func, entrada, en_contextos = m.group(1), None, False; continue
        if re.match(r'^  - ', l):
            cerrar(); entrada, en_contextos = {}, False
            l = '    ' + l[4:]
        if entrada is None:
            continue
        m = re.match(r'^    ([a-z_-]+):\s*(.*)$', l)
        if m:
            en_contextos = m.group(1) == 'contexts'
            if m.group(1) == 'from':
                entrada['from'] = m.group(2).strip().strip('"\'')
            continue
        m = re.match(r'^      ([a-z_-]+):', l)
        if m and en_contextos and m.group(1) == 'sudo':
            entrada['sudo'] = True
    cerrar()
    return funciones, hereda


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('--local', help='carpeta _gtfobins de una copia del repositorio')
    a = ap.parse_args()
    datos = {}
    if a.local:
        nombres = sorted(n for n in os.listdir(a.local) if not n.startswith('.'))
        leer = lambda n: io.open(os.path.join(a.local, n), encoding='utf-8').read()
        fuente = 'copia local'
    else:
        arbol = json.loads(bajar(REPO + '/git/trees/master?recursive=1'))
        nombres = sorted(x['path'].split('/', 1)[1] for x in arbol['tree'] if x['path'].startswith('_gtfobins/') and x['type'] == 'blob')
        leer = lambda n: bajar(RAW + n)
        fuente = 'https://github.com/GTFOBins/GTFOBins.github.io (master)'
    crudo = {}
    for i, n in enumerate(nombres, 1):
        crudo[n] = analizar(leer(n))
        if i % 50 == 0:
            print('  %d/%d…' % (i, len(nombres)), file=sys.stderr)
    # herencia («inherit»: vim hereda de vi, python…): se resuelve a funciones propias
    def resolver(n, vistos=()):
        f, h = crudo.get(n, ({}, []))
        r = {k for k, v in f.items() if v}
        for x in h:
            if x not in vistos:
                r |= resolver(x, vistos + (n,))
                if x in crudo and not crudo[x][0]:
                    r.add('shell')        # hereda de un intérprete sin funciones propias: al menos ejecuta código
        return r
    for n in nombres:
        fs = resolver(n)
        if fs:
            datos[n] = sorted(fs)
    bloque = ['GTFOBINS_FECHA = %r' % time.strftime('%Y-%m-%d'), 'GTFOBINS_FUENTE = %r' % fuente, 'GTFOBINS = {']
    for n in sorted(datos):
        bloque.append('    %r: %r,' % (n, ' '.join(datos[n])))
    bloque.append('}')
    s = io.open(DESTINO, encoding='utf-8').read()
    i, j = s.index(INICIO), s.index(FIN)
    s = s[:i] + INICIO + '\n' + '\n'.join(bloque) + '\n' + s[j:]
    io.open(DESTINO, 'w', encoding='utf-8').write(s)
    print('Listo: %d programas con funciones bajo sudo (de %d en GTFOBins) en %s' % (len(datos), len(nombres), DESTINO))


if __name__ == '__main__':
    main()
