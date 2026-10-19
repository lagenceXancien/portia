#!/usr/bin/env bash
# Sauvegarde quotidienne de la recette vers Scaleway Object Storage (audit
# Infosoluces US-080 à 085, C2-07, C2-08 ; todo t16).
#
# Tout est chiffré sur le serveur avant de partir (rclone crypt) : la base,
# les fichiers déposés, les clés et le .env. Les fichiers sont synchronisés
# (seuls les changements partent) ; un fichier modifié ou supprimé est gardé
# dans « remplaces/<date> » pendant BACKUP_RETENTION_DAYS jours, comme les dumps.
#
#   bash scripts/backup-vps.sh            sauvegarde
#   bash scripts/backup-vps.sh --check    restaure le dernier dump dans une base
#                                          jetable et compare les fichiers
#
# Installé sur la recette le 15/10 : /usr/local/sbin/avatawork-backup (root, 0700,
# hors du code que l'application peut modifier), lancé par avatawork-backup.timer
# chaque nuit à 03:30 UTC.
#
# Réglages dans /root/avatawork-backup.env (voir --help). Sans BACKUP_CRYPT_*,
# les sauvegardes sont illisibles : garder une copie de ce fichier hors du serveur.
set -Eeuo pipefail

ROOT="${ROOT:-/var/www/avatawork}"
CONF="${BACKUP_CONF:-/root/avatawork-backup.env}"
DB_CONF="${DB_CONF:-/root/avatawork-db.env}"

if [[ "${1:-}" == "--help" ]]; then
    cat <<HELP
$CONF :
  SCW_ACCESS_KEY=...          clé d'API Scaleway (droits Object Storage)
  SCW_SECRET_KEY=...
  SCW_BUCKET=...              bucket créé dans la console Scaleway
  SCW_REGION=fr-par
  BACKUP_CRYPT_PASSWORD=...   deux secrets longs, à garder aussi hors du serveur
  BACKUP_CRYPT_SALT=...
  BACKUP_RETENTION_DAYS=30
HELP
    exit 0
fi

[[ -r "$CONF" ]] || { echo "Réglages absents : $CONF (voir --help)" >&2; exit 1; }
set -a; . "$CONF"; . "$DB_CONF"; set +a
: "${SCW_ACCESS_KEY:?}" "${SCW_SECRET_KEY:?}" "${SCW_BUCKET:?}" "${BACKUP_CRYPT_PASSWORD:?}" "${BACKUP_CRYPT_SALT:?}"
SCW_REGION="${SCW_REGION:-fr-par}"
RETENTION="${BACKUP_RETENTION_DAYS:-30}"

# Deux remotes rclone définis par l'environnement, rien sur disque :
# « scw » parle à Scaleway, « safe » chiffre par-dessus.
export RCLONE_CONFIG=/dev/null
export RCLONE_CONFIG_SCW_TYPE=s3 RCLONE_CONFIG_SCW_PROVIDER=Scaleway RCLONE_CONFIG_SCW_ENV_AUTH=false
export RCLONE_CONFIG_SCW_ACCESS_KEY_ID="$SCW_ACCESS_KEY" RCLONE_CONFIG_SCW_SECRET_ACCESS_KEY="$SCW_SECRET_KEY"
export RCLONE_CONFIG_SCW_REGION="$SCW_REGION" RCLONE_CONFIG_SCW_ENDPOINT="s3.$SCW_REGION.scw.cloud"
# BACKUP_REMOTE remplace Scaleway pour un essai (un dossier local, par exemple).
export RCLONE_CONFIG_SAFE_TYPE=crypt RCLONE_CONFIG_SAFE_REMOTE="${BACKUP_REMOTE:-scw:$SCW_BUCKET/avatawork}"
RCLONE_CONFIG_SAFE_PASSWORD="$(rclone obscure "$BACKUP_CRYPT_PASSWORD")"
RCLONE_CONFIG_SAFE_PASSWORD2="$(rclone obscure "$BACKUP_CRYPT_SALT")"
export RCLONE_CONFIG_SAFE_PASSWORD RCLONE_CONFIG_SAFE_PASSWORD2

DAY="$(date -u +%Y-%m-%d)"
dump() { mysqldump --single-transaction --quick --routines --triggers --no-tablespaces \
    -h "${DB_HOST:-127.0.0.1}" -P "${DB_PORT:-3306}" -u "$DB_USER" -p"$DB_PASSWORD" "$DB_NAME"; }

# Ce qui fait l'état de l'application, en dehors du code.
STATE=(public_html/uploads var/private var/security var/registry var/microsoft-local var/watch-workflows)
STATE_FILES=(.env var/agent-work-local.json)

if [[ "${1:-}" == "--check" ]]; then
    last="$(rclone lsf safe:db | sort | tail -1)"
    [[ -n "$last" ]] || { echo "Aucun dump sur Scaleway." >&2; exit 1; }
    scratch="avatawork_restore_check"
    # root passe par le socket local (authentification unix_socket de MariaDB).
    mysql -u root -e "DROP DATABASE IF EXISTS $scratch; CREATE DATABASE $scratch"
    rclone cat "safe:db/$last" | gunzip | mysql -u root "$scratch"
    tables() { mysql -N -u root -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$1'"; }
    echo "Dump $last restauré : $(tables "$scratch") tables (base en service : $(tables "$DB_NAME"))."
    mysql -u root -e "DROP DATABASE $scratch"
    for dir in "${STATE[@]}"; do
        [[ -d "$ROOT/$dir" ]] && rclone cryptcheck "$ROOT/$dir" "safe:files/$dir" --one-way 2>&1 | tail -1
    done
    exit 0
fi

# 1. La base, compressée puis chiffrée au fil de l'eau : jamais de dump en clair sur disque.
dump | gzip -6 | rclone rcat "safe:db/avatawork-$DAY.sql.gz"

# 2. Les fichiers : seuls les changements partent ; l'ancienne version reste 30 jours.
for dir in "${STATE[@]}"; do
    [[ -d "$ROOT/$dir" ]] || continue
    rclone sync "$ROOT/$dir" "safe:files/$dir" --backup-dir "safe:remplaces/$DAY/$dir" --fast-list --transfers 8
done
for file in "${STATE_FILES[@]}"; do
    [[ -f "$ROOT/$file" ]] && rclone copyto "$ROOT/$file" "safe:files/$file" --backup-dir "safe:remplaces/$DAY"
done

# 3. Rétention. Les anciennes versions gardent la date de leur fichier : on
# purge donc par dossier daté, pas par âge des fichiers.
rclone delete safe:db --min-age "${RETENTION}d"
cutoff="$(date -u -d "-$RETENTION days" +%Y-%m-%d)"
for old in $(rclone lsf --dirs-only safe:remplaces 2>/dev/null); do
    [[ "${old%/}" < "$cutoff" ]] && rclone purge "safe:remplaces/${old%/}"
done

date -u +%FT%TZ > "$ROOT/var/log/backup-last-ok"
echo "Sauvegarde du $DAY terminée."
