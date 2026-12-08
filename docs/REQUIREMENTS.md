# Shikata — host requirements

What the machine that **hosts** Shikata needs, and what the servers it **inspects** need.
Shikata has no agents: everything below is about the Shikata host unless a section says otherwise.

## 1. Hardware

| Fleet size | vCPU | RAM | Disk (free) |
|---|---|---|---|
| Lab / up to ~100 servers | 2 | 4 GB | 10 GB |
| ~100–1,000 servers | 4 | 8 GB | 20 GB |
| More than 1,000 servers | 8 | 16 GB | 40 GB+ |

- **CPU and RAM** are driven by Ansible parallelism: by default 25 servers at a time (`forks` in `config/config.php`). Lower it on small hosts.
- **Disk**: the application with both Python environments takes about 0.5 GB. Data is small (≈ 5 MB of database for ~570 servers); what grows is `storage/`: encrypted backups, job logs, CVE sources (≈ 12 MB per RHEL version) and OpenSCAP reports. Rotate or move old backups.
- x86_64 is the tested platform. aarch64 should work with the distribution packages, but it has not been tested.

## 2. Operating system

Any recent Linux that ships the versions below. These are known to provide them out of the box or from their standard repositories:

| Distribution | PHP 8.2+ | Python 3.12+ | Notes |
|---|---|---|---|
| RHEL / Rocky / Alma **10** | ✔ | ✔ | OpenSSL 3.5 in recent minor releases → post-quantum features |
| RHEL / Rocky / Alma **9.4+** | `dnf module enable php:8.2` (or newer stream) | `dnf install python3.12` | run the installer with `PYTHON=python3.12` |
| RHEL / Rocky / Alma **8.10** | `dnf module enable php:8.2` | `dnf install python3.12` | same as 9 |
| **Debian 13** (trixie) | ✔ 8.4 | ✔ 3.13 | used by the Docker example |
| **Ubuntu 24.04+** | ✔ 8.3 | ✔ 3.12 | |

Not enough out of the box: Debian 12 and Ubuntu 22.04 (their Python is older than 3.12).

## 3. Software on the Shikata host

### Required

| Component | Why | RHEL family | Debian / Ubuntu |
|---|---|---|---|
| **PHP 8.2+** (CLI), extensions `pdo_sqlite sqlite3 mbstring curl openssl sodium zip fileinfo posix iconv xml dom` | the application (tested on 8.4) | `php-cli php-pdo php-mbstring php-xml php-pecl-zip php-sodium php-process` (`php-process` provides `posix`, needed to cancel jobs) | `php-cli php-sqlite3 php-mbstring php-curl php-xml php-zip` |
| **Python 3.12+** with `venv` | Ansible (ansible-core 2.20 needs ≥ 3.12) and PDF reports; installed inside the project, the system Python is not touched | `python3.12` | `python3 python3-venv` |
| **OpenSSH client** | connecting to servers and bastions | `openssh-clients` | `openssh-client` |
| **curl** (command) | downloading Red Hat OVAL feeds | `curl` | `curl` |
| **OpenSSL** (command) | encrypted backups and report signatures | `openssl` | `openssl` |
| **cron** | scheduled jobs (or run `bin/programador.php` in a loop, as the Docker example does) | `cronie` | `cron` |
| coreutils `timeout` | time limits for external commands | base system | base system |

### Optional

| Component | When |
|---|---|
| `sshpass` | password-based SSH for CSD measurements (RHEL: EPEL) |
| **OpenSSL 3.5+** | ML-KEM-768 / ML-DSA-65 (post-quantum backups and signatures). Older versions work with X25519/Ed25519 only |
| Google Cloud SDK (`gcloud`) | only if you connect Google Cloud projects |
| nginx or Apache with PHP-FPM | to serve Shikata to other people over HTTPS (see §5) |

Not needed: Node.js/npm, Composer, an external database or an application server. All web libraries are bundled in `public/vendor/`; Node.js is only for maintainers who update them.

## 4. Network

| Direction | Destination | Port | Needed for |
|---|---|---|---|
| inbound | Shikata | 8090 on 127.0.0.1 (built-in server) or 443 (reverse proxy) | web UI |
| outbound | servers and bastions | 22/TCP | inventory, checks, scans |
| outbound | vCenter | 443/TCP | VMware inventory and change monitoring |
| outbound | Google APIs | 443/TCP | Google Cloud (optional; proxy supported) |
| outbound | security.access.redhat.com | 443/TCP | CVE feeds (optional: they can be uploaded by hand) |
| outbound | your OpenID Connect provider | 443/TCP | single sign-on (optional) |
| outbound | SMTP server / webhook URLs | 25, 465, 587 / 443 | change alerts (optional) |

Shikata works fully **offline**: see `INSTALAR.md` for installing the Python packages from `vendor/wheels/`.

## 5. Running it safely

- The built-in server (`./iniciar.sh`, `php -S`) is for a single user on that machine: keep it on `127.0.0.1`.
- For a team, put it behind **nginx or Apache + PHP-FPM with HTTPS** (TLS is also required for single sign-on). The session cookie becomes `Secure` and HSTS is sent automatically over HTTPS.
- Run it under a **dedicated, unprivileged system user**. Shikata creates its files with `umask 077`; whoever controls that user has the master key (`storage/llaves/maestra.key`) and therefore the stored credentials.
- Back up `storage/` (database, keys, anchors). The built-in encrypted backups are under *Administration → Encrypted backups*.
- A browser from the last two years (Chrome, Edge, Firefox, Safari). No plugins.

## 6. Servers inspected by Shikata

| What | Notes |
|---|---|
| SSH reachable from the Shikata host (directly or through a bastion) | key, password or key + passphrase |
| Python already on the server | 2.7, 3.6 or newer (RHEL 7–10 work as shipped) |
| An account with `sudo` | for checks that read root-only files; the credential decides whether `sudo` is used |
| `openscap-scanner` and `scap-security-guide` | only for the CIS / OpenSCAP module; Shikata checks for them and does not install them |

Nothing is installed and no files are left behind on inspected servers: scripts travel through the SSH session and temporary files go to `/dev/shm` and are removed.
