#!/usr/bin/env bash
# Shikata · librerías de terceros (el equivalente a «mvn» del proyecto).
#
# Shikata funciona SIN internet: todo lo que el navegador carga está en public/vendor/ (dentro del proyecto)
# y todo lo de Python se instala desde requirements/ (o desde vendor/wheels/ en un servidor sin internet).
# node/npm solo hacen falta en la máquina de quien MANTIENE el proyecto, no en el servidor donde corre Shikata.
#
#   bin/librerias.sh verificar     ¿está todo lo necesario dentro del proyecto? (no usa internet; lo corre cualquiera)
#   bin/librerias.sh revisar       vulnerabilidades y versiones nuevas (npm audit/outdated, pip-audit)  · requiere internet
#   bin/librerias.sh actualizar    sube parches y menores dentro de la versión mayor fijada en package.json,
#                                  copia a public/vendor/, rehace public/vendor/VERSIONES.json y revisa  · requiere internet
#   bin/librerias.sh copiar        solo copia node_modules → public/vendor/ (después de un «npm install» a mano)
#   bin/librerias.sh wheels        descarga a vendor/wheels/ los paquetes de Python para instalar sin internet  · requiere internet
#
# Cambiar de versión MAYOR (ej. jQuery 3 → 4, DataTables 2 → 3) es a propósito: se edita package.json, se corre
# «actualizar» y se prueba la app completa antes de publicar.
set -euo pipefail
cd "$(dirname "$0")/.."
RAIZ=$PWD
V=public/vendor
N=node_modules

# Redes con inspección TLS: node y pip usan el almacén de CAs del sistema
CA=/etc/ssl/certs/ca-certificates.crt; [ -f "$CA" ] || CA=/etc/pki/tls/certs/ca-bundle.crt
[ -f "$CA" ] && export NODE_EXTRA_CA_CERTS="$CA" PIP_CERT="$CA" REQUESTS_CA_BUNDLE="$CA" SSL_CERT_FILE="$CA"

# origen (en node_modules) → destino (en public/vendor). Lo que no esté aquí no se publica.
ARCHIVOS=(
  "bootstrap/dist/js/bootstrap.bundle.min.js            bootstrap/bootstrap.bundle.min.js"
  "bootstrap/LICENSE                                     bootstrap/LICENSE"
  "jquery/dist/jquery.min.js                             jquery/jquery.min.js"
  "jquery/LICENSE.txt                                    jquery/LICENSE"
  "bootstrap-icons/font/bootstrap-icons.min.css          bootstrap-icons/bootstrap-icons.min.css"
  "bootstrap-icons/font/fonts/bootstrap-icons.woff2      bootstrap-icons/fonts/bootstrap-icons.woff2"
  "bootstrap-icons/font/fonts/bootstrap-icons.woff       bootstrap-icons/fonts/bootstrap-icons.woff"
  "bootstrap-icons/LICENSE                               bootstrap-icons/LICENSE"
  "overlayscrollbars/browser/overlayscrollbars.browser.es6.min.js  overlayscrollbars/overlayscrollbars.browser.es6.min.js"
  "overlayscrollbars/styles/overlayscrollbars.min.css    overlayscrollbars/overlayscrollbars.min.css"
  "admin-lte/dist/css/adminlte.min.css                   adminlte/css/adminlte.min.css"
  "admin-lte/dist/js/adminlte.min.js                     adminlte/js/adminlte.min.js"
  "admin-lte/LICENSE                                     adminlte/LICENSE"
  "datatables.net/js/dataTables.min.js                   datatables/dataTables.min.js"
  "datatables.net-bs5/js/dataTables.bootstrap5.min.js    datatables/dataTables.bootstrap5.min.js"
  "datatables.net-bs5/css/dataTables.bootstrap5.min.css  datatables/dataTables.bootstrap5.min.css"
  "datatables.net/License.txt                            datatables/LICENSE"
  "@fontsource/inter/LICENSE                             fuentes/LICENSE-Inter"
  "@fontsource/jetbrains-mono/LICENSE                    fuentes/LICENSE-JetBrainsMono"
)
# Fuentes: familia, paquete, pesos (solo alfabetos latino y latino extendido: español, portugués, inglés…)
FUENTES=("Inter @fontsource/inter 400,500,600,700,800,900" "JetBrains Mono @fontsource/jetbrains-mono 400,500,600,700")

py() { python3 - "$@"; }

copiar() {
  [ -d "$N" ] || { echo "Falta node_modules: corre «npm ci» (o «bin/librerias.sh actualizar»)." >&2; exit 1; }
  local tmp; tmp=$(mktemp -d "$RAIZ/storage/vendor_nuevo.XXXX")
  for l in "${ARCHIVOS[@]}"; do
    read -r o d <<<"$l"
    [ -f "$N/$o" ] || { echo "✖ No existe $N/$o (¿cambió la estructura del paquete?)" >&2; rm -rf "$tmp"; exit 1; }
    mkdir -p "$tmp/$(dirname "$d")"; cp "$N/$o" "$tmp/$d"
  done
  # quita las referencias a .map (no se publican)
  sed -i -E 's#/[*/]+[#@] sourceMappingURL=[^ *]*( *\*/)?##' "$tmp"/adminlte/css/*.css "$tmp"/adminlte/js/*.js 2>/dev/null || true
  # Fuentes: un fuentes.css propio con los @font-face de fontsource, apuntando a los woff2 copiados
  mkdir -p "$tmp/fuentes"
  py "$N" "$tmp/fuentes" "${FUENTES[@]}" <<'EOF'
import os, re, shutil, sys
n, dst, specs = sys.argv[1], sys.argv[2], sys.argv[3:]
out = ['/* Generado por bin/librerias.sh desde @fontsource (OFL-1.1). No editar a mano. */']
for spec in specs:
    fam, rest = spec.rsplit(' ', 2)[0], spec.rsplit(' ', 2)[1:]
    paq, pesos = rest
    for w in pesos.split(','):
        css = open(os.path.join(n, paq, w + '.css'), encoding='utf-8').read()
        for nombre, cuerpo in re.findall(r'/\* (\S+) \*/\s*(@font-face \{.*?\})', css, re.S):
            if not re.search(r'-latin(-ext)?-\d+-normal$', nombre): continue
            woff2 = re.search(r'url\(\./files/([^)]+\.woff2)\)', cuerpo).group(1)
            shutil.copy(os.path.join(n, paq, 'files', woff2), os.path.join(dst, woff2))
            cuerpo = re.sub(r'src:[^;]+;', "src: url(./%s) format('woff2');" % woff2, cuerpo)
            out.append(cuerpo)
open(os.path.join(dst, 'fuentes.css'), 'w', encoding='utf-8').write('\n'.join(out) + '\n')
EOF
  # Manifiesto: versión, licencia y huella SHA-256 de cada archivo (lo revisa «verificar»)
  py "$N" "$tmp" <<'EOF'
import hashlib, json, os, sys
n, dst = sys.argv[1], sys.argv[2]
lock = json.load(open('package-lock.json')) if os.path.exists('package-lock.json') else {'packages': {}}
paq = {k.split('node_modules/', 1)[1]: {'version': v.get('version'), 'licencia': v.get('license')} for k, v in lock['packages'].items() if k.startswith('node_modules/')}
arch = {}
for raiz, _, fs in os.walk(dst):
    for f in sorted(fs):
        p = os.path.join(raiz, f); r = os.path.relpath(p, dst)
        if r == 'VERSIONES.json': continue
        arch[r] = hashlib.sha256(open(p, 'rb').read()).hexdigest()
json.dump({'paquetes': dict(sorted(paq.items())), 'archivos': dict(sorted(arch.items()))}, open(os.path.join(dst, 'VERSIONES.json'), 'w'), indent=1, ensure_ascii=False)
EOF
  rm -rf "$V.anterior"; [ -d "$V" ] && mv "$V" "$V.anterior"; mv "$tmp" "$V"; rm -rf "$V.anterior"
  echo "✔ public/vendor/ actualizado ($(find "$V" -type f | wc -l) archivos, $(du -sh "$V" | cut -f1))."
}

verificar() {
  local mal=0
  echo "== Librerías web (public/vendor)"
  py "$V" <<'EOF' || mal=1
import hashlib, json, os, sys
v = sys.argv[1]
try: m = json.load(open(os.path.join(v, 'VERSIONES.json')))
except Exception as e: print('  ✖ falta public/vendor/VERSIONES.json:', e); sys.exit(1)
malos = [f for f, h in m['archivos'].items() if not os.path.isfile(os.path.join(v, f)) or hashlib.sha256(open(os.path.join(v, f), 'rb').read()).hexdigest() != h]
for p, d in m['paquetes'].items(): print('  · %-28s %-10s %s' % (p, d['version'], d['licencia']))
if malos: print('  ✖ archivos que faltan o cambiaron:', ', '.join(malos)); sys.exit(1)
print('  ✔ %d archivos completos y sin modificar' % len(m['archivos']))
EOF
  echo "== Nada se carga desde internet"
  local ext
  ext=$(grep -rnoE "<(script|link)[^>]+(src|href)=\"(https?:)?//[^\"]+" app/Views public/*.php 2>/dev/null | grep -v 'rel="noopener' || true)
  ext+=$(grep -rnoE "@import +url\((https?:)?//|url\((\"|')?https?://" public/assets public/vendor 2>/dev/null || true)
  if [ -n "$ext" ]; then echo "  ✖ hay recursos externos:"; echo "$ext" | sed 's/^/    /'; mal=1; else echo "  ✔ ninguna vista ni hoja de estilos usa CDNs"; fi
  echo "== Programas del servidor de Shikata"
  local php_v; php_v=$(php -r 'echo PHP_VERSION;' 2>/dev/null || echo 0)
  if php -r 'exit(version_compare(PHP_VERSION, "8.2", ">=") ? 0 : 1);' 2>/dev/null; then echo "  ✔ PHP $php_v"; else echo "  ✖ PHP 8.2 o superior (hay: $php_v)"; mal=1; fi
  for x in pdo_sqlite sqlite3 mbstring curl openssl sodium zip xml dom fileinfo; do php -m 2>/dev/null | grep -qix "$x" && echo "  ✔ php-$x" || { echo "  ✖ falta la extensión de PHP $x"; mal=1; }; done
  command -v python3 >/dev/null && echo "  ✔ $(python3 --version)" || { echo "  ✖ falta python3"; mal=1; }
  for e in .venv/bin/ansible-playbook .venv-csd/bin/ansible-playbook; do [ -x "$e" ] && echo "  ✔ $e ($("$e" --version 2>/dev/null | head -1 | grep -oE '[0-9]+\.[0-9]+\.[0-9]+'))" || { echo "  ✖ falta $e → bin/instalar_ansible.sh"; mal=1; }; done
  .venv/bin/python -c 'import fpdf' 2>/dev/null && echo "  ✔ fpdf2 (reportes PDF)" || { echo "  ✖ falta fpdf2 → bin/instalar_ansible.sh"; mal=1; }
  [ -f resources/fuentes_pdf/DejaVuSans.ttf ] && echo "  ✔ fuentes de los PDF" || { echo "  ✖ faltan resources/fuentes_pdf/*.ttf"; mal=1; }
  command -v sshpass >/dev/null || [ -x .venv-csd/bin/sshpass ] && echo "  ✔ sshpass" || echo "  ⚠ sin sshpass: la medición CSD con usuario y contraseña no funciona (dnf/apt install sshpass)"
  if command -v openssl >/dev/null; then
    ov=$(openssl version | awk '{print $2}')
    if openssl list -kem-algorithms 2>/dev/null | grep -qi ML-KEM-768 && openssl list -signature-algorithms 2>/dev/null | grep -qi ML-DSA-65; then echo "  ✔ openssl $ov con ML-KEM-768 y ML-DSA-65 (respaldos y firmas postcuánticos)"
    else echo "  ⚠ openssl $ov sin ML-KEM/ML-DSA: respaldos y firmas quedan solo clásicos (X25519/Ed25519); instala OpenSSL 3.5 o más nuevo"; fi
  else echo "  ⚠ sin openssl: respaldos y firmas quedan solo clásicos (X25519/Ed25519)"; fi
  command -v ssh >/dev/null && echo "  ✔ ssh" || { echo "  ✖ falta el cliente ssh (openssh-clients)"; mal=1; }
  command -v gcloud >/dev/null || [ -x "$HOME/google-cloud-sdk/bin/gcloud" ] && echo "  ✔ gcloud (opcional, solo Google Cloud)" || echo "  · gcloud no instalado (opcional, solo para Google Cloud)"
  crontab -l 2>/dev/null | grep -q 'bin/programador.php' && echo "  ✔ programador en el crontab" || echo "  ⚠ el programador no está en el crontab (ver Ayuda → Programaciones)"
  [ $mal = 0 ] && echo "LISTO: Shikata tiene todo lo que necesita." || { echo "FALTAN cosas (arriba con ✖)."; return 1; }
}

revisar() {
  echo "== Librerías web: vulnerabilidades (npm audit)"
  npm audit --omit=optional || true
  echo "== Librerías web: versiones nuevas (npm outdated; «Latest» con otra versión mayor = cambio a propósito)"
  npm outdated || true
  for e in .venv .venv-csd; do
    [ -x "$e/bin/python" ] || continue
    echo "== Python ($e): vulnerabilidades (pip-audit)"
    [ -x "$e/bin/pip-audit" ] || "$e/bin/pip" install -q pip-audit
    "$e/bin/pip-audit" --progress-spinner off || true
    echo "== Python ($e): versiones nuevas"
    "$e/bin/pip" list --outdated --exclude pip --exclude pip-audit 2>/dev/null || true
  done
}

actualizar() {
  command -v npm >/dev/null || { echo "Hace falta node/npm en esta máquina (solo para mantener el proyecto)." >&2; exit 1; }
  npm update --no-fund --loglevel=error
  copiar
  echo "Ahora: prueba la app, corre «bin/librerias.sh verificar» y publica public/vendor/, package.json y package-lock.json juntos."
  revisar
}

wheels() {
  # Para instalar en un servidor SIN internet: corre esto en una máquina CON internet y la MISMA versión de Python
  # y sistema que el servidor (o indícala: PY_VER=3.12 PLAT=manylinux2014_x86_64 bin/librerias.sh wheels), copia el
  # proyecto completo al servidor y ahí corre bin/instalar_ansible.sh (detecta vendor/wheels/ y no sale a internet).
  local extra=()
  [ -n "${PY_VER:-}" ] && extra+=(--python-version "$PY_VER" --only-binary=:all:)
  [ -n "${PLAT:-}" ] && extra+=(--platform "$PLAT")
  local pip=(python3 -m pip); [ -x .venv/bin/pip ] && pip=(.venv/bin/pip)
  "${pip[@]}" --version >/dev/null 2>&1 || { echo "Hace falta pip (corre primero bin/instalar_ansible.sh o instala python3-pip)." >&2; exit 1; }
  mkdir -p vendor/wheels
  for r in requirements/shikata.txt requirements/csd.txt; do "${pip[@]}" download -q -d vendor/wheels -r "$r" "${extra[@]}"; done
  "${pip[@]}" download -q -d vendor/wheels pip "${extra[@]}"
  echo "✔ $(ls vendor/wheels | wc -l) paquetes en vendor/wheels ($(du -sh vendor/wheels | cut -f1))"
}

case "${1:-verificar}" in
  verificar) verificar ;; revisar) revisar ;; actualizar) actualizar ;; copiar) copiar ;; wheels) wheels ;;
  *) sed -n '2,20p' "$0"; exit 1 ;;
esac
