# Shikata Inventory — example image (beta).
# Debian 13 ships PHP 8.4 and OpenSSL 3.5 (needed for the post-quantum features).
FROM debian:trixie-slim

ENV DEBIAN_FRONTEND=noninteractive \
    PHP_CLI_SERVER_WORKERS=4 \
    SHIKATA_PORT=8090

RUN apt-get update && apt-get install -y --no-install-recommends \
        php8.4-cli php8.4-sqlite3 php8.4-mbstring php8.4-curl php8.4-xml php8.4-zip \
        python3 python3-venv openssh-client sshpass openssl ca-certificates tini \
    && rm -rf /var/lib/apt/lists/*

RUN useradd --create-home --uid 1000 --shell /bin/bash shikata
WORKDIR /opt/shikata
COPY --chown=shikata:shikata . .

USER shikata
# Python side (ansible-core, fpdf2) inside the project, as on a native install
RUN bin/instalar_ansible.sh && mkdir -p storage

VOLUME ["/opt/shikata/storage"]
EXPOSE 8090
ENTRYPOINT ["/usr/bin/tini", "--", "docker/entrypoint.sh"]
