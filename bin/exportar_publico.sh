#!/usr/bin/env bash
# Builds a clean copy of Shikata for publishing (no data, no secrets, no proprietary material)
# and refuses to finish if it finds anything that looks private.
#   bin/exportar_publico.sh <destination dir>
# Private patterns (customer names, host prefixes…) go in ~/.config/shikata/fugas.txt, one regex per line,
# so they never end up in the repository themselves.
set -euo pipefail
cd "$(dirname "$0")/.."
DEST="${1:?Usage: bin/exportar_publico.sh <destination>}"
mkdir -p "$DEST"

rsync -a --delete \
  --exclude='/.git/' --exclude='/storage/' --exclude='/node_modules/' --exclude='/vendor/wheels/' \
  --exclude='/.venv/' --exclude='/.venv-csd/' --exclude='__pycache__/' --exclude='*.pyc' \
  --exclude='*.run.py' --exclude='sfit.pl' --exclude='/csd/' --exclude='/~/' \
  --exclude='*.bak*' --exclude='*.orig' --exclude='*.db' --exclude='*.shkkey' \
  ./ "$DEST/"
mkdir -p "$DEST/storage" && touch "$DEST/storage/.gitkeep"

mal=0
revisa() {   # revisa <description> <grep -E pattern>
  local r; r=$(grep -rIinE "$2" "$DEST" --exclude-dir=.git --exclude-dir=vendor 2>/dev/null | grep -v '/public/vendor/' || true)
  if [ -n "$r" ]; then echo "✖ $1:"; echo "$r" | cut -c1-200 | head -20; mal=1; fi
}
revisa "private keys / tokens" 'BEGIN (RSA |EC |DSA )?PRIVATE KEY-----[A-Za-z0-9+/=]|AKIA[0-9A-Z]{16}|ghp_[A-Za-z0-9]{30,}|xox[bpa]-[0-9A-Za-z-]+'
# private IPs other than the documented examples
IPS=$(grep -rIohE '\b(10\.[0-9]+\.[0-9]+\.[0-9]+|172\.(1[6-9]|2[0-9]|3[01])\.[0-9]+\.[0-9]+|192\.168\.[0-9]+\.[0-9]+)\b' "$DEST" --exclude-dir=.git 2>/dev/null \
      | grep -vE '^(10\.0\.0\.1|10\.0\.10\.21|10\.0\.20\.15)$' | sort -u || true)
[ -n "$IPS" ] && { echo "✖ private IPs:"; echo "$IPS" | head -20; mal=1; }
LISTA="${SHIKATA_FUGAS:-$HOME/.config/shikata/fugas.txt}"
if [ -f "$LISTA" ]; then
  while IFS= read -r p; do [ -n "$p" ] && [ "${p:0:1}" != "#" ] && revisa "private pattern «$p»" "$p"; done < "$LISTA"
else
  echo "· no $LISTA: only generic checks ran (add your customer names / host prefixes there)"
fi
for f in "$DEST/csd" "$DEST/storage/atalaya.db"; do [ -e "$f" ] && { echo "✖ must not be published: $f"; mal=1; }; done
find "$DEST" -name 'sfit.pl' -o -name 'csd_agreed.json' | grep -q . && { echo "✖ proprietary file present"; mal=1; }

[ $mal -eq 0 ] && echo "✔ clean export in $DEST ($(du -sh "$DEST" --exclude=.git | cut -f1))" || { echo "✖ export NOT clean: fix and run again"; exit 1; }
