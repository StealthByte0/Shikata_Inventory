# sudo-auditor (`sudo_shikata_auditor.py`)

Auditoría de **solo lectura** de la configuración de `sudo` (`/etc/sudoers` y todo lo que incluye). Encuentra reglas que dan root sin querer, errores de configuración y desviaciones de tu propia política, y dice si el servidor **cumple** o **no cumple**.

- Un solo archivo de Python, solo librería estándar. Corre con el Python que ya trae el servidor (2.7 o 3.x): RHEL/CentOS/Rocky/Alma 7–10, Debian, Ubuntu, SUSE.
- No cambia nada, no instala nada y no deja archivos. Se puede mandar por stdin sin copiarlo al servidor.
- Las reglas de escape a shell, escritura y lectura de archivos usan los datos de [GTFOBins](https://gtfobins.org) (455 programas), incluidos en el archivo: funciona sin internet.
- Licencia **GPL-3.0-or-later**.

## ¿Qué es?

`sudo_shikata_auditor.py` es un **auditor de sudo**: un script de Python que lee la configuración de sudo de un servidor Linux/Unix (`/etc/sudoers`, `/etc/sudoers.d/*` y cualquier `#include`), entiende los alias, `Defaults`, etiquetas (`NOPASSWD`, `NOEXEC`…) y usuarios *runas*, y evalúa cada regla contra 20 controles de seguridad y contra tu política. Al final da un veredicto: **CUMPLE** o **NO CUMPLE**.

Es software libre (GPL-3.0), hecho desde cero, y forma parte del proyecto Shikata, aunque también funciona solo, sin Shikata.

## ¿Para qué sirve?

- **Saber quién puede ser root de verdad**, no solo quién tiene `ALL`: también quien tiene `vi`, `less`, `find`, `tar`, `python`… como root, porque desde esos programas se abre una shell ([GTFOBins](https://gtfobins.org)).
- **Encontrar huecos típicos**: `NOPASSWD: ALL`, listas negras (`ALL, !/bin/su`) que se brincan copiando el programa, comodines, comandos sin ruta completa, scripts que otro usuario puede modificar, `env_keep` con `LD_PRELOAD`, archivos de sudoers con permisos malos o que sudo ignora.
- **Medir cumplimiento** de un estándar interno o de auditoría (CIS, PCI, ISO 27001): defines en un JSON quién puede tener root, qué `Defaults` son obligatorios y las excepciones aprobadas (con su motivo), y la herramienta dice si cumple.
- **Revisar muchos servidores** sin instalar nada: se manda por SSH/Ansible por stdin y regresa JSON o CSV para juntar los resultados (así lo usa Shikata en *Seguridad → Cuentas y sudo*).
- **Revisar antes de aplicar**: con `--raiz` audita una copia de los sudoers (una plantilla nueva, un respaldo) antes de ponerla en un servidor.

## Requisitos

- Python 2.7 o 3.x (el que ya trae el sistema). No necesita paquetes extra ni internet.
- Leer `/etc/sudoers` requiere root (`sudo`). Con `--raiz` no.
- Opcional: `visudo` para validar la sintaxis (SUDO001).

## Uso

```bash
sudo python3 sudo_shikata_auditor.py                          # reporte legible
sudo python3 sudo_shikata_auditor.py --json                   # JSON para otras herramientas
sudo python3 sudo_shikata_auditor.py --csv hallazgos.csv      # CSV
sudo python3 sudo_shikata_auditor.py --politica mi_politica.json
python3 sudo_shikata_auditor.py --reglas                      # catálogo de reglas

# Sin copiar nada al servidor:
ssh servidor 'sudo python3 - --json' < sudo_shikata_auditor.py > servidor.json

# Revisar una copia (por ejemplo, sudoers sacados de un respaldo). No revisa dueños, permisos ni programas:
python3 sudo_shikata_auditor.py --raiz /ruta/a/la/copia       # lee /ruta/a/la/copia/etc/sudoers
```

Código de salida: **0** cumple · **1** no cumple · **2** no se pudo revisar (por ejemplo, sin permisos para leer `/etc/sudoers`).

Veredicto: **cumple** si no queda ningún hallazgo de severidad ERROR (con `"estricto": true`, tampoco WARN). Los hallazgos que coinciden con una excepción de la política se reportan como `EXCEPCIÓN` y no cuentan.

## Reglas

| Regla | Severidad | Qué detecta |
|---|---|---|
| SUDO001 | ERROR | Sintaxis inválida (`visudo -c`) o líneas que no se entienden |
| SUDO002 | ERROR | Archivo o directorio de sudoers que no es de root o que otros pueden escribir; archivos fuera de los permitidos por la política |
| SUDO003 | ERROR | Root completo **sin contraseña** (`NOPASSWD: ALL`) |
| SUDO004 | WARN | Root completo con contraseña (si no está en `root_completo_permitido`) |
| SUDO005 | ERROR | Shell, `su`, `sudo`, `pkexec`… permitidos directamente |
| SUDO006 | ERROR | Comando con escape a shell: editores, paginadores, intérpretes, `find`, `awk`, `tar`… con argumentos libres (WARN si tiene `NOEXEC:`) |
| SUDO007 | ERROR | Comando que puede **escribir** cualquier archivo como root (`cp`, `tee`, `dd`, `chmod`…) con argumentos libres |
| SUDO008 | WARN | Comodines en argumentos (ERROR si están en la ruta del programa) |
| SUDO009 | ERROR | Comando sin ruta completa |
| SUDO010 | ERROR | Programa o script modificable por alguien distinto de root (él o su carpeta) |
| SUDO011 | ERROR | Lista negra: `ALL, !/bin/su` no protege (se brinca copiando el programa) |
| SUDO012 | INFO | Programas de la regla que no existen en el servidor |
| SUDO013 | WARN | Alias usado sin definir |
| SUDO014 | INFO | Alias definidos sin usar |
| SUDO015 | WARN | Falta un `Defaults` que pide la política (por defecto `use_pty`, `logfile`, `secure_path`) |
| SUDO016 | ERROR | `Defaults` o etiquetas inseguras: `!authenticate`, `!env_reset`, `env_keep` con `LD_PRELOAD`/`PYTHONPATH`…, `SETENV`, `visiblepw`, `timestamp_timeout` negativo |
| SUDO017 | WARN | `sudoedit` con comodines o sobre carpetas que otros pueden escribir |
| SUDO018 | INFO | Cuentas o grupos nombrados en las reglas que no existen |
| SUDO019 | INFO | Archivos de `sudoers.d` que sudo ignora (con `.` en el nombre o terminados en `~`) |
| SUDO020 | WARN | Comando que puede **leer** cualquier archivo como root (`cat`, `tail`, `base64`…) con argumentos libres |

Si una línea ya da `ALL` como root, sus demás comandos no se reportan uno por uno: el hallazgo es el `ALL`.

## Política

Un JSON con tu estándar (todas las claves son opcionales; ver `politica.ejemplo.json`):

```json
{
  "nombre": "Estándar de mi organización",
  "root_completo_permitido": ["root", "%wheel", "ADMINS"],
  "defaults_requeridos": ["use_pty", "logfile", "secure_path"],
  "severidad": {"SUDO012": "WARN"},
  "ignorar_reglas": ["SUDO014"],
  "excepciones": [
    {"regla": "SUDO006", "usuario": "oracle", "comando": "/usr/bin/vi /etc/oratab", "motivo": "Aprobado en el cambio 1234"}
  ],
  "archivos_permitidos": ["/etc/sudoers.d/[0-9][0-9][0-9]_*"],
  "estricto": false
}
```

- `excepciones`: `regla` (o `*`), y opcionalmente `usuario`, `comando` y `archivo` con comodines de shell (`fnmatch`).
- `defaults_requeridos`: `"logfile|syslog"` se cumple con cualquiera de los dos.
- También se puede pasar en la variable de entorno `SUDO_AUDITOR_POLITICA` (texto JSON), útil al mandar el script por stdin.

## Salida JSON

```json
{
  "herramienta": "sudo-auditor", "version": "1.0.0", "host": "srv01", "fecha": "2026-12-06T23:30:00",
  "veredicto": "NO CUMPLE", "cumple": false,
  "resumen": {"errores": 2, "advertencias": 3, "informativos": 1, "excepciones": 1, "archivos": 4, "reglas": 37},
  "archivos": ["/etc/sudoers", "/etc/sudoers.d/10_web"],
  "privilegiados": [{"usuarios": "%wheel", "sin_contrasena": false, "archivo": "/etc/sudoers", "linea": 107, "miembros": ["%wheel: ana, luis"]}],
  "hallazgos": [{"regla": "SUDO006", "severidad": "ERROR", "titulo": "…", "archivo": "…", "linea": 3, "usuario": "ops",
                 "comando": "/usr/bin/find", "detalle": "…", "entrada": "…", "estado": "hallazgo", "motivo": ""}]
}
```

## Pruebas

```bash
python3 pruebas/correr.py      # casos de pruebas/casos.json en modo --raiz
```

## Actualizar los datos de GTFOBins

```bash
python3 actualizar_gtfobins.py                  # baja de GitHub y reescribe el bloque dentro de sudo_shikata_auditor.py
python3 actualizar_gtfobins.py --local _gtfobins  # desde una copia local del repositorio, sin red
```

## Créditos y licencia

Copyright (C) 2026 Proyecto Shikata y colaboradores. Se distribuye bajo la **GNU General Public License v3.0 o posterior** (ver `LICENSE`).

Implementación propia, escrita desde cero a partir de documentación pública: `man sudoers`, CIS Benchmarks y GTFOBins. No contiene código, mensajes ni reglas de herramientas propietarias.

Los datos de **GTFOBins** (© sus autores, <https://github.com/GTFOBins/GTFOBins.github.io>, GPL-3.0) se usan solo como lista de programas y funciones. No se copian los ejemplos de explotación.
