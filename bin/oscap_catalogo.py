#!/usr/bin/env python3
"""Shikata: catálogo de reglas de los perfiles CIS de un datastream SSG (ssg-rhelN-ds.xml).
Uso: oscap_catalogo.py <ds.xml> → JSON {ssg, perfiles:{id:{titulo, reglas:[...]}}, reglas:{id:{...}}} en stdout.
Solo los perfiles CIS de servidor (Nivel 1 y Nivel 2) y las reglas que seleccionan."""
import json, re, sys
import xml.etree.ElementTree as ET

X = '{http://checklists.nist.gov/xccdf/1.2}'
PERFILES = ('xccdf_org.ssgproject.content_profile_cis_server_l1', 'xccdf_org.ssgproject.content_profile_cis')
CIS = 'cisecurity.org/benchmark'


def texto(e):
    return re.sub(r'\s+', ' ', ''.join(e.itertext())).strip() if e is not None else ''


def main(ds):
    perfiles, reglas, ssg, grupo = {}, {}, '', []
    for ev, e in ET.iterparse(ds, events=('start', 'end')):
        t = e.tag
        if ev == 'start':
            if t == X + 'Group':
                grupo.append(e.get('id'))
            continue
        if t == X + 'version' and not ssg and e.text and re.match(r'\d+\.\d+', e.text):
            ssg = e.text.strip()
        elif t == X + 'Profile' and e.get('id') in PERFILES:
            perfiles[e.get('id')] = {'titulo': texto(e.find(X + 'title')),
                                     'reglas': [s.get('idref') for s in e.findall(X + 'select') if s.get('selected') == 'true' and '_rule_' in s.get('idref', '')]}
            e.clear()
        elif t == X + 'Rule':
            fixes = {f.get('system', ''): (f.text or '') for f in e.findall(X + 'fix')}
            bash = next((v for k, v in fixes.items() if k.endswith(':sh')), '')
            reglas[e.get('id')] = {
                'titulo': texto(e.find(X + 'title')),
                'cis': [r.text.strip() for r in e.findall(X + 'reference') if CIS in (r.get('href') or '') and (r.text or '').strip()],
                'sev': e.get('severity') or '', 'desc': texto(e.find(X + 'description'))[:700],
                'fix': bool(bash.strip()), 'bash': bash.strip()[:1500],
                'reinicio': any(x.get('reboot') == 'true' for x in e.findall(X + 'fix')),
                'grupo': grupo[-1] if grupo else ''}
            e.clear()
        elif t == X + 'Group':
            grupo.pop()
    usadas = {r for p in perfiles.values() for r in p['reglas']}
    json.dump({'ssg': ssg, 'perfiles': perfiles, 'reglas': {k: v for k, v in reglas.items() if k in usadas}}, sys.stdout, ensure_ascii=False)


if __name__ == '__main__':
    main(sys.argv[1])
