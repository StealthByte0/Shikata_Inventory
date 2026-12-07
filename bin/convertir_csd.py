#!/usr/bin/env python3
# convertir_csd.py - convierte los Excel/CSV oficiales CSD v5 (hoja "Tech Spec Main Body")
# al CSV normalizado "catálogo" que importa la app. Sin dependencias (lee xlsx como zip).
# Uso: python3 bin/convertir_csd.py <salida.csv> <OS>=<archivo> [<OS>=<archivo> ...]
#   OS: RHEL7 RHEL8 RHEL9 RHEL10   (RHEL7 .xls viejo NO se lee; guardarlo como .xlsx o .csv antes)
# Columnas de la hoja: A Type | B Section # | C Heading | D Parametro | E Description |
#   F Recommended | G Agreed to Value | H Rationale | I Validar | J Configurar | K Notas | L CIS ID
import sys, os, re, csv, zipfile, xml.etree.ElementTree as ET

NS = '{http://schemas.openxmlformats.org/spreadsheetml/2006/main}'
RE_ID = re.compile(r'^[A-Z]{1,3}\d*\.[A-Za-z0-9]')   # IZ1.C..., IZ.C..., E1.C... (AIX), etc.
CAMPOS = ['tipo','section_id','heading','parametro','descripcion','recomendado',
          'acordado','rationale','validar','configurar','notas','cis_id']
# cada campo -> texto(s) que debe contener el encabezado de su columna (en minúsculas)
MAP = {
    'tipo':        ['type', 'b=baseline'],
    'section_id':  ['section #', 'section id'],
    'heading':     ['section heading'],
    'parametro':   ['system value', 'parameter'],
    'descripcion': ['description'],
    'recomendado': ['recommended'],
    'acordado':    ['agreed'],
    'rationale':   ['rationale'],
    'validar':     ['guideline to validate', 'to validate', 'how to validate'],
    'configurar':  ['guideline to configure', 'to configure', 'how to configure'],
    'notas':       ['notes'],
    'cis_id':      ['cis requirement', 'cis id'],
}

def _coln(ref):  # "C" -> 2
    n = 0
    for ch in re.match(r'[A-Z]+', ref).group(): n = n*26 + (ord(ch)-64)
    return n-1

def leer_xlsx(path):
    z = zipfile.ZipFile(path)
    rels = dict(re.findall(r'Id="([^"]+)"[^>]*Target="([^"]+)"',
                           z.read("xl/_rels/workbook.xml.rels").decode()))
    order = re.findall(r'<sheet [^>]*name="([^"]+)"[^>]*r:id="([^"]+)"',
                       z.read("xl/workbook.xml").decode())
    ss = []
    try:
        for si in ET.fromstring(z.read("xl/sharedStrings.xml")).iter(NS+'si'):
            ss.append("".join(t.text or "" for t in si.iter(NS+'t')))
    except KeyError:
        pass
    def cells(rel):
        rows = []
        for row in ET.fromstring(z.read("xl/"+rel)).iter(NS+'row'):
            d = {}
            for c in row.iter(NS+'c'):
                v = c.find(NS+'v')
                if v is None: continue
                d[_coln(c.get('r'))] = (ss[int(v.text)] if c.get('t')=='s' else (v.text or "")).strip()
            rows.append([d.get(i, "") for i in range(max(d)+1)] if d else [])
        return rows
    for name, rid in order:
        if name == "Tech Spec Main Body":
            return cells(rels[rid])
    z.close()
    return []

def leer_csv(path):
    with open(path, newline='', encoding='utf-8-sig', errors='replace') as f:
        return [row for row in csv.reader(f)]

def mapear(filas):
    """detecta la fila de encabezado y devuelve (indices{campo:col}, fila_datos_inicial)"""
    for i, fila in enumerate(filas[:15]):
        low = [(c or "").strip().lower().replace("\n", " ") for c in fila]
        if not any("section" in c for c in low):
            continue
        idx = {}
        for campo, claves in MAP.items():
            for j, h in enumerate(low):
                if any(k in h for k in claves):
                    idx.setdefault(campo, j)
        if 'section_id' in idx:
            return idx, i+1
    return None, 0

def main():
    if len(sys.argv) < 3:
        print(__doc__); sys.exit(1)
    salida = sys.argv[1]
    total = 0
    with open(salida, 'w', newline='', encoding='utf-8') as out:
        w = csv.writer(out)
        w.writerow(['os'] + CAMPOS)
        for arg in sys.argv[2:]:
            osname, _, path = arg.partition('=')
            if not os.path.isfile(path):
                print(f"  ! {osname}: no existe {path}"); continue
            if path.lower().endswith('.xls'):
                print(f"  ! {osname}: {path} es .xls viejo; guárdalo como .xlsx o .csv"); continue
            filas = leer_csv(path) if path.lower().endswith('.csv') else leer_xlsx(path)
            idx, ini = mapear(filas)
            if not idx:
                print(f"  ! {osname}: no encontré encabezado con 'Section #'"); continue
            def val(fila, campo):
                j = idx.get(campo)
                return (fila[j].strip() if j is not None and j < len(fila) else "")
            n = 0
            for fila in filas[ini:]:
                sid = val(fila, 'section_id')
                if not RE_ID.match(sid):   # solo controles reales (IZ..., E1.C... AIX)
                    continue
                w.writerow([osname] + [val(fila, c) for c in CAMPOS])
                n += 1
            print(f"  {osname}: {n} controles  ({os.path.basename(path)})")
            total += n
    print(f"TOTAL: {total} -> {salida}")

if __name__ == '__main__':
    main()
