# Security policy

Shikata is **beta** software that logs in to servers over SSH and stores credentials. Please treat security reports seriously and report them privately.

## Reporting a vulnerability

- **Do not open a public issue** for security problems.
- Use GitHub's private reporting: *Security → Report a vulnerability* on this repository.
- Include affected version/commit, steps to reproduce and impact. A proof of concept against your own lab is fine; never test against systems you are not authorized to use.

You'll get an answer as soon as possible. This is a small project maintained in spare time, so please be patient.

## Supported versions

Only the latest commit on `main` receives fixes during the beta.

## Hardening tips

- Keep Shikata on `127.0.0.1` (default) and put a TLS reverse proxy in front if others need access.
- Use dedicated, least-privilege SSH accounts for scans; prefer keys with passphrases.
- Back up `storage/` with the built-in encrypted backups; it holds the database and the encryption keys.
- Review `ansible/` and `herramientas/` before running them against your fleet and coordinate with your security team (EDR tools may flag remote scripts).
