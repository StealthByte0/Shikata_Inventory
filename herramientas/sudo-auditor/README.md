# sudo-auditor (`sudo_shikata_auditor.py`)

> ⚠️ **Beta.** Rules and output may change between versions. Test it in a lab before using it across a fleet, and **talk to your security team first**: some EDR products flag Python code sent over SSH and run as root, and in one test a few hosts stopped answering SSH right after the run. Do not try to evade those controls. *(Documentación en español: [README.es.md](README.es.md).)*

## What it is

`sudo_shikata_auditor.py` is a **read-only sudo auditor**. It's a single Python file that reads a server's sudo configuration (`/etc/sudoers`, `/etc/sudoers.d/*` and any `#include`/`#includedir`). It understands aliases, `Defaults`, tags (`NOPASSWD`, `NOEXEC`, …) and *runas* users. Every rule is checked against 20 security controls and against your own policy, and the result is a verdict: **CUMPLE** (compliant) or **NO CUMPLE** (not compliant).

It's free software (GPL-3.0-or-later), written from scratch, and part of the Shikata project. It also works on its own, without Shikata.

The tool's messages are currently in Spanish. JSON keys and rule IDs are stable.

## What it's for

- **Find out who can really become root**, not just who has `ALL`. Anyone who can run `vi`, `less`, `find`, `tar`, `python`… as root counts too, because those programs can spawn a shell. The list comes from [GTFOBins](https://gtfobins.org): 455 programs, embedded in the script, so it works offline.
- **Catch the usual mistakes:**
  - `NOPASSWD: ALL`;
  - blacklists (`ALL, !/bin/su`) that can be bypassed by copying the binary;
  - wildcards and commands without a full path;
  - scripts that other users can modify;
  - `env_keep` with `LD_PRELOAD`;
  - sudoers files with bad permissions or that sudo silently ignores.
- **Measure compliance** with your internal or audit standard (CIS, PCI, ISO 27001). A JSON policy says who may have full root, which `Defaults` are mandatory, and which exceptions are approved, each with its reason.
- **Audit many servers without installing anything.** Pipe the script over SSH/Ansible on stdin and collect JSON or CSV. This is how Shikata uses it in *Security → Accounts and sudo*.
- **Review before you deploy.** `--raiz` audits a copy of the sudoers tree, such as a new template or a backup, before it reaches a server.

## Requirements

- Python 2.7 or 3.x (whatever the system ships). No extra packages, no internet.
- Root is needed to read `/etc/sudoers`. With `--raiz` it isn't.
- Optional: `visudo`, used to check syntax (SUDO001).
- Tested on RHEL 7, 8 and 9. Other Linux distributions should work but haven't been verified yet.

## Usage

```bash
sudo python3 sudo_shikata_auditor.py                          # human-readable report
sudo python3 sudo_shikata_auditor.py --json                   # JSON for other tools
sudo python3 sudo_shikata_auditor.py --csv findings.csv       # CSV
sudo python3 sudo_shikata_auditor.py --politica my_policy.json
python3 sudo_shikata_auditor.py --reglas                      # rule catalog
python3 sudo_shikata_auditor.py --help

# Without copying anything to the server:
ssh server 'sudo python3 - --json' < sudo_shikata_auditor.py > server.json

# Audit a copy, e.g. sudoers from a backup.
# This skips ownership, permission and binary checks.
python3 sudo_shikata_auditor.py --raiz /path/to/copy           # reads /path/to/copy/etc/sudoers
```

Exit codes:
- **0**: compliant.
- **1**: not compliant.
- **2**: could not audit, for example no permission to read `/etc/sudoers`.

Verdict: a server is **compliant** when no ERROR finding remains. With `"estricto": true`, WARN findings also count. Findings that match a policy exception are reported as `EXCEPCIÓN` and don't count.

## Rules

| Rule | Severity | What it detects |
|---|---|---|
| SUDO001 | ERROR | Invalid syntax (`visudo -c`) or lines that can't be parsed |
| SUDO002 | ERROR | Sudoers files or directories not owned by root or writable by others; files outside the ones allowed by the policy |
| SUDO003 | ERROR | Full root **without password** (`NOPASSWD: ALL`) |
| SUDO004 | WARN | Full root with password, unless the user is in `root_completo_permitido` |
| SUDO005 | ERROR | Shells, `su`, `sudo`, `pkexec`… allowed directly |
| SUDO006 | ERROR | Commands with a shell escape (editors, pagers, interpreters, `find`, `awk`, `tar`…) and free arguments. WARN when tagged `NOEXEC:` |
| SUDO007 | ERROR | Commands that can **write** any file as root (`cp`, `tee`, `dd`, `chmod`…) with free arguments |
| SUDO008 | WARN | Wildcards in arguments. ERROR when the wildcard is in the program path |
| SUDO009 | ERROR | Command without a full path |
| SUDO010 | ERROR | Program or script that someone other than root can modify (the file itself or its directory) |
| SUDO011 | ERROR | Blacklists: `ALL, !/bin/su` doesn't protect anything, because the binary can be copied |
| SUDO012 | INFO | Programs in a rule that don't exist on the server |
| SUDO013 | WARN | Alias used but not defined |
| SUDO014 | INFO | Aliases defined but never used |
| SUDO015 | WARN | Missing `Defaults` required by the policy. Default list: `use_pty`, `logfile`, `secure_path` |
| SUDO016 | ERROR | Unsafe `Defaults` or tags: `!authenticate`, `!env_reset`, `env_keep` with `LD_PRELOAD`/`PYTHONPATH`…, `SETENV`, `visiblepw`, negative `timestamp_timeout` |
| SUDO017 | WARN | `sudoedit` with wildcards or on directories that others can write |
| SUDO018 | INFO | Users or groups named in rules that don't exist |
| SUDO019 | INFO | Files in `sudoers.d` that sudo ignores (names with a `.` or ending in `~`) |
| SUDO020 | WARN | Commands that can **read** any file as root (`cat`, `tail`, `base64`…) with free arguments |

When a line already grants `ALL` as root, its other commands are not reported one by one: the finding is the `ALL`.

## Policy

The policy is a JSON file with your standard. Every key is optional; see `politica.ejemplo.json`.

```json
{
  "nombre": "My organization's standard",
  "root_completo_permitido": ["root", "%wheel", "ADMINS"],
  "defaults_requeridos": ["use_pty", "logfile", "secure_path"],
  "severidad": {"SUDO012": "WARN"},
  "ignorar_reglas": ["SUDO014"],
  "excepciones": [
    {"regla": "SUDO006", "usuario": "oracle", "comando": "/usr/bin/vi /etc/oratab", "motivo": "Approved in change 1234"}
  ],
  "archivos_permitidos": ["/etc/sudoers.d/[0-9][0-9][0-9]_*"],
  "estricto": false
}
```

What each key means:
- `root_completo_permitido`: users, `%groups` or aliases allowed to have full root. Without a policy, only `root` is.
- `defaults_requeridos`: `"logfile|syslog"` is satisfied by either one.
- `excepciones`: `regla` (or `*`), plus optionally `usuario`, `comando` and `archivo`, all with shell-style wildcards (`fnmatch`).
- `SUDO_AUDITOR_POLITICA`: the policy can also be passed in this environment variable, as JSON text. Useful when the script is piped on stdin.

## JSON output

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

## Tests

```bash
python3 pruebas/correr.py      # runs the cases in pruebas/casos.json in --raiz mode
```

## Updating the GTFOBins data

```bash
python3 actualizar_gtfobins.py                     # downloads from GitHub and rewrites the block inside the script
python3 actualizar_gtfobins.py --local _gtfobins   # from a local copy of the repository, offline
```

## Credits and license

Copyright (C) 2026 Shikata project and contributors. Distributed under the **GNU General Public License v3.0 or later** (see `LICENSE`).

An original implementation written from public documentation: `man sudoers`, the CIS Benchmarks and GTFOBins. It contains no code, messages or rules from proprietary tools.

**GTFOBins** data (© its authors, <https://github.com/GTFOBins/GTFOBins.github.io>, GPL-3.0) is used only as a list of programs and their functions. No exploitation examples are copied.

---

by **bl4ckd34thz** · [x.com/bl4ckd34thz](https://x.com/bl4ckd34thz)
