# Shikata Inventory

> ⚠️ **Beta.** Shikata is a small personal project in active development. It works and is used daily, but expect rough edges, breaking changes between versions and partial English translation. **Try it in a lab first, never point it at production without testing.** Feedback and issues are very welcome.

**Shikata** is a self-hosted, multi-account web console for Linux infrastructure teams. It builds a live server inventory from VMware vCenter, Google Cloud and SSH, and on top of that inventory runs read-only security and health checks: compliance (CIS via OpenSCAP), vulnerabilities (Red Hat OVAL), privileged accounts and sudo, SSH post-quantum readiness, health checks and software discovery. Results go to dashboards, Excel and PDF reports.

Everything runs **from one server, without agents**: Shikata connects over SSH (through bastions if needed), runs its checks with the Python the target already has, and **leaves no files behind**. It works **fully offline**: all web libraries are bundled.

## Screenshots

| Login | Dashboard |
|---|---|
| ![Shikata login](docs/screenshots/login.png) | ![Shikata dashboard](docs/screenshots/dashboard.png) |
| **Server inventory** (VMware + what each server reports) | **Relationship map** (site → vSphere cluster → ESX host → server) |
| ![Server inventory](docs/screenshots/servers.png) | ![Relationship map](docs/screenshots/map.png) |
| **Discovered software** | **Vulnerabilities (Red Hat OVAL)** |
| ![Discovered software](docs/screenshots/discovery.png) | ![Vulnerabilities](docs/screenshots/vulnerabilities.png) |
| **VMs in VMware** | |
| ![VMs in VMware](docs/screenshots/vmware.png) | |

*Screenshots come from a demo database: every hostname, IP address (RFC 5737 / RFC 6598 ranges), site, account and user is fictitious. The UI is partially translated; some labels still show in Spanish.*

## Features

| Area | What it does |
|---|---|
| **Inventory** | Sweeps vCenter (VMs, power, IPs, datacenter, UUID) and GCP (via IAP), then collects real OS data over SSH. Physical hosts and IP lists via Ansible inventories. Tracks changes between sweeps. |
| **Discovery** | Detects what runs on each server: app servers, databases, SAP, message brokers, containers, clusters, monitoring/security/backup agents, Java versions. |
| **Health** | Server and cluster health checks (disk, memory, CPU, failed units, mounts, NTP, Pacemaker/Corosync, Oracle RAC, Veritas VCS) with trend against the previous run. |
| **Compliance** | CIS Level 1/2 with OpenSCAP: measure, simulate and apply remediations (canary → batches, `/etc` backup first). Import your own standards from Excel. |
| **Vulnerabilities** | Pending security advisories and CVEs per server from Red Hat OVAL data (downloadable offline). |
| **Accounts & sudo** | Who reaches root (directly or via shell escapes), expired/expiring accounts, expected roles, and sudo rule auditing with **sudo-auditor** (bundled, GPL-3.0). |
| **Post-quantum readiness** | Reads each server's SSH key exchange offer (without logging in) and flags hybrid PQ (`mlkem768x25519`, `sntrup761x25519`) vs. classic and weak algorithms. |
| **Crypto** | Hybrid post-quantum encrypted backups (ML-KEM-768 + X25519) and signed reports (ML-DSA-65 + Ed25519) that can be verified outside Shikata. |
| **Automation** | Scheduled runs (cron-like), progress bars, audit log. |
| **Multi-account** | Several customers/projects in one install, each with its own servers, credentials, environments and logo; roles (admin / operator / read-only). |
| **i18n** | Spanish and English (switch in the top bar or on the login page). English coverage is partial in this beta. |

## Bundled tool: sudo-auditor

[`herramientas/sudo-auditor/`](herramientas/sudo-auditor/) contains `sudo_shikata_auditor.py`, a standalone read-only sudoers auditor (Python 2.7/3, stdlib only, 20 rules, GTFOBins data embedded). It also works on its own, without Shikata. **Also beta** — see its README.

## Quick start

### Docker (example)

```bash
git clone https://github.com/StealthByte0/Shikata_Inventory.git
cd Shikata_Inventory
docker compose up -d --build
# open http://localhost:8090 and create the administrator account
```

Data (database, logs, keys, backups) lives in the `shikata-storage` volume. The compose file publishes the port on `127.0.0.1` only; put a TLS reverse proxy in front if other people will use it. The Docker setup is an example and has not been tested on every platform yet.

### Native (Linux)

Requirements: PHP 8.2+ (`pdo_sqlite sqlite3 mbstring curl openssl sodium zip fileinfo posix iconv xml dom`), **Python 3.12+** with `venv`, OpenSSH client, `curl`, `openssl`, `cron`; optionally `sshpass`, OpenSSL 3.5+ (post-quantum crypto) and the Google Cloud SDK.
Hardware sizing, supported distributions, network ports and what the inspected servers need: **[`docs/REQUIREMENTS.md`](docs/REQUIREMENTS.md)**.
On RHEL/Rocky/Alma 8.10 or 9.4+ install `python3.12` and run `PYTHON=python3.12 bin/instalar_ansible.sh`.

```bash
git clone https://github.com/StealthByte0/Shikata_Inventory.git && cd Shikata_Inventory
bin/instalar_ansible.sh        # creates .venv with ansible-core + fpdf2
bin/librerias.sh verificar     # checks that nothing is missing
./iniciar.sh                   # http://localhost:8090 (listens on 127.0.0.1 only)
```

For scheduled runs add to the crontab of the same user:

```
* * * * * /usr/bin/php /path/to/Shikata_Inventory/bin/programador.php >> /path/to/Shikata_Inventory/storage/programador.log 2>&1
```

Offline installs, library updates, post-quantum TLS for nginx/Apache and more details are in [`INSTALAR.md`](INSTALAR.md) (Spanish).

## How it touches your servers

- **Read-only by default.** Every scan, measurement and review only reads. Changes (applying CIS remediations) require an explicit simulate → canary → batches flow, an `/etc` backup and, for protected environments, a typed confirmation.
- **No agents, no leftovers.** Scripts travel inside the SSH command (or stdin) and temporary files go to `/dev/shm` and are removed.
- **Production is protected.** Environments marked as protected ask for authorization before Shikata logs in, and that decision is written to the audit log.
- **Security tools may react.** Some EDR products flag scripts sent to an interpreter over SSH as root. Talk to your security team before running scans across a fleet. Do not try to evade those controls.
- Credentials are stored encrypted (libsodium) in the local SQLite database.

## Bring your own

Some features take material that is **not** part of this repository because it belongs to other organizations:

- **Proprietary compliance standards** (e.g. a corporate security baseline): import them from Excel in *Security → Standards*; the matching measurement playbook goes in `csd/` (not included).
- **Third-party sudo checkers**: if you have one licensed, Shikata can show its verdict next to sudo-auditor's.

## Project layout

```
app/            PHP application (controllers, services, views)
ansible/        read-only playbooks used by the scans
bin/            CLI tools, scheduler, installers
database/       SQLite schema (migrations run automatically)
herramientas/   standalone tools (sudo-auditor)
lang/           UI translations (lang/en.php)
public/         web root and bundled web libraries
storage/        runtime data (created on first run, never committed)
```

## Status

Beta. Known gaps:
- English translation covers the main screens. The user manual (`/ayuda`) and some messages are still Spanish only.
- The focus is the RHEL family (RHEL/Rocky/Alma 7–10). Other distributions are only partially supported.
- The web app has no automated test suite yet (sudo-auditor has its own tests).
- The Docker setup is an example and still needs testing on more platforms.

## Roadmap — next versions

Shikata will keep improving release by release. These are the plans and ideas, not promises:

- **Full English UI**, including the user manual and sudo-auditor messages.
- **Tests and CI** (syntax, unit tests for the critical parts, ansible-lint/shellcheck) on every pull request.
- **Tested container image** published to a registry, plus a demo mode with sample data so you can try Shikata without real servers.
- **More platforms**: Debian/Ubuntu/SUSE checks, and more hypervisors and clouds.
- **Custom playbook catalog**: your own read-only checks, plugged in from the UI.
- **REST API** with tokens to integrate with other tools.
- **sudo-auditor**: more rules, fewer false positives, and safer remote execution after feedback from security teams.
- UX polish across screens and reports.

Ideas and votes are welcome in the issues.

## Contributing

Issues and pull requests are welcome — see [CONTRIBUTING.md](CONTRIBUTING.md). Please report security problems privately as described in [SECURITY.md](SECURITY.md).

## License

Shikata is free software under the **GNU General Public License v3.0 or later** — see [LICENSE](LICENSE). Bundled third-party components keep their own licenses — see [THIRD_PARTY_NOTICES.md](THIRD_PARTY_NOTICES.md).

This software is provided **without any warranty**. You are responsible for having authorization to scan the systems you point it at.

---

by **bl4ckd34thz** · [x.com/bl4ckd34thz](https://x.com/bl4ckd34thz)
