#!/usr/bin/env bash
#
# Déploiement Avatawork sur l'hébergement Hostinger.
#
# Ce script tourne SUR LE SERVEUR. Il est lancé par
# .github/workflows/deploy.yml une fois la release rsyncée, jamais à la main.
#
# Il attend dans l'environnement :
#   DEPLOY_SHA  commit déployé
#   DEPLOY_REF  nom de la branche, pour la trace
#
# Et, pour viser un autre serveur (variables GitHub DEPLOY_*, 27/09) :
#   AVATAWORK_ROOT, AVATAWORK_RELEASES, AVATAWORK_BACKUPS, AVATAWORK_SITE
# Vides, elles gardent l'hébergement Hostinger actuel.
#
set -Eeuo pipefail
umask 077

ROOT="${AVATAWORK_ROOT:-/home/u667597667/domains/avatawork.com}"
LIVE="$ROOT/public_html"
RELEASES="${AVATAWORK_RELEASES:-/home/u667597667/avatawork-releases}"
BACKUPS="${AVATAWORK_BACKUPS:-/home/u667597667/avatawork-release-backups}"
SITE="${AVATAWORK_SITE:-https://avatawork.com}"

: "${DEPLOY_SHA:?DEPLOY_SHA manquant}"
: "${DEPLOY_REF:?DEPLOY_REF manquant}"

RELEASE="$RELEASES/$DEPLOY_SHA"
PACKAGE="$RELEASE/package"
OPCACHE_HELPER="opcache-refresh-$DEPLOY_SHA-$$.php"
CRITICAL_STARTED=0
BACKUP=''

die() {
    printf 'ERREUR: %s\n' "$1" >&2
    fail_into_maintenance
    exit 1
}

# Registre des modeles : var/registry/ depuis le 27/09 ; config/registry/ reste
# lu tant que l'application ne l'a pas deplace a sa premiere sauvegarde.
registry_file() {
    if [[ -f "$1/var/registry/registry.json" || ! -f "$1/config/registry/registry.json" ]]; then
        printf '%s' "$1/var/registry/registry.json"
    else
        printf '%s' "$1/config/registry/registry.json"
    fi
}

on_error() {
    local code=$?
    fail_into_maintenance
    exit "$code"
}

# En cas de pépin on laisse volontairement le site sur la page de maintenance
# plutôt qu'à moitié déployé : c'est réparable, un site à moitié déployé non.
fail_into_maintenance() {
    rm -f "$LIVE/$OPCACHE_HELPER" 2>/dev/null || true
    if [[ "$CRITICAL_STARTED" == '1' && -f "$PACKAGE/scripts/maintenance.php" ]]; then
        install -m 0644 "$PACKAGE/scripts/maintenance.php" "$LIVE/.index.php.failed.$$" || true
        mv -f "$LIVE/.index.php.failed.$$" "$LIVE/index.php" || true
        printf 'SITE_LAISSE_EN_MAINTENANCE\n' >&2
        [[ -z "$BACKUP" ]] || printf 'BACKUP=%s\n' "$BACKUP" >&2
    fi
}

load_environment() {
    [[ -f "$ROOT/.env" ]] || die "Le fichier .env de production est absent."
    DOCUMENT_ROOT="$LIVE"
    set +u
    set -a
    # shellcheck disable=SC1091
    . "$ROOT/.env"
    set +a
    set -u
    # Le site est servi depuis public_html : sans PUBLIC_DIR, PHP lit et écrit les fichiers dans
    # public/uploads, que personne ne sert (recette du 30/09 : aucune prise lisible par les Agents).
    [[ "${PUBLIC_DIR:-public}" == "public_html" ]] || die "Ajoutez PUBLIC_DIR=public_html au .env : le site est servi depuis $LIVE."
}

run_console() {
    (
        cd "$ROOT"
        env -i PATH="$PATH" HOME="$HOME" php bin/console "$@"
    )
}

health() {
    local endpoint="$1" attempt response
    for ((attempt = 1; attempt <= 24; attempt++)); do
        if response="$(curl -fsS --max-time 20 "$SITE/health/$endpoint?deploy=$DEPLOY_SHA&essai=$attempt")"; then
            printf '%s' "$response"
            return 0
        fi
        printf '[ATTENTE] /health/%s essai %s\n' "$endpoint" "$attempt" >&2
        sleep 5
    done
    return 1
}

preflight() {
    [[ -d "$PACKAGE" ]] || die "La release $DEPLOY_SHA n'a pas été transférée."
    [[ -f "$PACKAGE/public/index.php" ]] || die "Point d'entrée public absent de la release."
    [[ -f "$PACKAGE/vendor/autoload.php" ]] || die "Dépendances PHP absentes de la release."
    [[ -f "$PACKAGE/public/.vite/manifest.json" ]] || die "Assets front absents de la release."
    [[ ! -e "$PACKAGE/.env" ]] || die "La release contient un .env, elle écraserait la config de prod."

    # L'extraction rsync hérite du umask : on remet des droits lisibles par Apache.
    find "$PACKAGE" -type d -exec chmod 0755 {} +
    find "$PACKAGE" -type f -exec chmod 0644 {} +
    [[ ! -f "$PACKAGE/bin/console" ]] || chmod 0755 "$PACKAGE/bin/console"

    load_environment
    [[ "${ENVIRONMENT:-}" == 'prod' ]] || die "ENVIRONMENT n'est pas 'prod'."
    [[ -n "${DB_USER:-}" && -n "${DB_PASSWORD:-}" && -n "${DB_NAME:-}" ]] \
        || die "Configuration base de données incomplète."
    [[ -d "$LIVE/uploads" ]] || die "Le dossier uploads (fichiers clients) est introuvable."

    command -v rsync >/dev/null || die "rsync indisponible."
    command -v mysqldump >/dev/null || die "mysqldump indisponible."
    (cd "$PACKAGE" && composer check-platform-reqs --no-dev >/dev/null) \
        || die "La release ne tourne pas sur le PHP du serveur."

    local libre
    libre="$(df -Pk "$ROOT" | awk 'NR == 2 {print $4}')"
    [[ "$libre" =~ ^[0-9]+$ && "$libre" -ge 2097152 ]] || die "Moins de 2 Gio libres sur le disque."

    printf '[PREFLIGHT_OK] branche=%s commit=%s\n' "$DEPLOY_REF" "$DEPLOY_SHA"
}

backup() {
    BACKUP="$BACKUPS/$(date -u +%Y%m%dT%H%M%SZ)-$DEPLOY_SHA"
    install -d -m 0700 "$BACKUP"

    cp -p "$ROOT/.env" "$BACKUP/env.before"
    # Absents au premier deploiement sur un serveur neuf (docs/MONTER-UN-SERVEUR.md).
    [[ ! -f "$LIVE/index.php" ]] || cp -p "$LIVE/index.php" "$BACKUP/live-index.php.before"
    [[ ! -f "$ROOT/composer.lock" ]] || cp -p "$ROOT/composer.lock" "$BACKUP/composer.lock.before"
    [[ ! -f "$(registry_file "$ROOT")" ]] \
        || cp -p "$(registry_file "$ROOT")" "$BACKUP/model-registry.before"

    MYSQL_PWD="$DB_PASSWORD" mysqldump \
        -h 127.0.0.1 -P "${DB_PORT:-3306}" -u "$DB_USER" \
        --single-transaction --quick --skip-lock-tables \
        "$DB_NAME" | gzip -9 > "$BACKUP/database.sql.gz"
    gzip -t "$BACKUP/database.sql.gz"

    # Au premier deploiement sur un serveur neuf, le code n'est pas encore en place.
    [[ ! -f "$ROOT/bin/console" ]] || run_console migrations:status --no-interaction > "$BACKUP/migrations-before.txt"
    printf 'branche=%s\ncommit=%s\n' "$DEPLOY_REF" "$DEPLOY_SHA" > "$BACKUP/deploiement.txt"
    chmod 600 "$BACKUP"/*

    printf '[BACKUP_OK] %s\n' "$BACKUP"
    prune_backups
}

# Each deployment's backup holds the whole database: only the most recent are kept (18/11, 66 Gio after 404
# deployments filled the disk). Only the dated folders this script makes go; « manual » and anything else stay.
prune_backups() {
    local keep="${AVATAWORK_BACKUPS_KEPT:-20}" old
    [[ "$keep" =~ ^[0-9]+$ && "$keep" -ge 1 ]] || keep=20
    while IFS= read -r old; do
        [[ -n "$old" ]] && rm -rf -- "${BACKUPS:?}/$old"
    done < <(find "$BACKUPS" -mindepth 1 -maxdepth 1 -type d -regextype posix-extended \
        -regex '.*/[0-9]{8}T[0-9]{6}Z-[0-9a-f]+' -printf '%f\n' | sort | head -n "-$keep")
}

record_build_sha() {
    local tmp="$ROOT/.env.deploy.$$"
    awk -F= '$1 != "BUILD_SHA" { print }' "$ROOT/.env" > "$tmp"
    printf '\nBUILD_SHA=%s\n' "$DEPLOY_SHA" >> "$tmp"
    chmod 600 "$tmp"
    mv -f "$tmp" "$ROOT/.env"
}

refresh_opcache() {
    # Le VPS ne sert plus d'autre PHP qu'index.php (nginx, 15/10) : le lanceur,
    # qui a les droits, recharge PHP-FPM à la fin, ce qui vide l'OPcache.
    if [[ "${AVATAWORK_OPCACHE_BY_CALLER:-}" == '1' ]]; then
        printf '[OPCACHE_PAR_LE_LANCEUR]\n'
        return 0
    fi
    # Hostinger mutualise l'OPcache : sans reset explicite le serveur continue
    # de servir l'ancien code plusieurs minutes.
    cat > "$LIVE/.$OPCACHE_HELPER.tmp.$$" <<'PHP'
<?php

declare(strict_types=1);

header('Content-Type: application/json');
header('Cache-Control: no-store');

$index = __DIR__ . '/index.php';
$invalidated = function_exists('opcache_invalidate') ? opcache_invalidate($index, true) : null;
$reset = function_exists('opcache_reset') ? opcache_reset() : null;

@unlink(__FILE__);

echo json_encode(['invalidated' => $invalidated, 'reset' => $reset], JSON_THROW_ON_ERROR);
PHP
    chmod 0644 "$LIVE/.$OPCACHE_HELPER.tmp.$$"
    mv -f "$LIVE/.$OPCACHE_HELPER.tmp.$$" "$LIVE/$OPCACHE_HELPER"

    local response
    response="$(curl -fsS --max-time 20 "$SITE/$OPCACHE_HELPER")" \
        || die "Impossible de vider le cache de code du serveur."
    rm -f "$LIVE/$OPCACHE_HELPER"
    [[ "$response" == *'"reset":true'* ]] || die "Le cache de code n'a pas confirmé son vidage."
    printf '[OPCACHE_VIDE]\n'
}

# app:cache:warm --clear demonte le cache dossier par dossier pendant que
# l'application continue d'y ecrire (son propre demarrage, le cron du site que
# la page de maintenance n'arrete pas). rmdir tombe alors sur un dossier
# repeuple entre-temps et le deploiement s'arrete apres les migrations, site en
# maintenance. Un renommage est atomique : les ecrivains concurrents repartent
# sur un dossier neuf pendant qu'on supprime l'ancien tranquillement.
reset_cache() {
    local remplace="$ROOT/var/cache.remplace.$$"
    [[ ! -d "$ROOT/var/cache" ]] || mv "$ROOT/var/cache" "$remplace"
    install -d -m 0775 "$ROOT/var/cache"
    [[ ! -d "$remplace" ]] || rm -rf "$remplace"
}

prune_old_releases() {
    # On garde les 5 dernières releases : de quoi diagnostiquer, sans laisser
    # le disque grossir indéfiniment.
    local old
    old="$(find "$RELEASES" -mindepth 1 -maxdepth 1 -type d -printf '%T@ %p\n' \
        | sort -rn | tail -n +6 | cut -d' ' -f2-)"
    # Une vieille release qu'on ne peut pas supprimer (fichiers d'un autre compte) ne doit pas faire echouer
    # un deploiement reussi : sans [DEPLOIEMENT_OK], les services n'etaient pas relances (30/09).
    [[ -z "$old" ]] || printf '%s\n' "$old" | xargs -r rm -rf || printf '[ANCIENNES_RELEASES_NON_SUPPRIMEES]\n'
}

main() {
    preflight
    backup

    install -m 0644 "$PACKAGE/scripts/maintenance.php" "$LIVE/.index.php.maintenance.$$"
    mv -f "$LIVE/.index.php.maintenance.$$" "$LIVE/index.php"
    CRITICAL_STARTED=1
    trap on_error ERR
    printf '[MAINTENANCE_ACTIVE]\n'

    # The site's cron (cron.php) takes this same lock and gives up while it is
    # held: it no longer runs on half-replaced code, nor writes into the cache
    # reset below (04/10: a cache with « id_id » columns took every page down).
    install -d -m 0700 "$ROOT/var/lock"
    exec 9>"$ROOT/var/lock/central-cron.lock"
    flock -w 120 9 || die "Le cron du site garde son verrou depuis plus de 2 minutes."

    record_build_sha

    rsync -a \
        --exclude='.env' \
        --exclude='public/' \
        --exclude='var/' \
        --exclude='config/registry/registry.json' \
        "$PACKAGE/" "$ROOT/"

    # Ce que le depot a retire, le serveur ne doit plus le servir : Doctrine
    # scanne tout src/ pour ses entites et le routeur pour ses routes, donc un
    # fichier oublie reste charge. Releve du 8 septembre 2026 : 52 fichiers en
    # trop sur la preversion, 97 en production, herites de branches jamais
    # fusionnees dans main.
    #
    # Le nettoyage ne vaut que pour les dossiers que le depot possede en
    # entier. La racine porte des fichiers qui ne viennent pas de lui —
    # journaux, quarantaines d'incident, sauvegardes de deploiement,
    # public_html — et n'est jamais touchee. Sont aussi laisses de cote :
    # public/ pour les televersements, var/ pour l'etat du serveur, extra/
    # pour les extensions installees que le depot ignore volontairement
    # (.gitignore : /extra/extensions/*/*, soit le theme et Paystack en
    # production), et le registre chiffre de l'installation.
    for chemin in "$PACKAGE"/*/; do
        dossier="$(basename "$chemin")"

        case "$dossier" in
            public|var|extra) continue ;;
            config)
                rsync -a --delete --exclude='registry/registry.json' \
                    "$chemin" "$ROOT/config/"
                ;;
            *) rsync -a --delete "$chemin" "$ROOT/$dossier/" ;;
        esac
    done
    rsync -a --delete "$PACKAGE/vendor/" "$ROOT/vendor/"
    rsync -a --delete --exclude='uploads/' "$PACKAGE/public/" "$ROOT/public/"
    rsync -a --delete --exclude='uploads/' --exclude='index.php' "$PACKAGE/public/" "$LIVE/"

    chmod 0755 "$ROOT" "$ROOT/public" "$LIVE"
    chmod 0600 "$ROOT/.env"
    [[ ! -f "$(registry_file "$ROOT")" ]] || chmod 0600 "$(registry_file "$ROOT")"
    [[ ! -d "$ROOT/var/private" ]] || chmod 0700 "$ROOT/var/private"
    [[ ! -d "$ROOT/var/cache" ]] || chmod 0775 "$ROOT/var/cache"
    [[ ! -d "$ROOT/var/log" ]] || chmod 0775 "$ROOT/var/log"
    printf '[FICHIERS_SYNCHRONISES]\n'

    run_console migrations:migrate --no-interaction 2>&1 | tee "$BACKUP/migrations.log"
    # La 5.1 chiffre les identifiants des connecteurs avec APP_ENCRYPTION_KEY.
    # Creee une seule fois, jamais remplacee : la perdre oblige a reconnecter chaque connecteur.
    if ! grep -q '^APP_ENCRYPTION_KEY=..' "$ROOT/.env"; then
        run_console app:generate-key 2>&1 | tee "$BACKUP/generate-key.log"
        chmod 0600 "$ROOT/.env"
        printf '[CLE_DE_CHIFFREMENT_CREEE] sauvegardez-la avec la base\n'
    fi
    cp -p "$ROOT/.env" "$BACKUP/env.after"
    # Les styles fournis par Avatawork (data/styles.yml) : idempotent, sans lui la bibliotheque arrive vide.
    run_console app:sync:style-catalog 2>&1 | tee "$BACKUP/style-catalog.log"
    # Le dictionnaire du navigateur (public/locale) n'est pas versionne : sans lui les elements de base se lisent en anglais.
    run_console app:locale:build > "$BACKUP/locale-build.log" 2>&1
    # Ecrit sous umask 077 : le serveur web ne pouvait pas le lire (403 sur /locale, 30/09).
    [[ ! -d "$LIVE/locale" ]] || { chmod 0755 "$LIVE/locale"; find "$LIVE/locale" -type f -exec chmod 0644 {} +; }
    reset_cache
    run_console app:cache:warm 2>&1 | tee "$BACKUP/cache-warm.log"
    chmod 600 "$BACKUP"/*.log
    printf '[BASE_ET_CACHE_OK]\n'

    install -m 0644 "$PACKAGE/public/index.php" "$LIVE/.index.php.release.$$"
    mv -f "$LIVE/.index.php.release.$$" "$LIVE/index.php"
    printf '[SITE_REACTIVE]\n'

    refresh_opcache
    sleep 5

    local live ready version
    live="$(health live)" || die "Le site ne répond pas après déploiement."
    # A cache written wrong by a process that started during the swap stays
    # wrong: one more reset, then the first web request writes it again.
    ready="$(health ready)" || { printf '[CACHE_REFAIT]\n'; reset_cache; refresh_opcache; ready="$(health ready)"; } \
        || die "Le site n'est pas prêt après déploiement."
    version="$(health version)" || die "La version du site est illisible après déploiement."
    [[ "$live" == *'"status":"alive"'* ]] || die "Réponse de vie invalide."
    [[ "$ready" == *'"status":"ready"'* ]] || die "Réponse de disponibilité invalide."
    [[ "$version" == *"\"sha\":\"$DEPLOY_SHA\""* ]] || die "Le site ne sert pas le commit attendu."

    printf '%s\n' "$version" > "$BACKUP/health-version.after.json"
    chmod 600 "$BACKUP/health-version.after.json"

    CRITICAL_STARTED=0
    trap - ERR
    prune_old_releases

    printf '[DEPLOIEMENT_OK] branche=%s commit=%s backup=%s\n' "$DEPLOY_REF" "$DEPLOY_SHA" "$BACKUP"
}

main "$@"
