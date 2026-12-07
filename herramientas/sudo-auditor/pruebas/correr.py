#!/usr/bin/env python
# -*- coding: utf-8 -*-
# Pruebas de sudo-auditor con casos armados (modo --raiz, sin tocar el sistema). Funciona con Python 2.7 y 3.
# SPDX-License-Identifier: GPL-3.0-or-later
from __future__ import print_function, unicode_literals
import io, json, os, shutil, sys, tempfile
AQUI = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, os.path.dirname(AQUI))
import sudo_shikata_auditor as sa

casos = json.load(io.open(os.path.join(AQUI, 'casos.json'), encoding='utf-8'))
fallas = 0
for c in casos:
    t = tempfile.mkdtemp(prefix='sudoaud_')
    try:
        os.makedirs(os.path.join(t, 'etc', 'sudoers.d'))
        io.open(os.path.join(t, 'etc', 'sudoers'), 'w', encoding='utf-8').write(c['sudoers'])
        for n, txt in c.get('d', {}).items():
            io.open(os.path.join(t, 'etc', 'sudoers.d', n), 'w', encoding='utf-8').write(txt)
        pol = None
        if 'politica' in c:
            pol = os.path.join(t, 'pol.json')
            io.open(pol, 'w', encoding='utf-8').write(json.dumps(c['politica'], ensure_ascii=False))
        sal = os.path.join(t, 'r.json')
        rc = sa.main(['--raiz', t, '--json', sal] + (['--politica', pol] if pol else []))
        r = json.load(io.open(sal, encoding='utf-8'))
        tiene = set()
        for h in r['hallazgos']:
            tiene.add(h['regla']); tiene.add(h['regla'] + ':' + ('EXCEPCION' if h['estado'] == 'excepcion' else h['severidad']))
        mal = ['falta ' + x for x in c.get('esperadas', []) if x not in tiene] + ['sobra ' + x for x in c.get('prohibidas', []) if x in tiene]
        if r['veredicto'] != c['veredicto']:
            mal.append('veredicto %s (se esperaba %s)' % (r['veredicto'], c['veredicto']))
        if rc != (0 if c['veredicto'] == 'CUMPLE' else 1):
            mal.append('código de salida %s' % rc)
        print(('OK   ' if not mal else 'FALLA') + ' ' + c['nombre'] + ('' if not mal else ' → ' + '; '.join(mal)))
        if mal:
            fallas += 1
            for h in r['hallazgos']:
                print('        %s %s %s:%s %s' % (h['regla'], h['severidad'], h['archivo'], h['linea'], h['detalle']))
    finally:
        shutil.rmtree(t)
print('\n%d de %d casos bien' % (len(casos) - fallas, len(casos)))
sys.exit(1 if fallas else 0)
