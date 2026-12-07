#!/bin/sh
# Shikata · Auditoria de cuentas privilegiadas y vigencias (SOLO LECTURA). Basado en auditoria_escalamiento.sh
# Corre como root (become). POSIX sh: RHEL 5 a 10, no necesita Python en el servidor.
# No modifica nada y no deja archivos (solo un temporal en /dev/shm que se borra al salir).
# Nunca imprime contrasenas ni hashes: de /etc/shadow solo se reporta el estado.
#
# Salida entre ##INICIO## y ##FIN##, una linea por dato, separada por TAB:
#   H  clave  valor                         datos del servidor
#   F  archivo  permisos  dueno  activo  md5  archivos de sudoers
#   G  grupo  gid  miembros                 grupos que aparecen en sudoers
#   U  usuario  uid  gid  shell  shell_valida  origen  contrasena  ult_cambio
#      max_dias  expira  grupos  llaves_ssh  ultimo_login  en_sudoers  gecos  inactivo  aviso  min_dias
#   R  archivo  linea                       reglas de los sudoers activos (para evaluar si sudo -l falla)
#   V  archivo  linea                       linea Begin/version de cada plantilla
#   S  usuario  regla                       salida de sudo -l -U (o __NO__ / __ERROR__)

PATH=/usr/sbin:/usr/bin:/sbin:/bin; export PATH
LC_ALL=C; export LC_ALL
COLUMNS=10000; export COLUMNS

limpia() { printf '%s' "$1" | tr '\t\r\n' '   '; }
h() { printf 'H\t%s\t%s\n' "$1" "$(limpia "$2")"; }

echo "##INICIO##"
if [ "$(id -u)" != "0" ]; then
  printf 'H\terror\tel script no corre como root (%s)\n' "$(id -un)"; echo "##FIN##"; exit 0
fi

TMP=$(mktemp -d /dev/shm/.shikata_acc.XXXXXX 2>/dev/null || mktemp -d /tmp/.shikata_acc.XXXXXX) || { h error "mktemp fallo"; echo "##FIN##"; exit 0; }
trap 'rm -rf "$TMP"' EXIT HUP INT TERM
TO=""; command -v timeout >/dev/null 2>&1 && TO="timeout -k 5 20"
# sudo -l sin terminal: si root tiene la contrasena vencida, sudo intenta pedir el cambio en /dev/tty
# y se queda esperando; en una sesion nueva (setsid) no hay terminal y falla de inmediato
SID=""; command -v setsid >/dev/null 2>&1 && SID="setsid"

# ---------------------------------------------------------------- servidor
h hostname "$(hostname 2>/dev/null)"
h fqdn "$(hostname -f 2>/dev/null)"
h os "$(cat /etc/redhat-release 2>/dev/null || uname -sr)"
h kernel "$(uname -r)"
PY=""
for p in /usr/bin/python3 /usr/libexec/platform-python /usr/bin/python2 /usr/bin/python /usr/local/bin/python3; do
  [ -x "$p" ] && PY="$PY$p=$("$p" -V 2>&1 | awk '{print $2}');"
done
h python "${PY:-ninguno}"
if command -v sudo >/dev/null 2>&1; then SUDO=si; h sudo "$(sudo -V 2>/dev/null | head -1 | awk '{print $NF}')"; else SUDO=no; h sudo "NO_INSTALADO"; fi
h nsswitch_sudoers "$(awk '/^[ \t]*sudoers:/{$1="";print}' /etc/nsswitch.conf 2>/dev/null)"
h sssd "$( (systemctl is-active sssd 2>/dev/null || service sssd status 2>/dev/null | awk '{print $NF}') | head -1)"
# visudo -c: OK o solo las lineas de error (los avisos de alias sin usar no cuentan)
if visudo -c >/dev/null 2>&1; then h visudo_c "OK"; else h visudo_c "ERROR: $(visudo -c 2>&1 | grep -viE 'unused|parsed OK' | tr '\n' ' ' | cut -c1-400)"; fi
h su_solo_wheel "$(grep -Eq '^[ \t]*auth[ \t]+required[ \t]+pam_wheel\.so' /etc/pam.d/su 2>/dev/null && echo si || echo no)"
PRL=$(sshd -T 2>/dev/null | awk '/^permitrootlogin /{print $2}')
[ -n "$PRL" ] || PRL="config:$(awk 'tolower($1)=="permitrootlogin"{print $2; exit}' /etc/ssh/sshd_config 2>/dev/null)"
h permitrootlogin "$PRL"
h logging_secundario "$(ls /etc/profile.d 2>/dev/null | grep -i 'secondary' | tr '\n' ' ')"
h var_log_hist "$( [ -d /var/log/hist ] && echo si || echo no)"
h sfit "$( [ -x /usr/local/sbin/sfit.pl ] && echo si || echo no)"
h plantillas "$(ls /etc/sudoers.d 2>/dev/null | grep -E '^[0-9]{3}_' | tr '\n' ' ')"
h epm "$(rpm -q cyberark-epm >/dev/null 2>&1 && echo si || echo no)"
h epm_policy "$(grep -c epm_policy /etc/sudo.conf 2>/dev/null)"
h hoy_dias "$(( $(date +%s) / 86400 ))"
h pass_max_defs "$(awk '$1=="PASS_MAX_DAYS"{print $2}' /etc/login.defs 2>/dev/null)"

# ---------------------------------------------------------------- archivos de sudoers
INC=$(awk '$1~/^[#@]include$/{print $2}' /etc/sudoers 2>/dev/null | tr '\n' ' ')
INCDIR=$(awk '$1~/^[#@]includedir$/{print $2}' /etc/sudoers 2>/dev/null | tr '\n' ' ')
h sudoers_includedir "${INCDIR:-ninguno}"
ACT="/etc/sudoers"; VISTOS=" /etc/sudoers "
printf 'F\t/etc/sudoers\t%s\t%s\tsi\t%s\n' "$(stat -c '%a' /etc/sudoers 2>/dev/null)" "$(stat -c '%U:%G' /etc/sudoers 2>/dev/null)" "$(md5sum /etc/sudoers 2>/dev/null | cut -c1-32)"
for f in /etc/sudoers.d/* $INC; do
  [ -f "$f" ] || continue
  case "$VISTOS" in *" $f "*) continue ;; esac
  VISTOS="$VISTOS$f "
  b=$(basename "$f"); d=$(dirname "$f"); act=no
  case " $INC " in *" $f "*) act=si ;; esac
  if [ "$act" = no ]; then
    for i in $INCDIR; do
      [ "${i%/}" = "$d" ] || continue
      case "$b" in *.*|*~) ;; *) act=si ;; esac
    done
  fi
  [ "$act" = si ] && ACT="$ACT $f"
  printf 'F\t%s\t%s\t%s\t%s\t%s\n' "$f" "$(stat -c '%a' "$f")" "$(stat -c '%U:%G' "$f")" "$act" "$(md5sum "$f" | cut -c1-32)"
done

# Reglas crudas de los sudoers activos (lineas logicas, sin comentarios) y la version de cada plantilla
for f in $ACT; do
  awk -v f="$f" '{ sub(/\r$/, "") } /\\[ \t]*$/ { sub(/\\[ \t]*$/, ""); b = b $0 " "; next }
    { l = b $0; b = "" } l ~ /^[ \t]*#/ && l !~ /^[ \t]*#include/ { next } l ~ /^[ \t]*$/ { next }
    { gsub(/\t/, " ", l); print "R\t" f "\t" substr(l, 1, 2000) }' "$f" 2>/dev/null
  v=$(grep -m1 -iE 'Begin.*(Ver|Version)' "$f" 2>/dev/null | tr '\t' ' ' | cut -c1-200)
  [ -n "$v" ] && printf 'V\t%s\t%s\n' "$f" "$v"
done

# Usuarios y grupos que nombran los sudoers activos (u nombre / g grupo / a regla para ALL)
# shellcheck disable=SC2086
awk '
  { sub(/\r$/, "") }
  /\\[ \t]*$/ { sub(/\\[ \t]*$/, ""); buf = buf $0 " "; next }
  { l = buf $0; buf = "" }
  l ~ /^[ \t]*#/ || l ~ /^[ \t]*$/ || l ~ /^[ \t]*@include/ { next }
  { sub(/#.*/, "", l) }
  l ~ /^[ \t]*(Defaults|Cmnd_Alias|Host_Alias|Runas_Alias)/ { next }
  l ~ /^[ \t]*User_Alias/ {
    concede = 1; sub(/^[ \t]*User_Alias[ \t]+/, "", l); n = split(l, defs, ":")
    for (k = 1; k <= n; k++) { d = defs[k]; sub(/^[^=]*=/, "", d); emit(d) }
    next }
  index(l, "=") > 0 {
    u = substr(l, 1, index(l, "=") - 1); sub(/[ \t]*$/, "", u); sub(/[^ \t,]+$/, "", u)
    # una regla "ALL ALL=" solo cuenta si concede algo (no si son solo negaciones, como !SUDOSUDO)
    r = substr(l, index(l, "=") + 1); gsub(/\([^)]*\)/, "", r); gsub(/[A-Z_]+:/, "", r)
    concede = 0; nq = split(r, q, ",")
    for (k = 1; k <= nq; k++) { gsub(/^[ \t]+|[ \t]+$/, "", q[k]); if (q[k] != "" && q[k] !~ /^!/) concede = 1 }
    emit(u) }
  function emit(s,   m, j, t) {
    m = split(s, p, ",")
    for (j = 1; j <= m; j++) {
      t = p[j]; gsub(/^[ \t]+|[ \t]+$/, "", t); sub(/^!/, "", t)
      if (t == "") continue
      if (t == "ALL") { if (concede) print "a ALL"; continue }
      if (t ~ /^%/) { sub(/^%:?/, "", t); print "g " t; continue }
      if (t ~ /^[A-Z][A-Z0-9_]*$/ || t ~ /^[#+]/) continue
      if (t ~ /^[A-Za-z_][A-Za-z0-9_.@-]*[$]?$/) print "u " t } }
' $ACT 2>/dev/null | sort -u > "$TMP/principales"
h regla_para_todos "$(grep -q '^a ALL' "$TMP/principales" && echo si || echo no)"

: > "$TMP/cand"
for g in $(awk '$1=="g"{print $2}' "$TMP/principales"); do
  ge=$(getent group "$g" 2>/dev/null)
  gid=$(printf '%s' "$ge" | cut -d: -f3)
  mem=$(printf '%s' "$ge" | cut -d: -f4)
  [ -n "$gid" ] && prim=$(awk -F: -v g="$gid" '$4==g{printf "%s,", $1}' /etc/passwd) || prim=""
  printf 'G\t%s\t%s\t%s\n' "$g" "${gid:-NO_EXISTE}" "$(limpia "$mem${mem:+,}$prim" | sed 's/,$//')"
  printf '%s\n' "$mem" "$prim" | tr ',' '\n' | sed '/^$/d' | sed 's/$/ grupo/' >> "$TMP/cand"
done
awk '$1=="u"{print $2 " directo"}' "$TMP/principales" >> "$TMP/cand"

# Usuarios locales con shell valida o UID 0
grep -vE '^[ \t]*(#|$)' /etc/shells 2>/dev/null | grep -vE '(nologin|false)$' > "$TMP/shells"
[ -s "$TMP/shells" ] || printf '/bin/sh\n/bin/bash\n/usr/bin/sh\n/usr/bin/bash\n' > "$TMP/shells"
awk -F: 'NR==FNR{s[$0]=1; next} ($3==0 || ($7 in s)){print $1 " local"}' "$TMP/shells" /etc/passwd >> "$TMP/cand"

# ---------------------------------------------------------------- usuarios
for u in $(awk '{print $1}' "$TMP/cand" | sort -u); do
  via=$(awk -v u="$u" '$1==u && $2!="local"{print $2}' "$TMP/cand" | sort -u | tr '\n' '+' | sed 's/+$//')
  pw=$(getent passwd "$u" 2>/dev/null | head -1)
  if [ -z "$pw" ]; then
    printf 'U\t%s\t\t\t\t\tNO_EXISTE\t\t\t\t\t\t\t\t%s\t\n' "$u" "${via:-no}"
    continue
  fi
  uid=$(printf '%s' "$pw" | cut -d: -f3); gid=$(printf '%s' "$pw" | cut -d: -f4)
  gecos=$(printf '%s' "$pw" | cut -d: -f5); home=$(printf '%s' "$pw" | cut -d: -f6); sh=$(printf '%s' "$pw" | cut -d: -f7)
  grep -qx "$sh" "$TMP/shells" && shv=si || shv=no
  grep -q "^$u:" /etc/passwd && org=local || org=externo
  sd=$(awk -F: -v u="$u" '$1==u{print; exit}' /etc/shadow 2>/dev/null)
  if [ -z "$sd" ]; then est=SIN_SHADOW; lc=""; mx=""; ex=""; mn=""; wn=""; ina=""""
  else
    est=$(printf '%s' "$sd" | awk -F: '{ if ($2=="") print "VACIA"; else if ($2 ~ /^[!*]/) print "BLOQUEADA"; else print "ACTIVA" }')
    lc=$(printf '%s' "$sd" | cut -d: -f3); mx=$(printf '%s' "$sd" | cut -d: -f5); ex=$(printf '%s' "$sd" | cut -d: -f8)
    mn=$(printf '%s' "$sd" | cut -d: -f4); wn=$(printf '%s' "$sd" | cut -d: -f6); ina=$(printf '%s' "$sd" | cut -d: -f7)
  fi
  grp=$(id -Gn "$u" 2>/dev/null | tr ' ' ',')
  ks=0
  for k in "$home/.ssh/authorized_keys" "$home/.ssh/authorized_keys2"; do
    [ -f "$k" ] && ks=$((ks + $(grep -cvE '^[ \t]*(#|$)' "$k" 2>/dev/null)))
  done
  if command -v lastlog >/dev/null 2>&1; then ll=$(lastlog -u "$u" 2>/dev/null | tail -n +2 | awk '{$1=""; sub(/^ +/,""); print}')
  elif command -v lastlog2 >/dev/null 2>&1; then ll=$(lastlog2 -u "$u" 2>/dev/null | tail -n +2 | awk '{$1=""; sub(/^ +/,""); print}')
  else ll="N/D"; fi
  printf 'U\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\n' "$u" "$uid" "$gid" "$sh" "$shv" "$org" "$est" \
    "$lc" "$mx" "$ex" "$grp" "$ks" "$(limpia "$ll")" "${via:-no}" "$(limpia "$gecos")" "$ina" "$wn" "$mn"

  [ "$SUDO" = si ] || continue
  $SID $TO sudo -l -U "$u" </dev/null 2>&1 | cat | awk -v u="$u" '
    { sub(/\r$/, "") }
    /may run the following commands/ { on = 1; visto = 1; next }
    /is not allowed to run sudo/ { print "S\t" u "\t__NO__"; visto = 1; next }
    on && /^[ \t]+\(/ { if (c != "") print "S\t" u "\t" c; c = $0; sub(/^[ \t]+/, "", c); next }
    on && /^[ \t]+[^ \t]/ && c != "" { l = $0; sub(/^[ \t]+/, "", l); c = c " " l; next }
    on && /^[^ \t]/ { if (c != "") print "S\t" u "\t" c; c = ""; on = 0 }
    !visto && primera == "" && NF { primera = substr($0, 1, 200) }
    END { if (c != "") print "S\t" u "\t" c; if (!visto) print "S\t" u "\t__ERROR__ " primera }'
done

echo "##FIN##"
