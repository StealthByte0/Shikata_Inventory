#!/usr/bin/env bash
# Levanta Shikata en http://localhost:8090 (solo accesible desde esta máquina).
cd "$(dirname "$0")"
PUERTO="${1:-8090}"
echo "Shikata en http://localhost:$PUERTO  (Ctrl+C para detener)"
# 4 workers: un reporte PDF (~30 s) no bloquea el resto de la app
export PHP_CLI_SERVER_WORKERS="${PHP_CLI_SERVER_WORKERS:-4}"
exec php -d upload_max_filesize=2M -d post_max_size=8M -d memory_limit=512M \
     -S 127.0.0.1:"$PUERTO" -t public public/index.php
