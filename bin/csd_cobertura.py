#!/usr/bin/env python3
"""IDs del CSD que csd_normalize.py sabe mapear (revisión automática), por versión. Uso: csd_cobertura.py <ruta a csd_normalize.py>
Además cuenta las revisiones nativas de RHEL 10 (tasks/rhel10.yml), que salen con su ID IZ2.C.* sin pasar por RULES."""
import importlib.util, json, os, re, sys
spec = importlib.util.spec_from_file_location("csd_normalize", sys.argv[1])
mod = importlib.util.module_from_spec(spec)
spec.loader.exec_module(mod)
out = {}
for _rx, m in mod.RULES:
    for ver, v in m.items():
        for i in ([v] if isinstance(v, str) else list(v or [])):
            out.setdefault(str(ver), set()).add(i)
r10 = os.path.join(os.path.dirname(os.path.dirname(os.path.abspath(sys.argv[1]))), "tasks", "rhel10.yml")
if os.path.isfile(r10):
    txt = open(r10, encoding="utf-8").read()
    ids = set(re.findall(r"IZ2\.C\.\d+(?:\.\d+)*", txt))
    bucle = False   # entradas abreviadas de los «for e in … ; do»: 1.1.1.1:cramfs, '5.1.6|ciphers…'
    for l in txt.splitlines():
        if re.search(r"\bfor e in\b", l): bucle = True
        if bucle:
            ids |= {"IZ2.C." + x for x in re.findall(r"(?<![\w.])'?(\d+(?:\.\d+)+)[:|]", l)}
            if not l.rstrip().endswith("\\"): bucle = False
    out.setdefault("10", set()).update(ids)
# Con mapa (files/mapa.json), los IDs de referencia se traducen a los del CSD evaluado
mp = os.path.join(os.path.dirname(os.path.abspath(sys.argv[1])), "mapa.json")
if os.path.isfile(mp):
    m = json.load(open(mp, encoding="utf-8"))
    out = {k: {x for i in v for x in m.get(k, {}).get(i, [])} for k, v in out.items()}
    for k, d in m.items():   # entradas por título («re:…»)
        out.setdefault(k, set()).update(x for kk, v in d.items() if kk.startswith("re:") for x in v)
print(json.dumps({k: sorted(v) for k, v in out.items()}))
