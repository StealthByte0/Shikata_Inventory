# Shikata: SOLO LECTURA. Sin Python en el destino (sirve de RHEL 6 a 10). Cada línea: ATL_clave=valor
r() { [ -r "$1" ] && head -1 "$1" 2>/dev/null | tr -d '\r'; }
echo "ATL_hostname=$(hostname -s 2>/dev/null || hostname)"
echo "ATL_fqdn=$(hostname -f 2>/dev/null)"
echo "ATL_ips=$( (ip -4 -o addr show 2>/dev/null | awk '{print $4}' | cut -d/ -f1 | grep -v '^127\.' ) | tr '\n' ' ')"
if [ -r /etc/os-release ]; then . /etc/os-release; echo "ATL_distro=$ID"; echo "ATL_version=$VERSION_ID"; echo "ATL_so=$PRETTY_NAME"
else echo "ATL_so=$(r /etc/redhat-release)"; echo "ATL_version=$(sed 's/[^0-9.]//g' /etc/redhat-release 2>/dev/null)"; fi
echo "ATL_redhat_release=$(r /etc/redhat-release)"
echo "ATL_kernel=$(uname -r)"
echo "ATL_arquitectura=$(uname -m)"
echo "ATL_python=$( (python3 -V 2>&1 || /usr/libexec/platform-python -V 2>&1 || python -V 2>&1) | head -1 | awk '{print $2}')"
echo "ATL_selinux=$(getenforce 2>/dev/null)"
echo "ATL_zona_horaria=$( (timedatectl 2>/dev/null | awk -F': ' '/Time zone/{print $2}' | awk '{print $1}') ; [ -r /etc/sysconfig/clock ] && sed -n 's/^ZONE=//p' /etc/sysconfig/clock | tr -d '"')"
U=$(r /sys/class/dmi/id/product_uuid); [ -z "$U" ] && U=$(dmidecode -s system-uuid 2>/dev/null | grep -v '^#' | head -1)
echo "ATL_uuid=$U"
echo "ATL_machine_id=$(r /etc/machine-id)"
echo "ATL_fabricante=$(r /sys/class/dmi/id/sys_vendor)"
echo "ATL_modelo=$(r /sys/class/dmi/id/product_name)"
echo "ATL_serie=$(r /sys/class/dmi/id/product_serial)"
echo "ATL_cpu=$(grep -c ^processor /proc/cpuinfo)"
echo "ATL_ram_mb=$(awk '/^MemTotal/{print int($2/1024)}' /proc/meminfo)"
echo "ATL_swap_mb=$(awk '/^SwapTotal/{print int($2/1024)}' /proc/meminfo)"
echo "ATL_arranque=$(uptime -s 2>/dev/null || who -b 2>/dev/null | awk '{print $3" "$4}')"
command -v rpm >/dev/null 2>&1 && echo "ATL_ultimo_parche=$(rpm -qa --qf '%{INSTALLTIME}\n' 2>/dev/null | sort -n | tail -1)"
# --- Clusters (solo lectura) ---
T() { timeout 20 "$@" 2>/dev/null; }
for s in corosync pacemaker; do echo "ATL_svc_$s=$(systemctl is-active $s 2>/dev/null)"; done
CC=/etc/corosync/corosync.conf
if [ -e $CC ]; then
  echo "ATL_pcs_conf=1"
  if [ -r $CC ]; then
    echo "ATL_pcs_nombre=$(awk '/cluster_name/{print $2; exit}' $CC)"
    echo "ATL_pcs_nodos=$(awk '/^[[:space:]]*node[[:space:]]*\{/{inn=1;n="";a="";next} inn&&/^[[:space:]]*name:/{n=$2} inn&&/ring0_addr:/{a=$2} inn&&/\}/{print (n!=""?n:a);inn=0}' $CC | tr '\n' ' ')"
  fi
  M=$(T crm_mon -1)
  if [ -n "$M" ]; then
    echo "ATL_pcs_estado=1"
    echo "ATL_pcs_online=$(echo "$M" | sed -n 's/.*Online: \[ \(.*\) \].*/\1/p' | head -1)"
    echo "ATL_pcs_offline=$(echo "$M" | sed -n 's/.*OFFLINE: \[ \(.*\) \].*/\1/p' | head -1)"
    echo "ATL_pcs_standby=$(echo "$M" | grep -ci 'standby')"
    echo "ATL_pcs_unclean=$(echo "$M" | grep -c 'UNCLEAN')"
    echo "ATL_pcs_fallas=$(echo "$M" | grep -cE 'FAILED|Failed Resource|Failed Actions')"
    echo "ATL_pcs_detenidos=$(echo "$M" | grep -cE '\bStopped\b')"
    echo "ATL_pcs_mant=$(echo "$M" | grep -ci 'maintenance')"
    # Estado por nodo (standby, UNCLEAN, maintenance…): "nodo=estado;…"
    echo "ATL_pcs_nodest=$(echo "$M" | sed -n 's/^[[:space:]*]*Node \([^:]*\): \(.*\)$/\1=\2/p' | tr '\n' ';')"
    # Recursos: "grupo|recurso|tipo|estado|nodos;…" (los clones: grupo=clone)
    echo "ATL_pcs_rsc=$(echo "$M" | awk '
      /^Failed|^Pending|^Inactive/ {fin=1} fin {next}
      /Resource Group: / {g=$0; sub(/.*Resource Group: /,"",g); sub(/:.*$/,"",g); next}
      /Resource Group: |Clone Set: |Promotable|Master\/Slave/ {g=""}
      /Clone Set: |Promotable|Master\/Slave/ {c=$0; sub(/.*(Clone Set|Set): /,"",c); sub(/ .*$/,"",c); sub(/:$/,"",c); cl=1; next}
      cl && /(Started|Promoted|Unpromoted|Masters|Slaves|Stopped): \[/ {st=$0; sub(/^[[:space:]*]*/,"",st); e=st; sub(/:.*/,"",e); n=st; sub(/.*\[ */,"",n); sub(/ *\].*/,"",n); printf "clone|%s|clone|%s|%s;", c, e, n; next}
      /\((ocf|stonith|systemd|lsb)[^)]*\)/ {cl=0; match($0,/^[[:space:]]*/); if (RLENGTH<=3) g="";
        l=$0; sub(/^[[:space:]*]*/,"",l); r=l; sub(/[[:space:]].*/,"",r); match(l,/\([^)]*\)/); t=substr(l,RSTART+1,RLENGTH-2); sub(/.*:/,"",t); st=l; sub(/.*\):[[:space:]]*/,"",st); e=st; sub(/[[:space:]].*/,"",e); n=st; sub(/^[^[:space:]]*[[:space:]]*/,"",n); sub(/[[:space:]].*/,"",n);
        printf "%s|%s|%s|%s|%s;", g, r, t, e, n; next}
      /^[^[:space:]]/ {g=""; cl=0}
    ')"
    # VIPs: SOLO el parámetro ip de los recursos IPaddr2/IPsrcaddr (el CIB trae contraseñas: nunca se manda completo)
    echo "ATL_pcs_vips=$(T cibadmin -Q --scope resources | awk '
      /<primitive / {id=""; ip=""; vip=($0 ~ /type="IP(addr2|srcaddr)"/); if (vip) {id=$0; sub(/.* id="/,"",id); sub(/".*/,"",id)}}
      vip && /<nvpair / && / name="ip"/ {ip=$0; sub(/.* value="/,"",ip); sub(/".*/,"",ip); if (ip ~ /^[0-9.]+$/) printf "%s=%s;", id, ip}
      /<\/primitive>/ {vip=0}')"
  fi
fi
if [ -r /etc/oracle/olr.loc ]; then
  GH=$(sed -n 's/^crs_home=//p' /etc/oracle/olr.loc)
  echo "ATL_ora_home=$GH"
  echo "ATL_ora_local=$(sed -n 's/^local_only=//p' /etc/oracle/ocr.loc 2>/dev/null)"
  if [ -x "$GH/bin/olsnodes" ]; then
    echo "ATL_ora_nodos=$(T $GH/bin/olsnodes | tr '\n' ' ')"
    echo "ATL_ora_nombre=$(T $GH/bin/cemutlo -n)"
    IP4='[0-9]\{1,3\}\.[0-9]\{1,3\}\.[0-9]\{1,3\}\.[0-9]\{1,3\}'
    echo "ATL_ora_scan=$(T $GH/bin/srvctl config scan | grep -o "VIP: *[^ ]*\|/$IP4" | grep -o "$IP4" | sort -u | tr '\n' ' ')"
    echo "ATL_ora_vip=$(T $GH/bin/srvctl config vip -n "$(hostname -s)" | grep -o "$IP4" | sort -u | tr '\n' ' ')"
  fi
fi
if [ -r /etc/llthosts ]; then
  echo "ATL_vcs_nodos=$(awk '{print $2}' /etc/llthosts | tr '\n' ' ')"
  echo "ATL_vcs_nombre=$(awk '/^cluster /{print $2; exit}' /etc/VRTSvcs/conf/config/main.cf 2>/dev/null)"
fi
# IPs secundarias/alias en este momento (ahí viven las VIPs activas en este nodo)
echo "ATL_ip_sec=$(ip -o -4 addr show 2>/dev/null | awk '/ secondary | [a-z0-9]+:[0-9a-z]+$/ {split($4,a,"/"); print a[1]}' | tr '\n' ' ')"
echo "ATL_uid=$(id -u)"
echo "ATL_fin=1"
