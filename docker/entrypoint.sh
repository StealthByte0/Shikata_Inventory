#!/usr/bin/env bash
# Starts the scheduler loop (instead of cron) and the web server.
set -euo pipefail
cd /opt/shikata
mkdir -p storage

# Scheduler: same as the crontab line «* * * * * php bin/programador.php»
( while true; do php bin/programador.php >> storage/programador.log 2>&1 || true; sleep 60; done ) &

echo "Shikata on http://0.0.0.0:${SHIKATA_PORT} (published by docker compose on 127.0.0.1)"
exec php -d upload_max_filesize=2M -d post_max_size=8M -d memory_limit=512M \
     -S 0.0.0.0:"${SHIKATA_PORT}" -t public public/index.php
