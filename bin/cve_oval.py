#!/usr/bin/env python3
"""Shikata · convierte un OVAL v2 de Red Hat (rhel-N.oval.xml[.bz2]) al índice compacto que usa el escaneo de CVE.

Salida (JSON en stdout):
  {"generado": "...", "avisos": {"RHSA-2024:1234": {"t": título, "s": severidad, "f": fecha, "u": url,
                                                     "c": [[CVE, cvss3, impacto], ...]}},
   "reglas": {"paquete": [[epoch, version, release, modulo|null, "RHSA-..."], ...]}}

Solo entran las definiciones con al menos un CVE. Los kpatch (parches en vivo del kernel) se ignoran:
dependen del kernel que corre y el kernel completo ya trae la corrección.
"""
import bz2
import json
import re
import sys
import xml.etree.ElementTree as ET

NS = '{http://oval.mitre.org/XMLSchema/oval-definitions-5}'
ANTES = re.compile(r'^(\S+) is earlier than (?:(\d+):)?(\S+)-(\S+)$')
MODULO = re.compile(r'^Module (\S+) is enabled$')


def reglas_de(crit, modulo, salida):
    """Recorre los criteria: cada «X is earlier than EVR» es una regla; «Module S is enabled» la ata al stream."""
    hijos = list(crit)
    for h in hijos:
        if h.tag == NS + 'criterion':
            m = MODULO.match(h.get('comment', ''))
            if m:
                modulo = m.group(1)
    for h in hijos:
        if h.tag == NS + 'criteria':
            reglas_de(h, modulo, salida)
        elif h.tag == NS + 'criterion':
            m = ANTES.match(h.get('comment', ''))
            if m:
                salida.append((m.group(1), m.group(2) or '0', m.group(3), m.group(4), modulo))


def main(ruta):
    with open(ruta, 'rb') as f:
        magia = f.read(3)
    fh = bz2.open(ruta, 'rb') if magia == b'BZh' else open(ruta, 'rb')   # .bz2 o XML plano, sin fiarse de la extensión
    avisos, reglas, generado = {}, {}, ''
    for ev, el in ET.iterparse(fh, events=('end',)):
        if el.tag.endswith('}timestamp') and not generado:
            generado = (el.text or '').strip()
        if el.tag != NS + 'definition':
            continue
        md = el.find(NS + 'metadata')
        adv = md.find(NS + 'advisory') if md is not None else None
        ref = next((r for r in md.findall(NS + 'reference') if r.get('source') == 'RHSA'), None) if md is not None else None
        cves = []
        if adv is not None:
            for c in adv.findall(NS + 'cve'):
                score = (c.get('cvss3') or '').split('/')[0]
                cves.append([(c.text or '').strip(), float(score) if re.match(r'^\d+(\.\d+)?$', score) else None, c.get('impact') or ''])
        if ref is None or not cves:
            el.clear()
            continue
        clave = ref.get('ref_id')
        sal = []
        crit = el.find(NS + 'criteria')
        if crit is not None:
            reglas_de(crit, None, sal)
        sal = [r for r in sal if not r[0].startswith('kpatch-patch')]
        if sal:
            iss = adv.find(NS + 'issued')
            avisos[clave] = {'t': re.sub(r'^\S+:\s*', '', (md.findtext(NS + 'title') or '').strip()),
                             's': (adv.findtext(NS + 'severity') or '').strip(), 'f': iss.get('date') if iss is not None else '',
                             'u': ref.get('ref_url'), 'c': cves}
            vistos = set()
            for p, e, v, r, mod in sal:
                k = (p, e, v, r, mod)
                if k in vistos:
                    continue
                vistos.add(k)
                reglas.setdefault(p, []).append([e, v, r, mod, clave])
        el.clear()
    json.dump({'generado': generado, 'avisos': avisos, 'reglas': reglas}, sys.stdout, separators=(',', ':'))


if __name__ == '__main__':
    main(sys.argv[1])
