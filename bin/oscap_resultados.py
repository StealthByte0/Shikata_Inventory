#!/usr/bin/env python3
"""Shikata: convierte el resultado XCCDF de «oscap xccdf eval» (gzip o no) en las filas de csd_resultados.
Uso: oscap_resultados.py <res.xml[.gz]> <nombre del estándar>     → JSON {resumen, filas} en stdout.
Un renglón por (regla, número CIS); si una regla no trae número CIS, el control es el id de la regla."""
import gzip, json, re, sys
import xml.etree.ElementTree as ET

NS = '{http://checklists.nist.gov/xccdf/1.2}'
CIS = 'cisecurity.org/benchmark'
ESTADO = {'pass': 'PASS', 'fail': 'FAIL', 'notapplicable': 'N/A', 'notchecked': 'MANUAL', 'informational': 'MANUAL',
          'unknown': 'MANUAL', 'error': 'ERROR', 'fixed': 'PASS'}


def texto(e):
    return re.sub(r'\s+', ' ', ''.join(e.itertext())).strip() if e is not None else ''


def main(arch, nombre):
    abrir = gzip.open if arch.endswith('.gz') else open
    reglas, res, tr = {}, [], {}
    with abrir(arch, 'rb') as fh:
        for ev, e in ET.iterparse(fh, events=('end',)):
            t = e.tag
            if t == NS + 'Rule':
                refs = [r.text.strip() for r in e.findall(NS + 'reference') if CIS in (r.get('href') or '') and (r.text or '').strip()]
                reglas[e.get('id')] = {'titulo': texto(e.find(NS + 'title')), 'cis': refs, 'desc': texto(e.find(NS + 'description'))[:480],
                                       'sev': e.get('severity') or ''}
                e.clear()
            elif t == NS + 'rule-result':
                r = e.find(NS + 'result')
                if r is not None and r.text != 'notselected':
                    res.append((e.get('idref'), r.text, e.get('severity') or ''))
                e.clear()
            elif t == NS + 'TestResult':
                tr = {'inicio': e.get('start-time'), 'fin': e.get('end-time'), 'ssg': e.get('version'),
                      'perfil': (e.find(NS + 'profile').get('idref') if e.find(NS + 'profile') is not None else ''),
                      'score': texto(e.find(NS + 'score'))}
            elif t == NS + 'Group':
                e.clear()
    filas = []
    for rid, st, sev in res:
        g = reglas.get(rid, {'titulo': rid, 'cis': [], 'desc': '', 'sev': sev})
        corto = rid.replace('xccdf_org.ssgproject.content_rule_', '')
        for c in g['cis'] or [corto]:
            filas.append({'id': c, 'csd': True, 'status': ESTADO.get(st, 'MANUAL'),
                          'section': c.split('.')[0] if g['cis'] else 'sin número CIS', 'title': g['titulo'],
                          'current': f'OpenSCAP: {st} · regla {corto}' + (f' · severidad {sev}' if sev else ''),
                          'expected': g['titulo'], 'agreed': g['titulo'], 'remediation': g['desc']})
    cnt = {k: sum(1 for _, s, _ in res if s == k) for k in ('pass', 'fail', 'notapplicable', 'error')}
    manual = sum(1 for _, s, _ in res if ESTADO.get(s) == 'MANUAL')
    ev = cnt['pass'] + cnt['fail']
    avisos = []
    if cnt['error']:
        avisos.append(f"{cnt['error']} regla(s) con error de OpenSCAP (cuentan como N/A)")
    sin = sum(1 for rid, _, _ in res if not reglas.get(rid, {}).get('cis'))
    if sin:
        avisos.append(f'{sin} regla(s) del perfil sin número CIS: salen con el id de la regla')
    resumen = {'pct': round(cnt['pass'] * 100 / ev, 2) if ev else None, 'pass': cnt['pass'], 'fail': cnt['fail'], 'na': cnt['notapplicable'],
               'manual': manual, 'skip': 0, 'error': cnt['error'], 'extra': 0, 'evaluables': ev,
               'doc': f"{nombre} · SSG {tr.get('ssg', '?')}", 'avisos': avisos, 'provisional': False,
               'score_oscap': tr.get('score'), 'reglas': len(res), 'inicio': tr.get('inicio'), 'fin': tr.get('fin')}
    json.dump({'resumen': resumen, 'filas': filas}, sys.stdout, ensure_ascii=False)


def reglas(arch):
    """Modo «reglas»: {id corto: resultado} de las reglas seleccionadas (pass, fail, fixed, error, notapplicable…)."""
    abrir = gzip.open if arch.endswith('.gz') else open
    out = {}
    with abrir(arch, 'rb') as fh:
        for ev, e in ET.iterparse(fh, events=('end',)):
            if e.tag == NS + 'rule-result':
                r = e.find(NS + 'result')
                if r is not None and r.text != 'notselected':
                    out[e.get('idref').replace('xccdf_org.ssgproject.content_rule_', '')] = r.text
                e.clear()
            elif e.tag in (NS + 'Rule', NS + 'Group'):
                e.clear()
    json.dump(out, sys.stdout)


if __name__ == '__main__':
    if len(sys.argv) > 2 and sys.argv[2] == '--reglas':
        reglas(sys.argv[1])
    else:
        main(sys.argv[1], sys.argv[2] if len(sys.argv) > 2 else 'CIS')
