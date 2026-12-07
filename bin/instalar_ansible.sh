#!/usr/bin/env bash
# Shikata · instala lo de Python DENTRO del proyecto (.venv y .venv-csd), sin tocar el Python del sistema.
#   .venv      ansible-core 2.20 (todas las corridas) + fpdf2 (reportes PDF)          → requirements/shikata.txt
#   .venv-csd  ansible-core 2.16 (medición CSD: habla con Python 2.7/3.6 de RHEL 7/8) → requirements/csd.txt
#
# CON internet: descarga de PyPI las versiones fijas de requirements/.
# SIN internet: si existe vendor/wheels/ (lo arma «bin/librerias.sh wheels» en una máquina con internet y el mismo
#               Python/sistema), instala solo desde ahí (--no-index): no sale a la red.
# Requiere python3 con venv (Debian/Ubuntu: apt install python3-venv; RHEL: viene con python3).
set -euo pipefail
cd "$(dirname "$0")/.."

CA=/etc/ssl/certs/ca-certificates.crt; [ -f "$CA" ] || CA=/etc/pki/tls/certs/ca-bundle.crt
[ -f "$CA" ] && export PIP_CERT="$CA"   # redes con inspección TLS

ORIGEN=()
if [ -d vendor/wheels ] && ls vendor/wheels/*.whl >/dev/null 2>&1; then
  ORIGEN=(--no-index --find-links vendor/wheels)
  echo "Instalando SIN internet desde vendor/wheels/ ($(ls vendor/wheels | wc -l) paquetes)"
fi

instalar() {   # instalar <venv> <requirements>
  local e=$1 r=$2
  if [ ! -x "$e/bin/python" ]; then
    python3 -m venv "$e" 2>/dev/null || { rm -rf "$e"; echo "Falta python3-venv (Debian/Ubuntu: sudo apt install python3-venv)." >&2; exit 1; }
  fi
  "$e/bin/pip" install -q "${ORIGEN[@]}" --upgrade pip || true   # sin internet y sin wheel de pip: se queda el que trae venv
  "$e/bin/pip" install -q "${ORIGEN[@]}" -r "$r"
  echo "✔ $e: $("$e/bin/ansible-playbook" --version | head -1)"
}

instalar .venv requirements/shikata.txt
.venv/bin/python -c 'import fpdf; print("✔ fpdf2", fpdf.__version__, "(reportes PDF)")'
instalar .venv-csd requirements/csd.txt

# sshpass: lo usa Ansible para entrar con usuario y contraseña en la medición CSD. Es un programa del sistema.
if command -v sshpass >/dev/null; then
  ln -sf "$(command -v sshpass)" .venv-csd/bin/sshpass; echo "✔ sshpass $(command -v sshpass)"
elif [ ! -x .venv-csd/bin/sshpass ]; then
  echo "⚠ Falta sshpass (RHEL: dnf install sshpass · Debian/Ubuntu: apt install sshpass). Sin él la CSD con contraseña no funciona; con llave SSH sí."
fi
echo "Listo. Revisa todo con: bin/librerias.sh verificar"
