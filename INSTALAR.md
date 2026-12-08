# Shikata · instalación, uso sin internet y mantenimiento de librerías

Shikata está hecho para correr en un **servidor dedicado, incluso sin salida a internet**.
Todo lo que usa el navegador (Bootstrap, jQuery, iconos, fuentes, tablas, gráficas) va **dentro del proyecto** en `public/vendor/`;
ninguna página carga nada de un CDN. Lo de Python se instala dentro del proyecto (`.venv`, `.venv-csd`), sin tocar el sistema.

## 1. Requisitos del servidor

Tamaño de la máquina, distribuciones, puertos y lo que necesitan los servidores revisados: [`docs/REQUIREMENTS.md`](docs/REQUIREMENTS.md).

| Qué | Para qué | RHEL / Rocky / Alma | Debian / Ubuntu |
|---|---|---|---|
| PHP 8.2+ con `pdo_sqlite sqlite3 mbstring curl openssl sodium zip fileinfo posix iconv xml dom` | la aplicación | `dnf install php-cli php-pdo php-mbstring php-xml php-pecl-zip php-sodium php-process` (`php-process` trae `posix`, para cancelar corridas) | `apt install php-cli php-sqlite3 php-mbstring php-curl php-xml php-zip` (sodium viene incluido) |
| **Python 3.12+** con `venv` | Ansible (ansible-core 2.20 pide ≥ 3.12) y los reportes PDF | 10: `dnf install python3` · 8.10 y 9.4+: `dnf install python3.12` y luego `PYTHON=python3.12 bin/instalar_ansible.sh` | Debian 13 / Ubuntu 24.04+: `apt install python3 python3-venv` (Debian 12 y Ubuntu 22.04 traen uno más viejo) |
| `curl` y `openssl` (comandos) | bajar las fuentes OVAL; respaldos cifrados y firmas | `dnf install curl openssl` | `apt install curl openssl` |
| Cliente SSH | entrar a los servidores | `dnf install openssh-clients` | `apt install openssh-client` |
| `sshpass` (opcional) | medición CSD con usuario y contraseña | `dnf install sshpass` (EPEL) | `apt install sshpass` |
| OpenSSL 3.5+ (recomendado) | ML-KEM-768 / ML-DSA-65: respaldos cifrados y firmas **postcuánticos**. Con uno más viejo todo funciona, pero solo con X25519/Ed25519 (clásico) | versiones recientes de RHEL 10 y derivadas (revisa con `openssl version`) | Debian 13, Ubuntu 25.10+ |
| `cron` | programaciones automáticas | `dnf install cronie` | `apt install cron` |
| Google Cloud SDK (opcional) | solo si conectas Google Cloud | ver abajo | ver abajo |

**No** hace falta: node, npm, composer, base de datos externa ni servidor web aparte (puede ir detrás de Apache/nginx si quieres TLS).
Los servidores revisados solo necesitan SSH y Python (el que traen: 2.7, 3.6 o superior). Shikata **no instala ni deja nada** en ellos.

## 2. Instalar

### Con internet
```bash
tar xf shikata.tar.gz && cd shikata         # o git clone
bin/instalar_ansible.sh                      # .venv (ansible-core 2.20 + fpdf2) y .venv-csd (ansible-core 2.16)
bin/librerias.sh verificar                   # revisa que no falte nada
./iniciar.sh                                 # http://localhost:8090
```

### Sin internet
En una máquina **con** internet y **el mismo sistema y versión de Python** que el servidor:
```bash
bin/librerias.sh wheels                      # descarga a vendor/wheels/ todo lo de Python (~26 MB)
# otra versión de Python o plataforma: PY_VER=3.12 PLAT=manylinux2014_x86_64 bin/librerias.sh wheels
tar czf shikata-offline.tar.gz --exclude=node_modules --exclude=.venv --exclude=.venv-csd --exclude='storage/*' .
```
Copia el `.tar.gz` al servidor y ahí:
```bash
bin/instalar_ansible.sh                      # ve vendor/wheels/ e instala sin salir a la red (--no-index)
bin/librerias.sh verificar
./iniciar.sh
```
Los paquetes del sistema (PHP, python3, sshpass) se instalan desde el repositorio local o el Satellite / mirror de la organización.

### Programaciones (crontab)
```bash
crontab -e
* * * * * /usr/bin/php /ruta/shikata/bin/programador.php >> /ruta/shikata/storage/programador.log 2>&1
```
La pantalla **Automatización → Programaciones** avisa si el programador no está corriendo y muestra la línea exacta.

## 3. Qué funciones necesitan red (y la alternativa sin internet)

| Función | Necesita | Sin internet |
|---|---|---|
| Inventario de VMware, healthcheck, descubrimiento, cumplimiento, cuentas, CIS | red hacia el vCenter y los servidores (SSH), **no** internet | funciona igual |
| CVE (fuentes OVAL de Red Hat) | descargar `rhel-N.oval.xml.bz2` | descárgalo en otra máquina y súbelo en **Vulnerabilidades → Fuentes** (`/admin/cve/fuentes`) |
| Google Cloud | la API de Google (es un servicio en internet) | no aplica; si hay proxy, configúralo y `gcloud_ca` en `config/config.php` |
| OpenSCAP (estándares CIS) | el contenido SCAP en los servidores | instala `scap-security-guide` desde el repositorio local |

## 4. Mantener las librerías al día (el «Maven» de Shikata)

| Parte | Archivo que manda (como `pom.xml`) | Candado de versiones | Revisar vulnerabilidades |
|---|---|---|---|
| Web (JS, CSS, fuentes) | `package.json` | `package-lock.json` + `public/vendor/VERSIONES.json` (con huella SHA-256) | `npm audit` |
| Python | `requirements/shikata.txt`, `requirements/csd.txt` | versiones fijas `==` | `pip-audit` |
| PHP | — (no usa librerías de terceros) | — | — |

```bash
bin/librerias.sh revisar      # vulnerabilidades (npm audit, pip-audit) y versiones nuevas · requiere internet
bin/librerias.sh actualizar   # sube parches y menores, copia a public/vendor/, rehace VERSIONES.json y revisa
bin/librerias.sh verificar    # sin internet: archivos completos, sin CDNs y todo instalado
```
- node/npm solo hacen falta en la máquina de quien **mantiene** Shikata; el servidor nunca los usa.
- **Versiones mayores** (ej. jQuery 3 → 4, DataTables 2 → 3, ansible-core del `.venv`) se cambian a propósito:
  se edita `package.json` o `requirements/`, se corre `actualizar` / `bin/instalar_ansible.sh` y se prueba toda la app.
- `.venv-csd` se queda en **ansible-core 2.16**: es el último que habla con el Python de RHEL 7 y 8.
- En GitHub, `.github/dependabot.yml` abre un pull request cuando sale una versión nueva o una corrección de seguridad.
  Después de aceptar uno de npm corre `bin/librerias.sh copiar`.
- Redes con inspección TLS: los scripts usan solos el almacén de CAs del sistema.

## 5. Criptografía postcuántica

Todo usa solo lo que ya está en el servidor: la extensión **sodium** de PHP y el comando **openssl** (3.5 o más nuevo para la parte postcuántica). No hay librerías extra ni servicios externos. `bin/librerias.sh verificar` dice si el openssl trae ML-KEM y ML-DSA.

| Qué | Algoritmos | Dónde |
|---|---|---|
| Revisar el SSH de la flota | lee lo que anuncia cada `sshd` (sin iniciar sesión) y busca `mlkem768x25519-sha256` / `sntrup761x25519-sha512` | Seguridad → Preparación postcuántica |
| Respaldos cifrados | ML-KEM-768 + X25519 → HKDF-SHA256 → XChaCha20-Poly1305 | Administración → Respaldos cifrados |
| Firma de reportes Excel/PDF | ML-DSA-65 + Ed25519 (las dos deben ser válidas) | automática; se comprueba en Seguridad → Verificar documento |
| Credenciales guardadas | XSalsa20-Poly1305 con llave de 256 bits (simétrico: ya resiste a una computadora cuántica) | `storage/llaves/maestra.key` |

«Híbrido» = un algoritmo clásico y uno postcuántico juntos: si mañana se rompe uno (el clásico por una computadora cuántica, o el nuevo por un error aún no descubierto) el otro sigue protegiendo.

### Respaldos cifrados

1. En **Administración → Respaldos cifrados** da de alta una o más **llaves de destinatario** (de preferencia dos, guardadas por personas distintas). Se descarga **una sola vez** el archivo `.shkkey` con la llave privada (opcionalmente protegido con frase de paso, Argon2id); Shikata solo guarda la pública. Guárdalo **fuera** del servidor.
2. **Respaldar ahora**, o crea en Programaciones una del tipo **Respaldo cifrado** (por ejemplo diario a las 02:00). Contiene la base de datos (copia consistente con `VACUUM INTO`), `storage/llaves/` (incluida la llave maestra de las credenciales), `storage/known_hosts` y `config/config.php`. Se conservan los últimos 14 (`respaldos_conservar` en la configuración; carpeta `respaldos_dir`, por defecto `storage/respaldos_cifrados/`).
3. Para **restaurar**, en cualquier máquina con PHP + sodium y OpenSSL 3.5+ (sin red):

```bash
php bin/shikata_pq.php info      shikata_respaldo_AAAAMMDD_HHMMSS.tgz.shkpq          # para quién está cifrado
php bin/shikata_pq.php descifrar shikata_respaldo_AAAAMMDD_HHMMSS.tgz.shkpq mi_llave.shkkey
tar -xzf shikata_respaldo_AAAAMMDD_HHMMSS.tgz      # carpeta shikata/ con las mismas rutas del proyecto
# detén Shikata, copia shikata/storage/* y shikata/config/config.php a su lugar y vuelve a iniciarlo
```

Si el archivo se alteró o truncó, el descifrado falla y no deja nada a medias.

### Firma de reportes

Cada Excel y PDF que se descarga queda firmado (cabecera `X-Shikata-Firma`) y registrado. Las llaves de firma se crean solas en `storage/llaves/firma_*` (permisos 0600; van dentro del respaldo cifrado). Para comprobar un reporte súbelo en **Verificar documento**; para hacerlo fuera de Shikata descarga ahí su `.firma.json` y corre:

```bash
php bin/shikata_pq.php verificar reporte.pdf reporte.pdf.firma.json     # código de salida 0 = auténtico
```

### TLS híbrido postcuántico (HTTPS hacia Shikata)

Shikata sirve HTTP en `127.0.0.1`. Para entrar desde otras máquinas ponlo detrás de nginx o Apache con TLS 1.3 y el grupo híbrido **X25519MLKEM768** (lo soportan Chrome, Edge y Firefox actuales; los clientes viejos negocian X25519 sin problema). Requiere que nginx/Apache usen OpenSSL 3.5 o más nuevo (`nginx -V` / `httpd -V` muestran con cuál se compilaron).

nginx (1.25+):

```nginx
server {
    listen 443 ssl;
    http2 on;
    server_name shikata.ejemplo.local;
    ssl_certificate     /etc/pki/tls/certs/shikata.crt;
    ssl_certificate_key /etc/pki/tls/private/shikata.key;
    ssl_protocols TLSv1.3;
    ssl_ecdh_curve X25519MLKEM768:X25519:prime256v1;     # primero el híbrido postcuántico
    add_header Strict-Transport-Security "max-age=31536000" always;
    client_max_body_size 64m;
    location / {
        proxy_pass http://127.0.0.1:8090;
        proxy_set_header Host $host;
        proxy_set_header X-Forwarded-Proto https;
        proxy_read_timeout 600s;
    }
}
```

Apache (2.4.x con mod_ssl, mod_proxy y mod_proxy_http):

```apache
<VirtualHost *:443>
    ServerName shikata.ejemplo.local
    SSLEngine on
    SSLCertificateFile    /etc/pki/tls/certs/shikata.crt
    SSLCertificateKeyFile /etc/pki/tls/private/shikata.key
    SSLProtocol -all +TLSv1.3
    SSLOpenSSLConfCmd Groups X25519MLKEM768:X25519:prime256v1
    Header always set Strict-Transport-Security "max-age=31536000"
    ProxyPass        / http://127.0.0.1:8090/ timeout=600
    ProxyPassReverse / http://127.0.0.1:8090/
    RequestHeader set X-Forwarded-Proto https
</VirtualHost>
```

En RHEL y derivadas la política criptográfica del sistema (`update-crypto-policies --show`) también debe permitir el grupo; si no aparece en la negociación, revisa la documentación de tu versión para habilitar los algoritmos postcuánticos y hazlo solo con la aprobación de tu área de seguridad. Para comprobarlo desde otra máquina con OpenSSL 3.5+:

```bash
openssl s_client -connect shikata.ejemplo.local:443 -groups X25519MLKEM768 </dev/null 2>/dev/null | grep -i "negotiated group"
# Negotiated TLS1.3 group: X25519MLKEM768
```

En el navegador: herramientas de desarrollador → Seguridad → la conexión debe decir **X25519MLKEM768**.

## 6. Qué NO se publica
`storage/` (base de datos, bitácoras, respaldos, llaves), los entornos `.venv*`, `node_modules/`, `vendor/wheels/`
y el material propietario de cada organización (ej. listas de valores acordados de un estándar o scripts de terceros).
Ver `.gitignore`.

## 7. Licencias de terceros
Todas permiten redistribuirlas dentro del proyecto; cada una va junto a sus archivos:
Bootstrap, Bootstrap Icons, jQuery, OverlayScrollbars, AdminLTE, DataTables (MIT) · Inter, JetBrains Mono (OFL-1.1) en `public/vendor/`;
DejaVu Sans (licencia Bitstream Vera / dominio público) en `resources/fuentes_pdf/`; ansible-core (GPLv3) y fpdf2 (LGPLv3) se instalan aparte desde PyPI o `vendor/wheels/`.
