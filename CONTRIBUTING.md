# Contributing

Thanks for wanting to help! Shikata is a small beta project, so every issue, idea and pull request counts.

## Ground rules

- **No real data.** Never include customer names, hostnames, internal IPs, credentials or proprietary material in code, examples, screenshots or issues. Use `web01`/`db01` and documentation IPs (`192.0.2.x`, `198.51.100.x`, `203.0.113.x`).
- **Read-only first.** New checks must not change the target server and must not leave files behind (`/dev/shm` + cleanup). Anything that changes a server needs a simulate → canary → apply flow.
- **Offline.** Do not load anything from a CDN at runtime; bundle libraries in `public/vendor/` via `bin/librerias.sh`.
- Licensing: contributions are accepted under GPL-3.0-or-later.

## Translations

The views are written in Spanish. English is applied at render time from [`lang/en.php`](lang/en.php): the key is the Spanish text exactly as it renders (whitespace collapsed), the value is the English text. To translate something that still shows in Spanish, add a pair there. Help with the user manual (`app/Views/ayuda.php`) is especially welcome.

## Development

```bash
./iniciar.sh 8090                         # local server
php -l path/to/file.php                   # syntax check
python3 herramientas/sudo-auditor/pruebas/correr.py   # sudo-auditor tests
```

Open an issue before large changes so we can agree on the approach.
