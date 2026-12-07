#!/usr/bin/env python
# -*- coding: utf-8 -*-
#
# sudo-auditor: auditoría de solo lectura de la configuración de sudo (sudoers).
# Copyright (C) 2026 Proyecto Shikata y colaboradores
#
# Este programa es software libre: puedes redistribuirlo y/o modificarlo bajo los términos de la
# Licencia Pública General de GNU publicada por la Free Software Foundation, ya sea la versión 3
# de la Licencia o (a tu elección) cualquier versión posterior.
#
# Este programa se distribuye con la esperanza de que sea útil, pero SIN NINGUNA GARANTÍA; ni
# siquiera la garantía implícita de COMERCIABILIDAD o IDONEIDAD PARA UN PROPÓSITO PARTICULAR.
# Consulta la Licencia Pública General de GNU para más detalles: <https://www.gnu.org/licenses/>.
#
# SPDX-License-Identifier: GPL-3.0-or-later
"""
sudo-auditor: revisa /etc/sudoers y sus archivos incluidos y reporta reglas peligrosas, errores de
configuración y desviaciones de una política propia. Solo lee: no cambia nada ni deja archivos.

Funciona con el Python que ya trae el servidor (2.7 o 3.x) y solo usa la librería estándar.

  sudo python sudo_shikata_auditor.py                       # reporte en texto
  sudo python sudo_shikata_auditor.py --json                # JSON (para otras herramientas)
  sudo python sudo_shikata_auditor.py --csv hallazgos.csv   # CSV
  python sudo_shikata_auditor.py --raiz /copia --politica mi_politica.json   # revisar una copia (sin el sistema)
  python sudo_shikata_auditor.py --reglas                   # lista de reglas
  ssh srv 'sudo python - --json' < sudo_shikata_auditor.py  # sin copiar nada al servidor (política: SUDO_AUDITOR_POLITICA='{...}')

Código de salida: 0 = cumple, 1 = no cumple, 2 = no se pudo revisar.
"""
from __future__ import print_function, unicode_literals

import argparse
import codecs
import fnmatch
import io
import json
import os
import re
import socket
import stat
import subprocess
import sys
import time

try:
    import grp
    import pwd
except ImportError:          # pragma: no cover (no es Unix)
    grp = pwd = None

VERSION = '1.0.0'
PY2 = sys.version_info[0] == 2
if PY2:                      # pragma: no cover
    text_type = unicode      # noqa: F821
else:
    text_type = str

# ---------------------------------------------------------------------------------------------- reglas

SEV_ORDEN = {'ERROR': 0, 'WARN': 1, 'INFO': 2}

REGLAS = {
    'SUDO001': ('ERROR', 'Sintaxis inválida',
                'visudo rechaza el archivo: sudo puede dejar de funcionar para todos.',
                'Corrige el archivo con visudo -f <archivo> y valida con visudo -c.'),
    'SUDO002': ('ERROR', 'Dueño o permisos inseguros',
                'Un archivo o directorio de sudoers que no es de root, o que otros pueden escribir, permite darse root.',
                'chown root:root y chmod 0440 a los archivos; 0750 o 0755 al directorio de inclusión.'),
    'SUDO003': ('ERROR', 'Root completo sin contraseña',
                'Puede ejecutar cualquier comando como root sin escribir su contraseña.',
                'Quita NOPASSWD o limita la regla a los comandos que de verdad necesita.'),
    'SUDO004': ('WARN', 'Root completo',
                'Puede ejecutar cualquier comando como root (con su contraseña).',
                'Si es una cuenta administradora autorizada, agrégala a «root_completo_permitido» de la política.'),
    'SUDO005': ('ERROR', 'Shell o cambio de usuario permitido',
                'Ejecutar un shell, su, sudo o similar equivale a root completo.',
                'Quita la regla o reemplázala por los comandos concretos que se necesitan.'),
    'SUDO006': ('ERROR', 'Comando con escape a shell',
                'El comando permite abrir un shell (editor, paginador, intérprete o una opción como -exec).',
                'Fija los argumentos exactos, usa sudoedit para editar archivos o agrega NOEXEC: (no protege lectura y escritura de archivos).'),
    'SUDO007': ('ERROR', 'Escritura de archivos arbitrarios',
                'Con argumentos libres el comando puede sobrescribir cualquier archivo como root (por ejemplo /etc/shadow o /etc/sudoers).',
                'Fija los argumentos exactos (rutas completas, sin comodines).'),
    'SUDO008': ('WARN', 'Comodín en los argumentos',
                'Un * en los argumentos coincide también con espacios y otras opciones: suele permitir más de lo que parece.',
                'Lista los argumentos exactos o usa un script de envoltura revisado.'),
    'SUDO009': ('ERROR', 'Comando sin ruta completa',
                'sudo exige rutas absolutas; un comando relativo es un error o puede apuntar a otro programa.',
                'Usa la ruta completa (por ejemplo /usr/bin/systemctl).'),
    'SUDO010': ('ERROR', 'Comando modificable por otros',
                'El programa (o una carpeta de su ruta) no es de root o lo pueden escribir otros: quien lo cambie ejecuta lo que quiera como root.',
                'Deja el programa y toda su ruta con dueño root y sin escritura para grupo u otros.'),
    'SUDO011': ('ERROR', 'Lista negra con negación',
                'Permitir ALL y negar comandos («ALL, !/bin/su») no funciona: basta copiar o renombrar el programa.',
                'Usa una lista blanca de comandos permitidos.'),
    'SUDO012': ('INFO', 'Comando que no existe',
                'La regla apunta a un programa que no está en el servidor.',
                'Quita la regla o corrige la ruta; si el programa aparece después, quedaría permitido.'),
    'SUDO013': ('WARN', 'Alias sin definir',
                'Se usa un nombre en mayúsculas que no está definido como alias: sudo lo toma como nombre literal.',
                'Define el alias o corrige el nombre.'),
    'SUDO014': ('INFO', 'Alias sin usar',
                'El alias está definido pero ninguna regla lo usa.',
                'Quítalo para que la configuración sea más fácil de revisar.'),
    'SUDO015': ('WARN', 'Falta un Defaults recomendado',
                'Falta una opción global que recomienda la política (por ejemplo use_pty, logfile o secure_path).',
                'Agrégala en /etc/sudoers o en un archivo de /etc/sudoers.d.'),
    'SUDO016': ('ERROR', 'Defaults o etiqueta insegura',
                'Una opción desactiva una protección de sudo (por ejemplo !authenticate, !env_reset, SETENV o conservar LD_PRELOAD).',
                'Quita la opción; si un comando necesita variables, pásalas con env_keep específicas y seguras.'),
    'SUDO017': ('WARN', 'sudoedit sobre rutas peligrosas',
                'sudoedit con comodines o en una carpeta que otros pueden escribir permite editar archivos no previstos.',
                'Indica la ruta exacta del archivo y que su carpeta sea solo de root.'),
    'SUDO018': ('INFO', 'Cuenta o grupo inexistente',
                'La regla nombra una cuenta o grupo que no existe en el servidor.',
                'Quita la regla o crea la cuenta; si alguien crea después ese nombre, recibe el permiso.'),
    'SUDO019': ('INFO', 'Archivo ignorado por sudo',
                'En los directorios de inclusión sudo ignora los archivos con «.» en el nombre o que terminan en «~»: sus reglas no aplican.',
                'Renómbralo (sin punto) si debe aplicar, o bórralo si es un respaldo.'),
    'SUDO020': ('WARN', 'Lectura de archivos arbitrarios',
                'Con argumentos libres el comando puede leer cualquier archivo como root (por ejemplo /etc/shadow o llaves privadas).',
                'Fija los argumentos exactos (rutas completas, sin comodines).'),
}

# Programas que dan root si se permiten (fuentes públicas: man sudoers, CIS Benchmarks y el proyecto GTFOBins).
SHELLS = set('sh bash dash ash ksh ksh93 mksh pdksh zsh csh tcsh fish busybox su sudo login runuser pkexec doas machinectl'.split())
# Abren un shell con cualquier argumento (editor, paginador o consola interactiva)
INTERACTIVOS = set(('vi vim vim.basic vim.tiny nvim view vimdiff rvim rview ex nano pico ed red emacs joe jed mcedit '
                    'less more most pg man journalctl git mysql mariadb psql sqlite3 ftp sftp lftp '
                    'screen tmux script top htop iotop iftop telnet mail mailx mutt crontab visudo vipw vigr').split())
# Abren un shell si los argumentos son libres (intérpretes, opciones como -exec, ganchos)
CON_ARGUMENTOS = set(('awk gawk mawk nawk perl python python2 python3 ruby irb lua luajit php node nodejs tclsh wish expect '
                      'find xargs env nice ionice nohup time timeout stdbuf strace ltrace gdb valgrind taskset setarch '
                      'chroot unshare nsenter flock watch tar zip unzip rsync scp ssh socat nc ncat netcat nmap tcpdump '
                      'docker podman kubectl crictl ctr mount umount yum dnf rpm apt apt-get dpkg pip pip2 pip3 gem npm make '
                      'ansible ansible-playbook puppet salt-call run-parts start-stop-daemon openssl wget curl '
                      'sed ssh-keygen ssh-agent zypper snap service initctl at batch logrotate cpio 7z').split())
# systemctl solo abre paginador o editor con estas acciones (salvo --no-pager)
SYSTEMCTL_PAGINA = set('status show cat help edit list-units list-unit-files list-timers list-sockets list-jobs list-dependencies list-machines'.split())
ESCRITURA = set('cp mv tee dd chmod chown chgrp chattr setfacl ln install truncate rm shred mkdir rmdir touch passwd chpasswd usermod useradd userdel groupmod gpasswd'.split())
LECTURA = set('cat head tail tac nl base64 base32 xxd od hexdump strings grep egrep fgrep zcat zgrep bzcat xzcat diff cmp sort uniq cut fold fmt paste rev'.split())

# Funciones de GTFOBins (https://gtfobins.org, GPL-3.0) que aplican con sudo, por programa. Si GTFOBins lo marca,
# se usa además de las listas de arriba. Se regenera con actualizar_gtfobins.py.
GTFO_SHELL = set('shell command reverse-shell bind-shell library-load'.split())
GTFO_ESCRITURA = set('file-write download privilege-escalation'.split())
GTFO_LECTURA = set('file-read upload'.split())
# --- GTFOBINS INICIO (generado por actualizar_gtfobins.py; no editar a mano) ---
GTFOBINS_FECHA = '2026-12-06'
GTFOBINS_FUENTE = 'https://github.com/GTFOBins/GTFOBins.github.io (master)'
GTFOBINS = {
    '7z': 'file-read',
    'R': 'shell',
    'aa-exec': 'shell',
    'ab': 'download upload',
    'acr': 'command',
    'alpine': 'file-read',
    'ansible-playbook': 'shell',
    'ansible-test': 'shell',
    'aoss': 'shell',
    'apache2': 'file-read',
    'apache2ctl': 'file-read',
    'apt-get': 'command file-read file-write shell',
    'aptitude': 'command file-read file-write shell',
    'ar': 'file-read',
    'arch-nspawn': 'shell',
    'aria2c': 'command download file-read',
    'arj': 'file-read file-write',
    'arp': 'file-read',
    'as': 'file-read',
    'ascii-xfr': 'file-read',
    'ascii85': 'file-read',
    'ash': 'file-write shell',
    'aspell': 'file-read',
    'asterisk': 'shell',
    'at': 'command shell',
    'atobm': 'file-read',
    'autoconf': 'shell',
    'autoheader': 'shell',
    'autoreconf': 'shell',
    'aws': 'command file-read file-write shell',
    'base32': 'file-read',
    'base58': 'file-read',
    'base64': 'file-read',
    'basenc': 'file-read',
    'basez': 'file-read',
    'bash': 'download file-read file-write library-load reverse-shell shell upload',
    'bashbug': 'file-read file-write shell',
    'batcat': 'command file-read file-write shell',
    'bbot': 'file-read',
    'bc': 'file-read',
    'bconsole': 'file-read shell',
    'bee': 'command download file-read file-write reverse-shell shell upload',
    'borg': 'shell',
    'bpftrace': 'shell',
    'bridge': 'file-read',
    'bundle': 'command download file-read file-write library-load reverse-shell shell upload',
    'busctl': 'command file-read file-write shell',
    'busybox': 'file-read file-write reverse-shell shell upload',
    'byebug': 'download file-read file-write library-load reverse-shell shell upload',
    'bzip2': 'file-read',
    'cabal': 'shell',
    'cancel': 'upload',
    'capsh': 'shell',
    'cargo': 'command file-read file-write shell',
    'cat': 'file-read',
    'cdist': 'shell',
    'certbot': 'shell',
    'chattr': 'privilege-escalation',
    'check_by_ssh': 'shell',
    'check_cups': 'file-read',
    'check_log': 'file-read file-write',
    'check_memory': 'file-read',
    'check_raid': 'file-read',
    'check_ssl_cert': 'shell',
    'check_statusfile': 'file-read',
    'chmod': 'privilege-escalation',
    'choom': 'shell',
    'chown': 'privilege-escalation',
    'chroot': 'shell',
    'chrt': 'shell',
    'clamscan': 'file-read',
    'clisp': 'shell',
    'cmake': 'file-read shell',
    'cmp': 'file-read',
    'cobc': 'shell',
    'code': 'download reverse-shell upload',
    'codex': 'shell',
    'column': 'file-read',
    'comm': 'file-read',
    'composer': 'shell',
    'cowsay': 'download file-read reverse-shell shell upload',
    'cowthink': 'download file-read reverse-shell shell upload',
    'cp': 'file-read file-write privilege-escalation',
    'cpan': 'download file-read reverse-shell shell upload',
    'cpio': 'file-read file-write shell',
    'cpulimit': 'shell',
    'crash': 'command file-read file-write shell',
    'crontab': 'command file-read file-write shell',
    'csh': 'file-write shell',
    'csplit': 'file-read file-write',
    'csvtool': 'file-read file-write shell',
    'ctr': 'shell',
    'cupsfilter': 'file-read',
    'curl': 'download file-read file-write library-load upload',
    'cut': 'file-read',
    'dash': 'file-write shell',
    'date': 'file-read',
    'dc': 'shell',
    'dd': 'file-read file-write',
    'debugfs': 'shell',
    'dhclient': 'shell',
    'dialog': 'file-read',
    'diff': 'file-read',
    'dig': 'file-read',
    'distcc': 'shell',
    'dmesg': 'command file-read file-write shell',
    'dmsetup': 'shell',
    'dnf': 'command',
    'dnsmasq': 'command',
    'doas': 'shell',
    'docker': 'file-read file-write shell',
    'dos2unix': 'file-read file-write',
    'dosbox': 'file-read file-write',
    'dotnet': 'file-read shell',
    'dpkg': 'command file-read file-write shell',
    'dstat': 'download file-read file-write library-load reverse-shell shell upload',
    'dvips': 'shell',
    'easy_install': 'download file-read file-write library-load reverse-shell shell upload',
    'easyrsa': 'shell',
    'eb': 'command file-read file-write shell',
    'ed': 'file-read file-write shell',
    'efax': 'file-read',
    'egrep': 'file-read',
    'elvish': 'file-read file-write shell',
    'emacs': 'file-read file-write shell',
    'enscript': 'shell',
    'env': 'shell',
    'eqn': 'file-read',
    'espeak': 'file-read',
    'ex': 'file-read file-write shell',
    'exiftool': 'download file-read file-write reverse-shell shell upload',
    'expand': 'file-read',
    'expect': 'file-read shell',
    'facter': 'download file-read file-write library-load reverse-shell shell upload',
    'fail2ban-client': 'command',
    'fastfetch': 'command file-read shell',
    'ffmpeg': 'library-load',
    'fgrep': 'file-read',
    'file': 'file-read',
    'find': 'file-read file-write shell',
    'finger': 'download upload',
    'firejail': 'shell',
    'fish': 'shell',
    'flock': 'shell',
    'fmt': 'file-read',
    'fold': 'file-read',
    'forge': 'shell',
    'fping': 'file-read',
    'ftp': 'download shell upload',
    'fzf': 'command shell',
    'gawk': 'bind-shell file-read file-write reverse-shell shell',
    'gcc': 'file-read file-write shell',
    'gcloud': 'command file-read file-write shell',
    'gcore': 'file-read',
    'gdb': 'download file-read file-write library-load reverse-shell shell upload',
    'gem': 'download file-read file-write library-load reverse-shell shell upload',
    'genie': 'shell',
    'genisoimage': 'file-read',
    'getent': 'privilege-escalation',
    'ghc': 'shell',
    'ghci': 'shell',
    'gimp': 'download file-read file-write library-load reverse-shell shell upload',
    'ginsh': 'shell',
    'git': 'command file-read file-write shell',
    'gnuplot': 'shell',
    'go': 'bind-shell file-read file-write reverse-shell shell',
    'grc': 'shell',
    'grep': 'file-read',
    'gtester': 'file-write shell',
    'guile': 'shell',
    'gzip': 'file-read',
    'hashcat': 'file-write',
    'head': 'file-read',
    'hexdump': 'file-read',
    'hg': 'shell',
    'highlight': 'file-read',
    'hping3': 'shell upload',
    'iconv': 'file-read file-write',
    'iftop': 'shell',
    'install': 'privilege-escalation',
    'ionice': 'shell',
    'ip': 'file-read shell',
    'iptables-save': 'file-write',
    'irb': 'download file-read file-write library-load reverse-shell shell upload',
    'ispell': 'shell',
    'java': 'shell',
    'jjs': 'download file-read file-write reverse-shell shell',
    'joe': 'shell',
    'join': 'file-read',
    'journalctl': 'command file-read file-write shell',
    'jq': 'file-read',
    'jrunscript': 'download file-read file-write reverse-shell shell',
    'jshell': 'file-read file-write shell',
    'jtag': 'shell',
    'julia': 'download file-read file-write reverse-shell shell',
    'knife': 'download file-read file-write library-load reverse-shell shell upload',
    'ksshell': 'file-read',
    'ksu': 'shell',
    'kubectl': 'shell upload',
    'last': 'file-read',
    'latex': 'file-read file-write shell',
    'latexmk': 'download file-read reverse-shell shell upload',
    'ld.so': 'shell',
    'ldconfig': 'library-load',
    'less': 'command file-read file-write shell',
    'lftp': 'shell',
    'links': 'file-read',
    'ln': 'privilege-escalation',
    'loginctl': 'shell',
    'logrotate': 'file-read file-write shell',
    'logsave': 'shell',
    'look': 'file-read',
    'lp': 'upload',
    'ltrace': 'file-read file-write shell',
    'lua': 'bind-shell download file-read file-write reverse-shell shell upload',
    'lualatex': 'bind-shell download file-read file-write reverse-shell shell upload',
    'luatex': 'bind-shell download file-read file-write reverse-shell shell upload',
    'lwp-download': 'download file-read file-write',
    'lwp-request': 'file-read',
    'lxd': 'shell',
    'm4': 'command file-read shell',
    'mail': 'shell',
    'make': 'file-read file-write shell',
    'man': 'command file-read file-write shell',
    'mawk': 'file-read file-write shell',
    'minicom': 'shell',
    'more': 'file-read shell',
    'mosh-server': 'shell',
    'mosquitto': 'file-read',
    'mount': 'privilege-escalation',
    'msfconsole': 'download file-read file-write library-load reverse-shell shell upload',
    'msgattrib': 'file-read',
    'msgcat': 'file-read',
    'msgconv': 'file-read',
    'msgfilter': 'file-read shell',
    'msgmerge': 'file-read',
    'msguniq': 'file-read',
    'mtr': 'file-read',
    'multitime': 'shell',
    'mutt': 'file-read',
    'mv': 'file-write privilege-escalation',
    'mypy': 'file-read file-write',
    'mysql': 'library-load shell',
    'nano': 'file-read file-write shell',
    'nasm': 'file-read',
    'nc': 'bind-shell download reverse-shell upload',
    'ncdu': 'shell',
    'ncftp': 'shell',
    'needrestart': 'download file-read reverse-shell shell upload',
    'neofetch': 'file-read shell',
    'nft': 'file-read',
    'nginx': 'download library-load upload',
    'nice': 'shell',
    'nl': 'file-read',
    'nm': 'file-read',
    'nmap': 'bind-shell download file-read file-write reverse-shell shell upload',
    'node': 'bind-shell download file-read file-write reverse-shell shell upload',
    'nohup': 'command shell',
    'npm': 'shell',
    'nroff': 'file-read shell',
    'nsenter': 'shell',
    'ntpdate': 'file-read',
    'octave': 'file-read file-write shell',
    'od': 'file-read',
    'opencode': 'command file-read file-write shell',
    'openssl': 'download file-read file-write library-load reverse-shell upload',
    'openvpn': 'file-read shell',
    'openvt': 'command',
    'opkg': 'shell',
    'pandoc': 'bind-shell download file-read file-write reverse-shell shell upload',
    'passwd': 'privilege-escalation',
    'paste': 'file-read',
    'pax': 'file-read',
    'pdb': 'download file-read file-write library-load reverse-shell shell upload',
    'pdflatex': 'file-read file-write shell',
    'pdftex': 'shell',
    'perf': 'shell',
    'perl': 'download file-read reverse-shell shell upload',
    'perlbug': 'shell',
    'pexec': 'shell',
    'pg': 'file-read shell',
    'php': 'command download file-read file-write reverse-shell shell upload',
    'pic': 'file-read shell',
    'pidstat': 'shell',
    'pip': 'download file-read file-write library-load reverse-shell shell upload',
    'pipx': 'download file-read file-write library-load reverse-shell shell upload',
    'pkexec': 'shell',
    'pkg': 'command',
    'plymouth': 'shell',
    'podman': 'shell',
    'poetry': 'download file-read file-write library-load reverse-shell shell upload',
    'posh': 'shell',
    'pr': 'file-read',
    'procmail': 'command',
    'pry': 'download file-read file-write library-load reverse-shell shell upload',
    'psftp': 'shell',
    'psql': 'command file-read file-write shell',
    'ptx': 'file-read',
    'puppet': 'file-read file-write shell',
    'pwsh': 'file-write shell',
    'pygmentize': 'file-read',
    'pyright': 'file-read',
    'python': 'download file-read file-write library-load reverse-shell shell upload',
    'qpdf': 'file-read',
    'rake': 'download file-read file-write library-load reverse-shell shell upload',
    'ranger': 'shell',
    'rc': 'shell',
    'readelf': 'file-read',
    'redcarpet': 'file-read',
    'redis': 'file-write',
    'restic': 'command shell upload',
    'rev': 'file-read',
    'rlogin': 'upload',
    'rlwrap': 'file-write shell',
    'rpm': 'bind-shell command download file-read file-write reverse-shell shell upload',
    'rpmdb': 'bind-shell download file-read file-write reverse-shell shell upload',
    'rpmquery': 'bind-shell download file-read file-write reverse-shell shell upload',
    'rpmverify': 'bind-shell download file-read file-write reverse-shell shell upload',
    'rsync': 'shell',
    'rsyslogd': 'command',
    'rtorrent': 'shell',
    'ruby': 'download file-read file-write library-load reverse-shell shell upload',
    'run-mailcap': 'command file-read file-write shell',
    'run-parts': 'shell',
    'runscript': 'shell',
    'rustc': 'command file-read file-write shell',
    'rustdoc': 'file-read file-write',
    'rustfmt': 'file-read',
    'rustup': 'command shell',
    'sash': 'shell',
    'scanmem': 'shell',
    'scp': 'download shell upload',
    'screen': 'file-write shell',
    'script': 'file-write shell',
    'scrot': 'shell',
    'sed': 'file-read file-write shell',
    'service': 'shell',
    'setarch': 'shell',
    'setcap': 'privilege-escalation',
    'setfacl': 'privilege-escalation',
    'setlock': 'shell',
    'sftp': 'download shell upload',
    'sg': 'shell',
    'shred': 'file-write',
    'shuf': 'file-read file-write',
    'slsh': 'shell',
    'smbclient': 'download shell upload',
    'snap': 'command',
    'socat': 'bind-shell download file-read file-write reverse-shell shell upload',
    'socket': 'bind-shell reverse-shell',
    'soelim': 'file-read',
    'softlimit': 'shell',
    'sort': 'file-read file-write',
    'split': 'file-read file-write shell',
    'sqlite3': 'file-read file-write shell',
    'sqlmap': 'download file-read file-write library-load reverse-shell shell upload',
    'ss': 'file-read',
    'ssh': 'download file-read shell upload',
    'ssh-agent': 'shell',
    'ssh-copy-id': 'file-read file-write',
    'ssh-keygen': 'library-load',
    'ssh-keyscan': 'file-read',
    'sshfs': 'command shell',
    'sshpass': 'shell',
    'sshuttle': 'shell',
    'start-stop-daemon': 'shell',
    'stdbuf': 'shell',
    'strace': 'file-write shell',
    'strings': 'file-read',
    'su': 'shell',
    'sudo': 'shell',
    'sysctl': 'command file-read',
    'systemctl': 'command file-read file-write shell',
    'systemd-resolve': 'command file-read file-write shell',
    'systemd-run': 'command shell',
    'tac': 'file-read',
    'tail': 'file-read',
    'tailscale': 'upload',
    'tar': 'download file-read file-write shell upload',
    'task': 'shell',
    'taskset': 'shell',
    'tasksh': 'shell',
    'tbl': 'file-read',
    'tclsh': 'library-load reverse-shell shell',
    'tcpdump': 'command file-write',
    'tcsh': 'file-write shell',
    'tdbtool': 'shell',
    'tee': 'file-write',
    'telnet': 'reverse-shell shell',
    'terraform': 'file-read',
    'tex': 'shell',
    'tftp': 'download upload',
    'tic': 'file-read',
    'time': 'shell',
    'timedatectl': 'command file-read file-write shell',
    'timeout': 'shell',
    'tmate': 'shell',
    'tmux': 'file-read shell',
    'top': 'shell',
    'torify': 'shell',
    'torsocks': 'shell',
    'troff': 'file-read',
    'tsc': 'file-read file-write',
    'tshark': 'bind-shell download file-read file-write reverse-shell shell upload',
    'ul': 'file-read',
    'unexpand': 'file-read',
    'uniq': 'file-read',
    'unshare': 'shell',
    'unsquashfs': 'privilege-escalation',
    'unzip': 'privilege-escalation',
    'update-alternatives': 'file-write',
    'urlget': 'file-read',
    'uuencode': 'file-read',
    'uv': 'shell',
    'vagrant': 'download file-read file-write library-load reverse-shell shell upload',
    'valgrind': 'shell',
    'varnishncsa': 'file-write',
    'vi': 'file-read file-write shell',
    'vigr': 'file-read file-write shell',
    'vim': 'bind-shell download file-read file-write library-load reverse-shell shell upload',
    'vipw': 'file-read file-write shell',
    'virsh': 'command file-write',
    'volatility': 'download file-read file-write library-load reverse-shell shell upload',
    'w3m': 'file-read',
    'wall': 'file-read',
    'watch': 'shell',
    'wc': 'file-read',
    'wg-quick': 'shell',
    'wget': 'download file-read file-write shell upload',
    'whiptail': 'file-read',
    'whois': 'download upload',
    'wireshark': 'bind-shell download file-read file-write reverse-shell shell upload',
    'wish': 'library-load reverse-shell shell',
    'xargs': 'file-read shell',
    'xdg-user-dir': 'shell',
    'xdotool': 'shell',
    'xmodmap': 'file-read',
    'xmore': 'file-read',
    'xpad': 'file-read',
    'xxd': 'file-read file-write',
    'xz': 'file-read',
    'yarn': 'shell',
    'yash': 'shell',
    'yelp': 'file-read',
    'yt-dlp': 'shell',
    'yum': 'command download file-read file-write library-load reverse-shell shell upload',
    'zathura': 'shell',
    'zcat': 'file-read',
    'zgrep': 'file-read',
    'zic': 'command',
    'zip': 'file-read shell',
    'zless': 'command file-read file-write shell',
    'zsh': 'command download file-read file-write reverse-shell shell upload',
    'zsoelim': 'file-read',
    'zypper': 'shell',
}
# --- GTFOBINS FIN ---

INTERPRETES = re.compile(r'^(python|python\d(\.\d+)?|perl\d?(\.\d+)?|ruby\d?(\.\d+)?|php\d?(\.\d+)?|lua\d?(\.\d+)?|node|tclsh\d?(\.\d+)?)$')

ENV_PELIGROSAS = set('LD_PRELOAD LD_LIBRARY_PATH LD_AUDIT LD_DEBUG_OUTPUT PYTHONPATH PYTHONSTARTUP PYTHONHOME PERL5LIB PERL5OPT PERLLIB '
                     'RUBYLIB RUBYOPT NODE_OPTIONS BASH_ENV ENV SHELLOPTS PS4 IFS GCONV_PATH'.split())

TAGS = set('NOPASSWD PASSWD NOEXEC EXEC SETENV NOSETENV LOG_INPUT NOLOG_INPUT LOG_OUTPUT NOLOG_OUTPUT MAIL NOMAIL '
           'FOLLOW NOFOLLOW INTERCEPT NOINTERCEPT'.split())
OPCION_CMD = re.compile(r'^(CWD|CHROOT|ROLE|TYPE|TIMEOUT|NOTBEFORE|NOTAFTER|APPARMOR_PROFILE)=("(?:[^"\\]|\\.)*"|\S+)\s*')
TIPOS_ALIAS = {'User_Alias': 'user', 'Runas_Alias': 'runas', 'Host_Alias': 'host', 'Cmnd_Alias': 'cmnd', 'Cmd_Alias': 'cmnd'}
NOMBRE_ALIAS = re.compile(r'^[A-Z][A-Z0-9_]*$')
DIGEST = re.compile(r'^(sha224|sha256|sha384|sha512):\S+\s+')

POLITICA_BASE = {
    'nombre': 'Política base de sudo-auditor',
    'root_completo_permitido': ['root'],     # usuarios, %grupos o alias que pueden tener ALL (se reporta como excepción)
    'defaults_requeridos': ['use_pty', 'logfile', 'secure_path'],
    'severidad': {},                         # {"SUDO012": "WARN"} cambia la severidad de una regla
    'ignorar_reglas': [],                    # ["SUDO014"] no se reportan
    'excepciones': [],                       # [{"regla": "SUDO006", "usuario": "oracle", "comando": "/usr/bin/vi /etc/oratab", "motivo": "…"}]
    'archivos_permitidos': [],               # ["/etc/sudoers.d/1*"]: si no está vacío, otros archivos en sudoers.d son hallazgo SUDO002
    'estricto': False,                       # true: las advertencias también hacen «no cumple»
}


# ---------------------------------------------------------------------------------------------- utilidades

def leer_texto(ruta):
    with io.open(ruta, 'r', encoding='utf-8', errors='replace') as f:
        return f.read()


def which(nombre):
    for d in os.environ.get('PATH', '/usr/sbin:/usr/bin:/sbin:/bin').split(os.pathsep) + ['/usr/sbin', '/sbin']:
        r = os.path.join(d, nombre)
        if os.path.isfile(r) and os.access(r, os.X_OK):
            return r
    return None


def decodificar(b):
    return b.decode('utf-8', 'replace') if isinstance(b, bytes) else b


def partir(texto, sep=',', respetar_comillas=False, respetar_parentesis=False):
    """Parte por sep sin cortar caracteres escapados con \\, comillas o paréntesis."""
    partes, act, prof, comillas, i = [], [], 0, False, 0
    while i < len(texto):
        c = texto[i]
        if c == '\\' and i + 1 < len(texto):
            act.append(texto[i:i + 2]); i += 2; continue
        if respetar_comillas and c == '"':
            comillas = not comillas
        elif respetar_parentesis and c == '(' and not comillas:
            prof += 1
        elif respetar_parentesis and c == ')' and not comillas:
            prof = max(0, prof - 1)
        elif c == sep and not comillas and prof == 0:
            partes.append(''.join(act)); act = []; i += 1; continue
        act.append(c); i += 1
    partes.append(''.join(act))
    return [p.strip() for p in partes]


def sin_escapes(s):
    return re.sub(r'\\(.)', r'\1', s)


def quitar_comentario(linea):
    """Quita el comentario (#) respetando escapes y los #uid de la lista de usuarios (#1000)."""
    i = 0
    while i < len(linea):
        c = linea[i]
        if c == '\\':
            i += 2; continue
        if c == '#':
            ant = linea[i - 1] if i else ' '
            sig = linea[i + 1] if i + 1 < len(linea) else ''
            if sig.isdigit() and (ant in ' \t,(!:=' or i == 0):
                i += 1; continue
            return linea[:i]
        i += 1
    return linea


# ---------------------------------------------------------------------------------------------- análisis de sudoers

class Entrada(object):
    """Una línea lógica (las líneas que terminan en \\ se unen) de un archivo."""
    def __init__(self, archivo, linea, texto):
        self.archivo, self.linea, self.texto = archivo, linea, texto


class Sudoers(object):
    def __init__(self, raiz='', principal='/etc/sudoers'):
        self.raiz = raiz.rstrip('/')
        self.principal = principal
        self.archivos = []          # rutas (como las ve el sistema) en orden de lectura
        self.ignorados = []         # (ruta, motivo)
        self.directorios = []
        self.alias = {'user': {}, 'runas': {}, 'host': {}, 'cmnd': {}}   # nombre -> (items, Entrada)
        self.alias_usados = set()
        self.defaults = []          # (alcance, nombre, operador, valor, Entrada)
        self.reglas = []            # dicts: usuarios, hosts, runas_u, runas_g, tags, comando, Entrada
        self.errores = []           # (Entrada|None, mensaje)

    def real(self, ruta):
        return self.raiz + ruta if self.raiz else ruta

    def cargar(self):
        self._archivo(self.principal, 0)
        return self

    def _archivo(self, ruta, nivel):
        if nivel > 32:
            self.errores.append((None, 'Demasiados niveles de inclusión en %s' % ruta)); return
        if ruta in self.archivos:
            return
        r = self.real(ruta)
        if not os.path.exists(r):
            if nivel == 0:
                raise IOError('No existe %s' % r)
            self.errores.append((None, 'El archivo incluido %s no existe' % ruta)); return
        try:
            texto = leer_texto(r)
        except (IOError, OSError) as e:
            raise IOError('No se pudo leer %s (%s). ¿Se ejecutó como root?' % (r, e.strerror or e))
        self.archivos.append(ruta)
        base = os.path.dirname(ruta)
        for e in self._lineas(ruta, texto):
            t = e.texto.strip()
            m = re.match(r'^[#@](include|includedir)\s+(.+)$', t)
            if m:
                destino = sin_escapes(m.group(2).strip().strip('"')).replace('%h', socket.gethostname().split('.')[0])
                if not destino.startswith('/'):
                    destino = os.path.join(base, destino)
                if m.group(1) == 'include':
                    self._archivo(destino, nivel + 1)
                else:
                    self._directorio(destino, nivel + 1)
                continue
            t = quitar_comentario(t).strip()
            if t:
                self._sentencia(Entrada(e.archivo, e.linea, t))

    def _directorio(self, ruta, nivel):
        r = self.real(ruta)
        self.directorios.append(ruta)
        if not os.path.isdir(r):
            return
        for n in sorted(os.listdir(r)):
            if not os.path.isfile(os.path.join(r, n)):
                continue
            if '.' in n or n.endswith('~'):
                self.ignorados.append((os.path.join(ruta, n), 'tiene «.» en el nombre' if '.' in n else 'termina en «~»'))
                continue
            self._archivo(os.path.join(ruta, n), nivel)

    @staticmethod
    def _lineas(ruta, texto):
        buf, inicio = [], None
        for n, l in enumerate(texto.splitlines(), 1):
            if inicio is None:
                inicio = n
            s = l.rstrip()
            if s.endswith('\\') and not s.endswith('\\\\') and not s.lstrip().startswith('#'):
                buf.append(s[:-1] + ' '); continue
            buf.append(l)
            yield Entrada(ruta, inicio, ''.join(buf))
            buf, inicio = [], None
        if buf:
            yield Entrada(ruta, inicio, ''.join(buf))

    # -- sentencias

    def _sentencia(self, e):
        t = e.texto
        m = re.match(r'^(User_Alias|Runas_Alias|Host_Alias|Cmnd_Alias|Cmd_Alias)\s+(.+)$', t)
        if m:
            tipo = TIPOS_ALIAS[m.group(1)]
            for definicion in partir(m.group(2), ':'):
                mm = re.match(r'^([A-Z][A-Z0-9_]*)\s*=\s*(.*)$', definicion)
                if not mm:
                    self.errores.append((e, 'Definición de alias inválida: %s' % definicion)); continue
                self.alias[tipo][mm.group(1)] = ([x for x in partir(mm.group(2)) if x], e)
            return
        m = re.match(r'^Defaults([@:!>])?(\S*)\s+(.+)$', t) if t.startswith('Defaults') else None
        if t.startswith('Defaults'):
            if not m:
                m = re.match(r'^Defaults([@:!>])?(\S*?)\s*$', t)
                if not m:
                    self.errores.append((e, 'Defaults inválido')); return
                return
            alcance = (m.group(1) or '') + (m.group(2) or '')
            for p in partir(m.group(3), ',', respetar_comillas=True):
                if not p:
                    continue
                mm = re.match(r'^(!*)([A-Za-z_][A-Za-z0-9_]*)\s*(\+=|-=|=)?\s*(.*)$', p)
                if not mm:
                    self.errores.append((e, 'Opción de Defaults inválida: %s' % p)); continue
                neg = len(mm.group(1)) % 2 == 1
                op = '!' if neg else (mm.group(3) or '')
                self.defaults.append((alcance, mm.group(2), op, mm.group(4).strip().strip('"') if mm.group(3) else '', e))
            return
        self._regla(e)

    def _regla(self, e):
        t = e.texto
        # lista de usuarios: elementos separados por comas (con espacios opcionales después de la coma)
        m = re.match(r'^((?:[^\s,\\]|\\.)+(?:\s*,\s*(?:[^\s,\\]|\\.)+)*)\s+(.+)$', t)
        if not m:
            self.errores.append((e, 'Línea que no se entiende')); return
        usuarios = [x for x in partir(m.group(1)) if x]
        resto = m.group(2)
        # grupos «hosts = comandos» separados por « : » (el : que va antes de otra lista de hosts con =)
        grupos = re.split(r'\s:\s*(?=[^=/()"]+=)', resto)
        for g in grupos:
            mm = re.match(r'^([^=]+?)\s*=\s*(.*)$', g)
            if not mm:
                self.errores.append((e, 'Falta «=» en la regla')); continue
            hosts = [x for x in partir(mm.group(1)) if x]
            self._comandos(e, usuarios, hosts, mm.group(2))

    def _comandos(self, e, usuarios, hosts, texto):
        runas_u, runas_g = None, None      # None = solo root
        tags = {}
        for spec in partir(texto, ',', respetar_parentesis=True):
            if not spec:
                continue
            s = spec
            m = re.match(r'^\(([^)]*)\)\s*', s)
            if m:
                ug = m.group(1).split(':', 1)
                runas_u = [x for x in partir(ug[0]) if x]
                runas_g = [x for x in partir(ug[1]) if x] if len(ug) > 1 else []
                if not runas_u and not runas_g:
                    runas_u = None
                s = s[m.end():]
            while True:
                m = OPCION_CMD.match(s)
                if m:
                    s = s[m.end():]; continue
                m = re.match(r'^([A-Z_]+):\s*', s)
                if m and m.group(1) in TAGS:
                    tg = m.group(1)
                    base = tg[2:] if tg.startswith('NO') and tg not in ('NOPASSWD',) else tg
                    if tg == 'NOPASSWD':
                        tags['PASSWD'] = False
                    elif tg == 'PASSWD':
                        tags['PASSWD'] = True
                    elif tg.startswith('NO'):
                        tags[base] = False
                    else:
                        tags[tg] = True
                    s = s[m.end():]; continue
                break
            m = DIGEST.match(s)
            if m:
                s = s[m.end():]
            self.reglas.append({'usuarios': usuarios, 'hosts': hosts, 'runas_u': runas_u, 'runas_g': runas_g,
                                'tags': dict(tags), 'comando': s.strip(), 'entrada': e})

    # -- expansión de alias

    def expandir(self, tipo, items, neg=False, vistos=None):
        """[(negado, elemento)] con los alias resueltos."""
        vistos = vistos or set()
        r = []
        for it in items:
            n = neg
            while it.startswith('!'):
                n = not n; it = it[1:].strip()
            if NOMBRE_ALIAS.match(it) and it != 'ALL':
                if it in self.alias[tipo]:
                    self.alias_usados.add((tipo, it))
                    if it in vistos:
                        continue
                    r.extend(self.expandir(tipo, self.alias[tipo][it][0], n, vistos | set([it])))
                    continue
                r.append((n, it, 'sin_definir'))
                continue
            r.append((n, it, None))
        return r


# ---------------------------------------------------------------------------------------------- auditoría

class Auditor(object):
    def __init__(self, sudoers, politica, sistema=True):
        self.s, self.p, self.sistema = sudoers, politica, sistema
        self.hallazgos = []
        self.privilegiados = []
        self._existe_cache = {}

    # -- utilidades

    def agregar(self, regla, e, detalle, usuario='', comando='', sev=None, archivo=None, linea=None):
        if regla in self.p.get('ignorar_reglas', []):
            return
        sev = self.p.get('severidad', {}).get(regla) or sev or REGLAS[regla][0]
        h = {'regla': regla, 'severidad': sev, 'titulo': REGLAS[regla][1], 'archivo': archivo or (e.archivo if e else ''),
             'linea': linea if linea is not None else (e.linea if e else 0), 'usuario': usuario, 'comando': comando,
             'detalle': detalle, 'entrada': (e.texto[:300] if e else ''), 'estado': 'hallazgo', 'motivo': ''}
        for x in self.p.get('excepciones', []):
            if x.get('regla', '*') not in ('*', regla):
                continue
            if 'usuario' in x and not fnmatch.fnmatchcase(usuario or '', x['usuario']):
                continue
            if 'comando' in x and not fnmatch.fnmatchcase(comando or '', x['comando']):
                continue
            if 'archivo' in x and not fnmatch.fnmatchcase(h['archivo'] or '', x['archivo']):
                continue
            h['estado'], h['motivo'] = 'excepcion', x.get('motivo', 'excepción de la política')
            break
        self.hallazgos.append(h)

    def existe_usuario(self, u):
        if not self.sistema or pwd is None:
            return True
        try:
            if u.startswith('#'):
                pwd.getpwuid(int(u[1:]))
            else:
                pwd.getpwnam(u)
            return True
        except (KeyError, ValueError):
            return False

    def existe_grupo(self, g):
        if not self.sistema or grp is None:
            return True
        g = g.lstrip(':')
        try:
            if g.startswith('#'):
                grp.getgrgid(int(g[1:]))
            else:
                grp.getgrnam(g)
            return True
        except (KeyError, ValueError):
            return False

    def miembros(self, g):
        if not self.sistema or grp is None:
            return []
        try:
            gr = grp.getgrnam(g.lstrip(':'))
        except KeyError:
            return []
        m = set(gr.gr_mem)
        try:
            m.update(p.pw_name for p in pwd.getpwall() if p.pw_gid == gr.gr_gid)
        except Exception:
            pass
        return sorted(m)

    def modificable(self, ruta):
        """Motivo por el que alguien distinto de root puede cambiar ruta (el archivo o una carpeta de su camino), o None."""
        if not self.sistema:
            return None
        if ruta in self._existe_cache:
            return self._existe_cache[ruta]
        motivo = None
        p = ruta
        while True:
            try:
                st = os.stat(p)
            except OSError:
                break
            es_dir = stat.S_ISDIR(st.st_mode)
            if st.st_uid != 0:
                motivo = '%s es de %s' % (p, self._nombre_uid(st.st_uid)); break
            if st.st_mode & stat.S_IWOTH and not (es_dir and st.st_mode & stat.S_ISVTX):
                motivo = '%s lo puede escribir cualquiera' % p; break
            if st.st_mode & stat.S_IWGRP and st.st_gid != 0 and not (es_dir and st.st_mode & stat.S_ISVTX):
                motivo = '%s lo puede escribir el grupo %s' % (p, self._nombre_gid(st.st_gid)); break
            if p == '/':
                break
            p = os.path.dirname(p)
        self._existe_cache[ruta] = motivo
        return motivo

    @staticmethod
    def _nombre_uid(u):
        try:
            return pwd.getpwuid(u).pw_name
        except Exception:
            return 'uid %d' % u

    @staticmethod
    def _nombre_gid(g):
        try:
            return grp.getgrgid(g).gr_name
        except Exception:
            return 'gid %d' % g

    @staticmethod
    def quien(usuarios_exp):
        return ', '.join(('!' if n else '') + u for n, u, _ in usuarios_exp)

    def corre_como_root(self, r):
        if r['runas_u'] is None:
            return True
        for n, u, _ in self.s.expandir('runas', r['runas_u']):
            if not n and u in ('ALL', 'root', '#0'):
                return True
        return False

    def permitido_root_completo(self, usuarios_crudos, usuarios_exp):
        ok = set(self.p.get('root_completo_permitido', []))
        return bool(ok) and all(u in ok for u in usuarios_crudos) or (usuarios_exp and all(u in ok for n, u, _ in usuarios_exp if not n))

    # -- revisiones

    def revisar(self):
        self.revisar_archivos()
        self.revisar_sintaxis()
        self.revisar_defaults()
        self.revisar_reglas()
        self.revisar_alias()
        return self

    def revisar_archivos(self):
        for ruta, motivo in self.s.ignorados:
            self.agregar('SUDO019', None, 'Se ignora %s (%s)' % (ruta, motivo), archivo=ruta, linea=0)
        if not self.sistema:
            return
        permitidos = self.p.get('archivos_permitidos', [])
        for ruta in self.s.archivos:
            try:
                st = os.stat(ruta)
            except OSError:
                continue
            prob = []
            if st.st_uid != 0:
                prob.append('dueño %s' % self._nombre_uid(st.st_uid))
            if st.st_gid != 0:
                prob.append('grupo %s' % self._nombre_gid(st.st_gid))
            if st.st_mode & 0o022:
                prob.append('permisos %04o (otros pueden escribir)' % (st.st_mode & 0o7777))
            elif st.st_mode & 0o7777 not in (0o440, 0o400, 0o640, 0o600):
                prob.append('permisos %04o (se espera 0440)' % (st.st_mode & 0o7777))
            if prob:
                sev = 'ERROR' if (st.st_uid != 0 or st.st_mode & 0o022) else 'WARN'
                self.agregar('SUDO002', None, '%s: %s' % (ruta, ', '.join(prob)), archivo=ruta, linea=0, sev=sev)
            if permitidos and ruta != self.s.principal and any(ruta.startswith(d.rstrip('/') + '/') for d in self.s.directorios) \
                    and not any(fnmatch.fnmatchcase(ruta, x) for x in permitidos):
                self.agregar('SUDO002', None, '%s no está entre los archivos permitidos por la política' % ruta, archivo=ruta, linea=0, sev='WARN')
        for d in self.s.directorios:
            try:
                st = os.stat(d)
            except OSError:
                continue
            if st.st_uid != 0 or st.st_mode & 0o022:
                self.agregar('SUDO002', None, 'Directorio %s: dueño %s, permisos %04o' % (d, self._nombre_uid(st.st_uid), st.st_mode & 0o7777), archivo=d, linea=0)

    def revisar_sintaxis(self):
        for e, msg in self.s.errores:
            self.agregar('SUDO001', e, msg, sev='WARN' if e is None else None)
        if not self.sistema:
            return
        vs = which('visudo')
        if not vs:
            return
        for ruta in self.s.archivos:
            try:
                p = subprocess.Popen([vs, '-c', '-q', '-f', ruta], stdout=subprocess.PIPE, stderr=subprocess.PIPE)
                out, err = p.communicate()
            except OSError:
                return
            if p.returncode != 0:
                txt = (decodificar(err) or decodificar(out)).strip().splitlines()
                txt = [x for x in txt if x.strip()]
                linea = 0
                for x in txt:
                    m = re.search(r'(?:line|línea)\s+(\d+)', x)
                    if m:
                        linea = int(m.group(1)); break
                self.agregar('SUDO001', None, '; '.join(txt[:3]) or 'visudo rechaza el archivo', archivo=ruta, linea=linea)

    def revisar_defaults(self):
        globales = {}
        for alcance, nombre, op, valor, e in self.s.defaults:
            if not alcance:
                globales[nombre] = (op, valor, e)
            # inseguros (en cualquier alcance)
            if nombre in ('authenticate', 'env_reset') and op == '!':
                self.agregar('SUDO016', e, 'Defaults%s !%s' % (alcance and ' ' + alcance, nombre))
            elif nombre in ('visiblepw',) and op != '!':
                self.agregar('SUDO016', e, 'Defaults visiblepw permite escribir la contraseña sin terminal (se puede capturar)', sev='WARN')
            elif nombre == 'setenv' and op != '!':
                self.agregar('SUDO016', e, 'Defaults%s setenv deja pasar cualquier variable de entorno (LD_PRELOAD)' % (alcance and ' ' + alcance))
            elif nombre in ('env_keep', 'env_check') and op in ('=', '+='):
                malas = [v for v in re.split(r'[\s"]+', valor) if v and v.split('=')[0] in ENV_PELIGROSAS]
                if malas:
                    self.agregar('SUDO016', e, '%s conserva %s: permite cargar código como root' % (nombre, ', '.join(sorted(set(malas)))))
            elif nombre == 'timestamp_timeout' and valor.startswith('-'):
                self.agregar('SUDO016', e, 'timestamp_timeout negativo: la contraseña nunca vuelve a pedirse', sev='WARN')
            elif nombre == 'use_pty' and op == '!':
                self.agregar('SUDO016', e, '!use_pty: un proceso en segundo plano puede seguir escribiendo en la terminal', sev='WARN')
        for req in self.p.get('defaults_requeridos', []):
            opciones = req.split('|')
            if not any(o in globales and globales[o][0] != '!' for o in opciones):
                self.agregar('SUDO015', None, 'Falta «Defaults %s»' % ' o '.join(opciones), archivo=self.s.principal, linea=0)

    def revisar_reglas(self):
        por_linea = {}
        self._faltan = {}
        # líneas que ya dan ALL como root: sus otros comandos no agregan riesgo (ya es root) y no se reportan uno por uno
        self._root_all = set()
        for r in self.s.reglas:
            if self.corre_como_root(r) and any(c == 'ALL' and not n for n, c, _ in self.s.expandir('cmnd', [r['comando']]) if r['comando']):
                self._root_all.add(id(r['entrada']))
        for r in self.s.reglas:
            e = r['entrada']
            u_exp = self.s.expandir('user', r['usuarios'])
            quien = self.quien(u_exp)
            for n, u, est in u_exp:
                if est == 'sin_definir':
                    self.agregar('SUDO013', e, '«%s» se usa como usuario pero no hay User_Alias con ese nombre' % u, usuario=u)
                elif not n and u != 'ALL':
                    if u.startswith('%') and not u.startswith('%:') and not self.existe_grupo(u[1:]):
                        self.agregar('SUDO018', e, 'El grupo %s no existe' % u[1:], usuario=u)
                    elif not u.startswith(('%', '+')) and not self.existe_usuario(u):
                        self.agregar('SUDO018', e, 'La cuenta %s no existe' % u, usuario=u)
            if r['runas_u']:
                for n, u, est in self.s.expandir('runas', r['runas_u']):
                    if est == 'sin_definir':
                        self.agregar('SUDO013', e, '«%s» se usa como Runas pero no hay Runas_Alias con ese nombre' % u, usuario=quien)
            for n, h, est in self.s.expandir('host', r['hosts']):
                if est == 'sin_definir':
                    self.agregar('SUDO013', e, '«%s» se usa como host pero no hay Host_Alias con ese nombre' % h, usuario=quien)
            if not r['comando']:
                self.agregar('SUDO001', e, 'Regla sin comando', usuario=quien)
                continue
            comandos = self.s.expandir('cmnd', [r['comando']])
            como_root = self.corre_como_root(r)
            sin_pass = r['tags'].get('PASSWD') is False
            noexec = r['tags'].get('EXEC') is False
            if r['tags'].get('SETENV') and not any(c == 'ALL' for _, c, _ in comandos):
                self.agregar('SUDO016', e, 'Etiqueta SETENV: el usuario puede pasar LD_PRELOAD y similares al comando', usuario=quien, comando=r['comando'])
            positivos = [c for n, c, _ in comandos if not n]
            negativos = [c for n, c, _ in comandos if n]
            for n, c, est in comandos:
                if est == 'sin_definir':
                    self.agregar('SUDO013', e, '«%s» se usa como comando pero no hay Cmnd_Alias con ese nombre' % c, usuario=quien, comando=c)
                    continue
                if n:
                    continue
                if c != 'ALL' and id(e) in self._root_all and como_root:
                    continue
                self.revisar_comando(e, r, quien, u_exp, c, como_root, sin_pass, noexec, bool(negativos))
            g = por_linea.setdefault(id(e), {'e': e, 'quien': quien, 'pos': set(), 'neg': []})
            g['pos'].update(positivos); g['neg'].extend(negativos)
        for k, (e, quien, lista) in self._faltan.items():
            self.agregar('SUDO012', e, '%d programa(s) de la regla no existen en este servidor: %s' % (len(lista), ', '.join(lista[:8]) + ('…' if len(lista) > 8 else '')),
                         usuario=quien, comando=lista[0] if len(lista) == 1 else '')
        for g in por_linea.values():
            if 'ALL' in g['pos'] and g['neg']:
                self.agregar('SUDO011', g['e'], 'Permite ALL y niega %d comando(s) (%s): se brinca copiando o renombrando el programa'
                             % (len(g['neg']), ', '.join(g['neg'][:5])), usuario=g['quien'], comando='ALL, !…')

    def revisar_comando(self, e, r, quien, u_exp, c, como_root, sin_pass, noexec, con_negacion):
        if c == 'ALL':
            if not como_root:
                return
            miembros = []
            for n, u, _ in u_exp:
                if u.startswith('%') and not n:
                    mm = self.miembros(u[1:])
                    if mm:
                        miembros.append('%s: %s' % (u, ', '.join(mm[:20]) + ('…' if len(mm) > 20 else '')))
            extra = (' · miembros ' + '; '.join(miembros)) if miembros else ''
            self.privilegiados.append({'usuarios': quien, 'sin_contrasena': sin_pass, 'archivo': e.archivo, 'linea': e.linea, 'miembros': miembros})
            permitido = self.permitido_root_completo(r['usuarios'], u_exp)
            if sin_pass:
                self.agregar('SUDO003', e, 'Cualquier comando como root sin contraseña' + extra, usuario=quien, comando='ALL',
                             sev='WARN' if permitido else None)
            elif not permitido:
                self.agregar('SUDO004', e, 'Cualquier comando como root' + extra, usuario=quien, comando='ALL')
            return
        if c.startswith('sudoedit'):
            archivos = c[len('sudoedit'):].strip()
            if not archivos or '*' in archivos or '?' in archivos or '[' in archivos:
                self.agregar('SUDO017', e, 'sudoedit sin ruta fija' if not archivos else 'sudoedit con comodín: %s' % archivos, usuario=quien, comando=c)
            else:
                for a in archivos.split():
                    mot = self.modificable(os.path.dirname(sin_escapes(a)))
                    if mot:
                        self.agregar('SUDO017', e, 'sudoedit en carpeta modificable: %s' % mot, usuario=quien, comando=c)
            return
        partes = c.split(None, 1)
        ruta = sin_escapes(partes[0])
        args = partes[1] if len(partes) > 1 else None          # None = cualquier argumento
        if args is not None and args.strip() in ('""', "''"):
            args = ''                                           # "" = ningún argumento
        if not ruta.startswith('/'):
            self.agregar('SUDO009', e, 'El comando «%s» no tiene ruta completa' % ruta, usuario=quien, comando=c); return
        nombre = os.path.basename(ruta)
        comodin_ruta = any(x in ruta for x in '*?[')
        if comodin_ruta:
            self.agregar('SUDO008', e, 'Comodín en la ruta del programa: %s' % ruta, usuario=quien, comando=c, sev='ERROR')
        if ruta.endswith('/'):
            self.agregar('SUDO008', e, 'Permite cualquier programa de la carpeta %s' % ruta, usuario=quien, comando=c, sev='ERROR')
        libres = args is None
        comodin = args is not None and any(x in args for x in '*?[')
        if comodin:
            self.agregar('SUDO008', e, 'Comodín en los argumentos: %s' % args, usuario=quien, comando=c)
        texto_args = 'con cualquier argumento' if libres else ('con comodines' if comodin else '')
        sev_exec = 'WARN' if noexec else None
        gtfo = set((GTFOBINS.get(nombre) or GTFOBINS.get(re.sub(r'[\d.]+$', '', nombre)) or '').split())
        ref = (' · GTFOBins: %s (https://gtfobins.org/gtfobins/%s/)' % (', '.join(sorted(gtfo)), nombre if nombre in GTFOBINS else re.sub(r'[\d.]+$', '', nombre))) if gtfo else ''
        ne = ' · tiene NOEXEC' if noexec else ''
        if nombre in SHELLS:
            self.agregar('SUDO005', e, '%s equivale a root completo%s' % (nombre, ref), usuario=quien, comando=c)
        elif nombre in INTERACTIVOS:
            self.agregar('SUDO006', e, '%s puede abrir un shell (editor, paginador o consola)%s%s' % (nombre, ne, ref), usuario=quien, comando=c, sev=sev_exec)
        elif nombre in CON_ARGUMENTOS or INTERPRETES.match(nombre) or gtfo & GTFO_SHELL:
            if libres or comodin:
                self.agregar('SUDO006', e, '%s %s permite ejecutar otros programas%s%s' % (nombre, texto_args, ne, ref), usuario=quien, comando=c, sev=sev_exec)
            elif nombre == 'systemctl' and args and args.split()[0] in SYSTEMCTL_PAGINA and '--no-pager' not in args:
                self.agregar('SUDO006', e, 'systemctl %s abre un paginador o editor desde el que se puede abrir un shell (agrega --no-pager)%s%s' % (args.split()[0], ne, ref),
                             usuario=quien, comando=c, sev=sev_exec)
            elif INTERPRETES.match(nombre) and args:
                script = sin_escapes(args.split()[0])
                if script.startswith('/'):
                    mot = self.modificable(script)
                    if mot:
                        self.agregar('SUDO010', e, 'El script %s se puede cambiar: %s' % (script, mot), usuario=quien, comando=c)
        elif nombre in ESCRITURA or gtfo & GTFO_ESCRITURA:
            if libres or comodin:
                self.agregar('SUDO007', e, '%s %s puede sobrescribir archivos del sistema%s' % (nombre, texto_args, ref), usuario=quien, comando=c)
        elif nombre in LECTURA or gtfo & GTFO_LECTURA:
            if libres or comodin:
                self.agregar('SUDO020', e, '%s %s puede leer cualquier archivo%s' % (nombre, texto_args, ref), usuario=quien, comando=c)
        if self.sistema and not comodin_ruta and not ruta.endswith('/'):
            real = self.s.real(ruta)
            if not os.path.exists(real):
                l = self._faltan.setdefault(id(e), (e, quien, []))[2]
                if ruta not in l:
                    l.append(ruta)
            else:
                mot = self.modificable(real)
                if mot:
                    self.agregar('SUDO010', e, mot, usuario=quien, comando=c)

    def revisar_alias(self):
        nombres = {'user': 'User_Alias', 'runas': 'Runas_Alias', 'host': 'Host_Alias', 'cmnd': 'Cmnd_Alias'}
        por_archivo = {}
        for tipo, defs in self.s.alias.items():
            for nombre, (items, e) in defs.items():
                if (tipo, nombre) not in self.s.alias_usados:
                    por_archivo.setdefault(e.archivo, []).append((e.linea, '%s %s' % (nombres[tipo], nombre), e))
        for archivo, l in sorted(por_archivo.items()):
            l.sort()
            self.agregar('SUDO014', l[0][2], '%d alias sin usar: %s' % (len(l), ', '.join(x[1] for x in l[:10]) + ('…' if len(l) > 10 else '')))

    # -- resultado

    def resultado(self, host, raiz):
        hs = sorted(self.hallazgos, key=lambda h: (h['estado'] != 'hallazgo', SEV_ORDEN.get(h['severidad'], 9), h['archivo'], h['linea'], h['regla']))
        cuenta = {'ERROR': 0, 'WARN': 0, 'INFO': 0}
        excep = 0
        for h in hs:
            if h['estado'] == 'hallazgo':
                cuenta[h['severidad']] = cuenta.get(h['severidad'], 0) + 1
            else:
                excep += 1
        estricto = bool(self.p.get('estricto'))
        cumple = cuenta['ERROR'] == 0 and (not estricto or cuenta['WARN'] == 0)
        return {'herramienta': 'sudo-auditor', 'version': VERSION, 'host': host, 'fecha': time.strftime('%Y-%m-%dT%H:%M:%S'),
                'politica': self.p.get('nombre', ''), 'raiz': raiz or '/', 'modo': 'sistema' if self.sistema else 'copia',
                'veredicto': 'CUMPLE' if cumple else 'NO CUMPLE', 'cumple': cumple, 'estricto': estricto,
                'resumen': {'errores': cuenta['ERROR'], 'advertencias': cuenta['WARN'], 'informativos': cuenta['INFO'], 'excepciones': excep,
                            'archivos': len(self.s.archivos), 'reglas': len(self.s.reglas)},
                'archivos': self.s.archivos, 'ignorados': [r for r, _ in self.s.ignorados],
                'privilegiados': self.privilegiados, 'hallazgos': hs}


# ---------------------------------------------------------------------------------------------- salida

def salida_texto(r, out):
    w = out.write
    w('sudo-auditor %s · %s · %s · política: %s\n' % (r['version'], r['host'], r['fecha'], r['politica']))
    w('Archivos revisados (%d): %s\n' % (len(r['archivos']), ', '.join(r['archivos'])))
    if r['ignorados']:
        w('Ignorados por sudo: %s\n' % ', '.join(r['ignorados']))
    w('\n')
    for h in r['hallazgos']:
        marca = 'EXCEPCIÓN' if h['estado'] == 'excepcion' else h['severidad']
        w('[%s] %s %s · %s:%s\n' % (marca, h['regla'], h['titulo'], h['archivo'], h['linea']))
        if h['usuario'] or h['comando']:
            w('    quién: %s · comando: %s\n' % (h['usuario'] or '-', h['comando'] or '-'))
        w('    %s\n' % h['detalle'])
        if h['estado'] == 'excepcion':
            w('    excepción: %s\n' % h['motivo'])
        elif h['regla'] in REGLAS:
            w('    qué hacer: %s\n' % REGLAS[h['regla']][3])
    s = r['resumen']
    if r['privilegiados']:
        w('\nRoot completo:\n')
        for p in r['privilegiados']:
            w('  · %s%s (%s:%s)\n' % (p['usuarios'], ' SIN contraseña' if p['sin_contrasena'] else '', p['archivo'], p['linea']))
    w('\n%s · %d error(es), %d advertencia(s), %d informativo(s), %d excepción(es) · %d regla(s) en %d archivo(s)\n'
      % (r['veredicto'], s['errores'], s['advertencias'], s['informativos'], s['excepciones'], s['reglas'], s['archivos']))


def csv_campo(v):
    v = text_type(v if v is not None else '')
    if any(c in v for c in ',"\n\r'):
        v = '"' + v.replace('"', '""') + '"'
    return v


def salida_csv(r, out):
    cols = ['host', 'fecha', 'severidad', 'regla', 'titulo', 'estado', 'archivo', 'linea', 'usuario', 'comando', 'detalle', 'motivo', 'entrada']
    out.write(','.join(cols) + '\n')
    for h in r['hallazgos']:
        fila = dict(h, host=r['host'], fecha=r['fecha'])
        out.write(','.join(csv_campo(fila.get(c)) for c in cols) + '\n')
    s = r['resumen']
    out.write(','.join(csv_campo(x) for x in [r['host'], r['fecha'], 'RESUMEN', '', r['veredicto'], '', '', '', '', '',
                                               '%d errores, %d advertencias, %d informativos, %d excepciones' % (s['errores'], s['advertencias'], s['informativos'], s['excepciones']), '', '']) + '\n')


def escritor(destino):
    if destino in (None, '-'):
        if PY2:                                                       # pragma: no cover
            return codecs.getwriter('utf-8')(sys.stdout)
        if hasattr(sys.stdout, 'reconfigure'):
            try:
                sys.stdout.reconfigure(encoding='utf-8')
            except Exception:
                pass
        return sys.stdout
    return io.open(destino, 'w', encoding='utf-8', newline='')


def cargar_politica(ruta):
    """Política: archivo JSON (--politica) o, si no se da, el texto JSON de la variable SUDO_AUDITOR_POLITICA."""
    p = dict(POLITICA_BASE)
    texto = leer_texto(ruta) if ruta else os.environ.get('SUDO_AUDITOR_POLITICA', '')
    if texto.strip():
        datos = json.loads(texto)
        if not isinstance(datos, dict):
            raise ValueError('La política debe ser un objeto JSON')
        desconocidas = set(datos) - set(POLITICA_BASE) - set(['descripcion', '_comentario'])
        if desconocidas:
            raise ValueError('Claves desconocidas en la política: %s' % ', '.join(sorted(desconocidas)))
        p.update(datos)
        for k, v in p.get('severidad', {}).items():
            if k not in REGLAS or v not in SEV_ORDEN:
                raise ValueError('Severidad inválida en la política: %s=%s' % (k, v))
    return p


def main(argv=None):
    ap = argparse.ArgumentParser(prog='sudo_shikata_auditor.py', formatter_class=argparse.RawDescriptionHelpFormatter,
        description='Auditor de sudo de solo lectura (GPL-3.0-or-later). Lee /etc/sudoers y sus incluidos, dice quién puede\n'
                    'llegar a root (directo o por escape a shell, datos de GTFOBins), encuentra reglas peligrosas y errores\n'
                    'de configuración, y da el veredicto CUMPLE / NO CUMPLE contra tu política. No cambia nada.',
        epilog='ejemplos:\n'
               '  sudo python3 sudo_shikata_auditor.py                      reporte en texto de este servidor\n'
               '  sudo python3 sudo_shikata_auditor.py --json              JSON para juntar resultados\n'
               '  sudo python3 sudo_shikata_auditor.py --csv out.csv       hallazgos en CSV\n'
               '  sudo python3 sudo_shikata_auditor.py --politica p.json   medir contra tu estándar\n'
               '  python3 sudo_shikata_auditor.py --raiz /copia            auditar una copia (no requiere root)\n'
               '  python3 sudo_shikata_auditor.py --reglas                 catálogo de las 20 reglas\n'
               '  ssh srv "sudo python3 - --json" < sudo_shikata_auditor.py   sin copiar nada al servidor\n\n'
               'código de salida: 0 cumple · 1 no cumple · 2 no se pudo revisar')
    ap.add_argument('--politica', help='archivo JSON con la política (ver politica.ejemplo.json)')
    ap.add_argument('--raiz', default='', help='revisar una copia: carpeta que contiene etc/sudoers (no revisa dueños, permisos ni programas)')
    ap.add_argument('--sudoers', default='/etc/sudoers', help='archivo principal (por defecto /etc/sudoers)')
    ap.add_argument('--json', nargs='?', const='-', metavar='ARCHIVO', help='resultado en JSON (a la salida o a ARCHIVO)')
    ap.add_argument('--csv', nargs='?', const='-', metavar='ARCHIVO', help='hallazgos en CSV (a la salida o a ARCHIVO)')
    ap.add_argument('--host', default=None, help='nombre a reportar (por defecto el del servidor)')
    ap.add_argument('--reglas', action='store_true', help='lista las reglas y sale')
    ap.add_argument('--version', action='version', version='sudo-auditor ' + VERSION)
    a = ap.parse_args(argv)
    if a.reglas:
        out = escritor('-')
        for k in sorted(REGLAS):
            sev, tit, desc, res = REGLAS[k]
            out.write('%s  %-5s  %s\n        %s\n        Qué hacer: %s\n' % (k, sev, tit, desc, res))
        out.flush()
        return 0
    try:
        politica = cargar_politica(a.politica)
        s = Sudoers(raiz=a.raiz, principal=a.sudoers).cargar()
        r = Auditor(s, politica, sistema=not a.raiz).revisar().resultado(a.host or socket.gethostname(), a.raiz)
    except (IOError, OSError, ValueError) as e:
        sys.stderr.write('sudo-auditor: %s\n' % e)
        return 2
    hecho = bool(a.json or a.csv)    # con --json o --csv no se imprime el texto
    if a.json:
        out = escritor(a.json); out.write(json.dumps(r, ensure_ascii=False, indent=2, sort_keys=False) + '\n'); out.flush()
        if a.json != '-':
            out.close()
    if a.csv:
        out = escritor(a.csv); salida_csv(r, out); out.flush()
        if a.csv != '-':
            out.close()
    if not hecho:
        out = escritor('-'); salida_texto(r, out); out.flush()
    return 0 if r['cumple'] else 1


if __name__ == '__main__':
    sys.exit(main())
