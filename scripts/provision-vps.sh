#!/usr/bin/env bash
#
# Prepare un VPS Ubuntu 24.04 neuf pour Avatawork : Nginx + PHP-FPM 8.3,
# MariaDB, Temporal (serveur unique, base SQLite), RoadRunner, cron, pare-feu
# et utilisateur de deploiement. Rejouable : chaque etape verifie ce qui existe.
#
# A lancer en root sur le VPS :
#
#   DOMAIN=recette.avatawork.com \
#   DEPLOY_PUBKEY="ssh-ed25519 AAAA... deploiement" \
#   CERTBOT_EMAIL=yves@lagencex.com \
#   bash provision-vps.sh
#
# Apres le premier deploiement (le code est alors dans $ROOT) :
#
#   bash provision-vps.sh --units
#
# installe les services des Agents depuis deploy/agent-work/.
#
#   bash provision-vps.sh --realtime
#
# installe le serveur d'evenements (Centrifugo et ses workers PHP) depuis
# deploy/realtime/ : docs/infrastructure/REALTIME.md.
# Suite : docs/MONTER-UN-SERVEUR.md, section « VPS Ubuntu ».
#
set -Eeuo pipefail
umask 022

APP_USER="${APP_USER:-avatawork}"
ROOT="${ROOT:-/var/www/avatawork}"
LIVE="$ROOT/public_html"
DB_NAME="${DB_NAME:-avatawork}"
DB_USER="${DB_USER:-avatawork}"
PHP_VERSION=8.3
RR_VERSION=2025.1.15
CENTRIFUGO_VERSION=6.10.4
# SHA-256 of centrifugo_6.10.4_linux_amd64.tar.gz, as published in the release's centrifugo_6.10.4_checksums.txt.
CENTRIFUGO_SHA256=99cbf3107d6288726802936d13c7f4aa348a70456fcd3c9223d75c5bffe39d47
TEMPORAL_NAMESPACE="${TEMPORAL_NAMESPACE:-avatawork}"

die() { printf 'ERREUR: %s\n' "$1" >&2; exit 1; }
step() { printf '\n== %s\n' "$1"; }

[[ "$(id -u)" == 0 ]] || die "Lancez ce script en root."
grep -qE 'VERSION_ID="(24|26)\.04"' /etc/os-release || die "Ubuntu 24.04 ou 26.04 attendu."

install_units() {
    [[ -d "$ROOT/deploy/agent-work" ]] || die "Code absent de $ROOT : deployez d'abord, puis relancez avec --units."
    step "Services des Agents"
    for unit in "$ROOT"/deploy/agent-work/*.service "$ROOT"/deploy/agent-work/*.timer; do
        sed -e "s#^User=www-data#User=$APP_USER#" -e "s#^Group=www-data#Group=$APP_USER#" \
            -e "s#/var/www/avatawork#$ROOT#g" "$unit" > "/etc/systemd/system/$(basename "$unit")"
    done
    systemctl daemon-reload
    systemctl enable --now avatawork-missions.service avatawork-missions-dispatch.timer
    [[ ! -f /etc/systemd/system/avatawork-missions-events.service ]] || systemctl enable --now avatawork-missions-events.service
    # Montages des Agents rendus hors des passages de 5 minutes (t15).
    [[ ! -f /etc/systemd/system/avatawork-missions-renders.service ]] || systemctl enable --now avatawork-missions-renders.service
    # This configuration opens no RPC port, so `rr reset` cannot reach it: a restart loads the new code.
    printf 'Services installes. Apres chaque deploiement : systemctl restart avatawork-missions.service avatawork-missions-events.service avatawork-missions-renders.service\n'
}

install_realtime() {
    [[ -d "$ROOT/deploy/realtime" ]] || die "Code absent de $ROOT : deployez d'abord, puis relancez avec --realtime."
    [[ "$(dpkg --print-architecture)" == amd64 ]] || die "Le binaire Centrifugo epingle ici est celui d'amd64."
    [[ -f "$ROOT/.env" ]] || die "$ROOT/.env absent : creez-le depuis .env.example, puis relancez avec --realtime."
    local key tmp installed
    # The key lives in the application's .env only; Centrifugo receives a copy.
    key="$(sed -n 's/^REALTIME_API_KEY=//p' "$ROOT/.env" | tail -n 1 | tr -d "'\"\r")"
    (( ${#key} >= 32 )) || die "REALTIME_API_KEY absent ou trop court dans $ROOT/.env (php scripts/generate-env-secrets.php en donne un)."

    step "Centrifugo $CENTRIFUGO_VERSION"
    # Read whole before it is compared: a reader that stops early would fail the pipe.
    installed="$(/usr/local/bin/centrifugo version 2>/dev/null || true)"
    if [[ "$installed" != *"v$CENTRIFUGO_VERSION "* ]]; then
        tmp="$(mktemp -d)"
        curl -fsSL "https://github.com/centrifugal/centrifugo/releases/download/v$CENTRIFUGO_VERSION/centrifugo_${CENTRIFUGO_VERSION}_linux_amd64.tar.gz" -o "$tmp/centrifugo.tar.gz"
        echo "$CENTRIFUGO_SHA256  $tmp/centrifugo.tar.gz" | sha256sum -c --quiet - \
            || { rm -rf "$tmp"; die "Empreinte de l'archive Centrifugo inattendue : rien n'est installe."; }
        tar -xzf "$tmp/centrifugo.tar.gz" -C "$tmp" centrifugo
        install -m 0755 "$tmp/centrifugo" /usr/local/bin/centrifugo
        rm -rf "$tmp"
    fi
    id centrifugo >/dev/null 2>&1 || useradd --system --no-create-home --shell /usr/sbin/nologin centrifugo
    # Un dossier deja present garde lui aussi son proprietaire, qui pourrait y remplacer les fichiers.
    install -d -m 0755 -o root -g root /etc/avatawork
    install -m 0644 "$ROOT/deploy/realtime/centrifugo.json" /etc/avatawork/centrifugo.json
    # Un fichier deja present garde ses droits et son proprietaire : il est refait, vide et a root seul,
    # avant que la cle y soit ecrite.
    install -m 0600 -o root -g root /dev/null /etc/avatawork/centrifugo.env
    [ "$(stat -c '%U:%G:%a' /etc/avatawork /etc/avatawork/centrifugo.env | tr '\n' ' ')" = 'root:root:755 root:root:600 ' ] \
        || die "/etc/avatawork ou centrifugo.env n'est pas a root seul : la cle n'est pas ecrite."
    printf 'CENTRIFUGO_HTTP_API_KEY=%s\n' "$key" > /etc/avatawork/centrifugo.env
    /usr/local/bin/centrifugo checkconfig --config /etc/avatawork/centrifugo.json \
        || die "centrifugo.json refuse par Centrifugo : rien n'est demarre."

    step "Services du serveur d'evenements"
    for unit in "$ROOT"/deploy/realtime/*.service; do
        sed -e "s#^User=www-data#User=$APP_USER#" -e "s#^Group=www-data#Group=$APP_USER#" \
            -e "s#/var/www/avatawork#$ROOT#g" "$unit" > "/etc/systemd/system/$(basename "$unit")"
    done
    systemctl daemon-reload
    # A running Centrifugo is left alone: restarting it closes every open connection.
    systemctl enable --now avatawork-centrifugo.service
    systemctl enable avatawork-realtime.service
    systemctl restart avatawork-realtime.service

    step "Nginx"
    install -d -m 0755 /etc/nginx/avatawork.d
    install -m 0644 "$ROOT/deploy/realtime/nginx-http.conf" /etc/nginx/conf.d/avatawork-realtime.conf
    install -m 0644 "$ROOT/deploy/realtime/nginx-location.conf" /etc/nginx/avatawork.d/realtime.conf
    # A subscriber holds two connections and two files for as long as it listens;
    # Ubuntu's 768 connections and 1024 files per worker stop at a few hundred.
    sed -i -E 's/^([[:space:]]*worker_connections)[[:space:]]+768;/\1 4096;/' /etc/nginx/nginx.conf
    grep -q '^worker_rlimit_nofile' /etc/nginx/nginx.conf || sed -i '1i worker_rlimit_nofile 65536;' /etc/nginx/nginx.conf
    nginx -t
    systemctl reload nginx

    # A site written before this step has no such line, and certbot has rewritten it since: it is added by hand.
    local include='Elle y est deja.'
    grep -q 'avatawork\.d' /etc/nginx/sites-available/avatawork 2>/dev/null \
        || include='ELLE MANQUE : ajoutez-la, puis nginx -t && systemctl reload nginx.'
    cat <<DONE

Serveur d'evenements installe.

1. Site Nginx : le fichier /etc/nginx/sites-available/avatawork doit contenir, dans le bloc
   « server » qui sert le site en HTTPS, la ligne
       include /etc/nginx/avatawork.d/*.conf;
   $include

2. Dans $ROOT/.env : REALTIME_API_URL=http://127.0.0.1:3701/api,
   REALTIME_STREAM_URL=https://<domaine>/connection/uni_sse, puis REALTIME_ENABLED=true
   (tant qu'il est a false, rien n'est envoye et personne ne se connecte).
   REALTIME_WORKERS et REALTIME_PROXY_ADDRESS ne sont pas lus dans ce .env : pour
   les changer, ecrivez-les dans /etc/avatawork/realtime.env puis redemarrez le service.

3. Apres chaque deploiement : systemctl restart avatawork-realtime.service
   Jamais avatawork-centrifugo.service : le redemarrer coupe tous les abonnes. Il ne
   redemarre que pour une nouvelle version, une nouvelle cle ou un nouveau centrifugo.json.
DONE
}

if [[ "${1:-}" == '--units' ]]; then
    install_units
    exit 0
fi

if [[ "${1:-}" == '--realtime' ]]; then
    install_realtime
    exit 0
fi

: "${DOMAIN:?DOMAIN manquant (ex. recette.avatawork.com)}"
: "${DEPLOY_PUBKEY:?DEPLOY_PUBKEY manquant (cle publique SSH du workflow GitHub)}"

step "Paquets"
export DEBIAN_FRONTEND=noninteractive
# Ubuntu 26.04 ships PHP 8.5 only: PHP 8.3 comes from packages.sury.org (the ondrej PPA stops at 24.04).
if grep -q 'VERSION_ID="26.04"' /etc/os-release && [[ ! -f /etc/apt/sources.list.d/sury-php.list ]]; then
    apt-get update -q && apt-get install -y -q curl ca-certificates
    curl -fsSLo /tmp/sury.deb https://packages.sury.org/debsuryorg-archive-keyring.deb && dpkg -i /tmp/sury.deb && rm -f /tmp/sury.deb
    echo "deb [signed-by=/usr/share/keyrings/debsuryorg-archive-keyring.gpg] https://packages.sury.org/php/ resolute main" > /etc/apt/sources.list.d/sury-php.list
fi
apt-get update -q
apt-get install -y -q nginx mariadb-server mariadb-client rsync git unzip curl ca-certificates ufw ffmpeg fonts-dejavu-core \
    certbot python3-certbot-nginx \
    "php$PHP_VERSION-fpm" "php$PHP_VERSION-cli" "php$PHP_VERSION-mysql" "php$PHP_VERSION-intl" \
    "php$PHP_VERSION-gd" "php$PHP_VERSION-bcmath" "php$PHP_VERSION-mbstring" "php$PHP_VERSION-curl" \
    "php$PHP_VERSION-zip" "php$PHP_VERSION-xml" "php$PHP_VERSION-opcache" "php$PHP_VERSION-grpc" "php$PHP_VERSION-protobuf"
update-alternatives --set php "/usr/bin/php$PHP_VERSION"
# Composer from its own installer: the distribution's package would pull the distribution's PHP.
if [[ ! -x /usr/local/bin/composer ]]; then
    curl -fsSL https://getcomposer.org/installer -o /tmp/composer-setup.php
    "php$PHP_VERSION" /tmp/composer-setup.php --install-dir=/usr/local/bin --filename=composer --quiet
    rm -f /tmp/composer-setup.php
fi

step "MariaDB"
cat > /etc/mysql/mariadb.conf.d/60-avatawork.cnf <<'CNF'
[mysqld]
# Un resultat de connecteur plus gros que 1 Mo figeait un travail d'Agent.
max_allowed_packet = 64M
character-set-server = utf8mb4
collation-server = utf8mb4_unicode_ci
CNF
systemctl restart mariadb
if [[ ! -f /root/avatawork-db.env ]]; then
    password="$(openssl rand -hex 24)"
    # localhost pour la socket, 127.0.0.1 pour mysqldump du deploiement.
    mariadb <<SQL
CREATE DATABASE IF NOT EXISTS \`$DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '$DB_USER'@'localhost' IDENTIFIED BY '$password';
CREATE USER IF NOT EXISTS '$DB_USER'@'127.0.0.1' IDENTIFIED BY '$password';
GRANT ALL PRIVILEGES ON \`$DB_NAME\`.* TO '$DB_USER'@'localhost';
GRANT ALL PRIVILEGES ON \`$DB_NAME\`.* TO '$DB_USER'@'127.0.0.1';
FLUSH PRIVILEGES;
SQL
    printf "DB_HOST='127.0.0.1'\nDB_PORT='3306'\nDB_NAME='%s'\nDB_USER='%s'\nDB_PASSWORD='%s'\n" "$DB_NAME" "$DB_USER" "$password" > /root/avatawork-db.env
    chmod 600 /root/avatawork-db.env
fi

step "Utilisateur de deploiement et dossiers"
id "$APP_USER" >/dev/null 2>&1 || useradd --create-home --shell /bin/bash "$APP_USER"
home="$(getent passwd "$APP_USER" | cut -d: -f6)"
install -d -m 0700 -o "$APP_USER" -g "$APP_USER" "$home/.ssh"
grep -qxF "$DEPLOY_PUBKEY" "$home/.ssh/authorized_keys" 2>/dev/null \
    || printf '%s\n' "$DEPLOY_PUBKEY" >> "$home/.ssh/authorized_keys"
chown "$APP_USER:$APP_USER" "$home/.ssh/authorized_keys"
chmod 600 "$home/.ssh/authorized_keys"
install -d -m 0755 -o "$APP_USER" -g "$APP_USER" "$ROOT" "$LIVE" "$LIVE/uploads" "$ROOT/public" "$ROOT/public/uploads" \
    "$home/avatawork-releases" "$home/avatawork-release-backups"
install -d -m 0775 -o "$APP_USER" -g "$APP_USER" "$ROOT/var" "$ROOT/var/cache" "$ROOT/var/log" "$ROOT/var/lock"
install -d -m 0700 -o "$APP_USER" -g "$APP_USER" "$ROOT/var/private" "$ROOT/var/registry" "$ROOT/var/security"

step "PHP-FPM"
cat > "/etc/php/$PHP_VERSION/fpm/pool.d/avatawork.conf" <<POOL
[avatawork]
user = $APP_USER
group = $APP_USER
listen = /run/php/php$PHP_VERSION-fpm-avatawork.sock
listen.owner = www-data
listen.group = www-data
pm = dynamic
pm.max_children = 10
pm.start_servers = 2
pm.min_spare_servers = 1
pm.max_spare_servers = 4
php_admin_value[upload_max_filesize] = 200M
php_admin_value[post_max_size] = 200M
php_admin_value[memory_limit] = 512M
; A long meeting is prepared (ffmpeg) then transcribed within its request (Réunions, t05).
php_admin_value[max_execution_time] = 900
POOL
systemctl restart "php$PHP_VERSION-fpm"

step "Nginx"
cat > /etc/nginx/sites-available/avatawork <<NGINX
server {
    listen 80;
    server_name $DOMAIN;
    root $LIVE;
    index index.php;
    client_max_body_size 200M;
    # Sans HTTP/2 le navigateur n'ouvre que six connexions : les vignettes du montage bloquaient le film (30/09).
    http2 on;
    gzip_types text/css application/javascript application/json image/svg+xml;

    # HTTPS impose au navigateur pour un an (audit US-031, C2-17). Ignore sur
    # HTTP, il ne vaut qu'une fois certbot passe. Un add_header dans un bloc
    # location remplace ceux du serveur : chaque bloc qui en pose les repete.
    add_header Strict-Transport-Security "max-age=31536000" always;
    add_header X-Content-Type-Options "nosniff" always;

    # Ce que d'autres etapes ajoutent au site (--realtime : le serveur d'evenements).
    include /etc/nginx/avatawork.d/*.conf;

    location ~ /\.(?!well-known) { deny all; }

    # Fichiers de Vite, nommes par leur empreinte : le navigateur les garde.
    location /assets/ {
        expires 1y;
        add_header Cache-Control "public, immutable";
        add_header Strict-Transport-Security "max-age=31536000" always;
        add_header X-Content-Type-Options "nosniff" always;
        try_files \$uri =404;
    }

    # Les fichiers deposes sont des donnees, jamais du code ni une page : ni PHP,
    # ni HTML, SVG ou JS servis tels quels (audit US-072). Memes regles que
    # public/uploads/.htaccess, que nginx ignore. « ^~ » arrete la recherche :
    # le bloc PHP ci-dessous ne s'applique jamais sous /uploads/.
    location ^~ /uploads/ {
        location ~* \.(php[0-9]*|phps|phtml|phar|cgi|pl|py|sh|shtml|html?|xhtml|xml|js|mjs|cjs)\$ {
            return 403;
        }
        # Le favicon et les logos de la marque sont des SVG deposes par l'admin :
        # servis, mais aucun script n'y tourne s'ils sont ouverts directement.
        location ~* \.svgz?\$ {
            add_header Strict-Transport-Security "max-age=31536000" always;
            add_header X-Content-Type-Options "nosniff" always;
            add_header Content-Security-Policy "default-src 'none'; img-src data:; style-src 'unsafe-inline'; sandbox" always;
            try_files \$uri =404;
        }
        add_header Strict-Transport-Security "max-age=31536000" always;
        add_header X-Content-Type-Options "nosniff" always;
        add_header Cross-Origin-Resource-Policy "same-site" always;
        try_files \$uri /index.php\$is_args\$args;
    }

    location / {
        try_files \$uri /index.php\$is_args\$args;
    }

    # Le controleur frontal est le seul script PHP execute (audit US-072).
    location = /index.php {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/php$PHP_VERSION-fpm-avatawork.sock;
        fastcgi_read_timeout 900;
    }

    location ~ \.php\$ { return 404; }
}
NGINX
install -d -m 0755 /etc/nginx/avatawork.d
ln -sf /etc/nginx/sites-available/avatawork /etc/nginx/sites-enabled/avatawork
rm -f /etc/nginx/sites-enabled/default
nginx -t
systemctl reload nginx

step "Pare-feu"
ufw allow OpenSSH >/dev/null
ufw allow 'Nginx Full' >/dev/null
ufw --force enable >/dev/null

if [[ -n "${CERTBOT_EMAIL:-}" ]]; then
    step "Certificat HTTPS"
    certbot --nginx -d "$DOMAIN" --non-interactive --agree-tos -m "$CERTBOT_EMAIL" --redirect \
        || printf 'Certificat non obtenu : verifiez que %s pointe vers ce serveur, puis relancez.\n' "$DOMAIN"
fi

step "Temporal (serveur unique, base SQLite)"
if [[ ! -x /usr/local/bin/temporal ]]; then
    curl -fsSL "https://temporal.download/cli/archive/latest?platform=linux&arch=amd64" -o /tmp/temporal.tar.gz
    tar -xzf /tmp/temporal.tar.gz -C /usr/local/bin temporal
    rm -f /tmp/temporal.tar.gz
fi
id temporal >/dev/null 2>&1 || useradd --system --home /var/lib/temporal --create-home --shell /usr/sbin/nologin temporal
cat > /etc/systemd/system/temporal.service <<UNIT
[Unit]
Description=Temporal (Avatawork, serveur unique)
After=network-online.target
Wants=network-online.target

[Service]
User=temporal
Group=temporal
ExecStart=/usr/local/bin/temporal server start-dev --ip 127.0.0.1 --port 7233 --ui-port 8233 --db-filename /var/lib/temporal/avatawork.db --namespace $TEMPORAL_NAMESPACE
Restart=on-failure
RestartSec=5

[Install]
WantedBy=multi-user.target
UNIT
systemctl daemon-reload
systemctl enable --now temporal.service

step "RoadRunner"
if ! /usr/local/bin/rr --version 2>/dev/null | grep -q "$RR_VERSION"; then
    curl -fsSL "https://github.com/roadrunner-server/roadrunner/releases/download/v$RR_VERSION/roadrunner-$RR_VERSION-linux-amd64.tar.gz" -o /tmp/rr.tar.gz
    tar -xzf /tmp/rr.tar.gz -C /tmp
    install -m 0755 "/tmp/roadrunner-$RR_VERSION-linux-amd64/rr" /usr/local/bin/rr
    rm -rf /tmp/rr.tar.gz "/tmp/roadrunner-$RR_VERSION-linux-amd64"
fi

step "Cron"
cat > /etc/cron.d/avatawork <<CRON
* * * * * $APP_USER cd $ROOT && [ -f cron.php ] && /usr/bin/php cron.php >> $ROOT/var/log/cron.log 2>&1
CRON
chmod 644 /etc/cron.d/avatawork

step "Antivirus des imports SharePoint (ClamAV)"
# Every SharePoint file is scanned before AX BRAIN indexes it; without a
# scanner no import ever succeeds. clamd keeps the signatures in memory:
# clamscan reloaded ~110 MB per file and stretched cron passes past 3 min.
apt-get install -y -q clamav clamav-daemon
systemctl enable --now clamav-freshclam
# The daemon refuses to start before the first signature download.
for _ in $(seq 1 60); do [[ -f /var/lib/clamav/main.cvd || -f /var/lib/clamav/main.cld ]] && break; sleep 5; done
systemctl enable --now clamav-daemon
# --fdpass hands the open file to clamd, which cannot read PHP-FPM's private /tmp.
cat > /usr/local/bin/avatawork-scan <<'SCAN'
#!/bin/sh
exec /usr/bin/clamdscan --fdpass "$@"
SCAN
chmod 755 /usr/local/bin/avatawork-scan

ip="$(curl -fsS https://api.ipify.org 2>/dev/null || hostname -I | awk '{print $1}')"
known="$(ssh-keyscan -t ed25519 -p 22 127.0.0.1 2>/dev/null | sed "s#^127.0.0.1#$ip#")"
cat <<DONE

Le VPS est pret.

1. Variables du depot GitHub (Settings > Secrets and variables > Actions > Variables) :
   DEPLOY_HOST=$ip
   DEPLOY_PORT=22
   DEPLOY_USER=$APP_USER
   DEPLOY_KNOWN_HOSTS=$known
   DEPLOY_ROOT=$ROOT
   DEPLOY_RELEASES=$home/avatawork-releases
   DEPLOY_BACKUPS=$home/avatawork-release-backups
   DEPLOY_SITE=https://$DOMAIN

2. Base : les acces sont dans /root/avatawork-db.env. Reprenez les donnees du
   serveur actuel et ecrivez $ROOT/.env (docs/MONTER-UN-SERVEUR.md, « VPS Ubuntu »).
   Dans ce .env : PUBLIC_DIR=public_html, TEMPORAL_ADDRESS=127.0.0.1:7233 et TEMPORAL_NAMESPACE=$TEMPORAL_NAMESPACE.
   Pour AX BRAIN : MICROSOFT_IMPORT_SCANNER_COMMAND=/usr/local/bin/avatawork-scan
   et INTERNAL_KNOWLEDGE_MODELS (modeles autorises a lire les documents, separes par des virgules).

3. Lancez le workflow « Mettre le site a jour », puis :
   sudo -u $APP_USER php $ROOT/bin/check-server.php
   bash provision-vps.sh --units

4. Serveur d'evenements (facultatif, docs/infrastructure/REALTIME.md) : ajoutez
   REALTIME_API_KEY au .env, puis bash provision-vps.sh --realtime
DONE
