#!/usr/bin/env bash
#
# Met à jour un VPS préparé par provision-vps.sh depuis ce poste, sans GitHub :
# le commit courant (git archive), les assets déjà construits (npm run build ; seuls
# ceux que la release précédente n'a pas partent, le reste est recopié sur le serveur),
# les dépendances (reprises de la release précédente si composer.lock n'a pas
# changé), puis deploy-remote.sh et le redémarrage des workers des Agents.
#
#   bash scripts/deploy-vps.sh [hôte SSH, défaut avatawork-vps] [site, défaut https://recette.avatawork.com]
#
set -Eeuo pipefail

HOST="${1:-avatawork-vps}"
SITE="${2:-https://recette.avatawork.com}"
SHA="$(git rev-parse HEAD)"
BRANCH="$(git rev-parse --abbrev-ref HEAD)"
RELEASES=/home/avatawork/avatawork-releases
PACKAGE="$RELEASES/$SHA/package"

[[ -z "$(git status --porcelain -- src resources config bootstrap migrations public/index.php)" ]] \
    || { echo "Des changements ne sont pas commités : ils ne partiraient pas." >&2; exit 1; }
[[ -f public/.vite/manifest.json ]] || { echo "Assets absents : npm run build d'abord." >&2; exit 1; }

# 300 Mo en clair sur une liaison lente : la connexion tombait en plein envoi (30/09). Compressé, avec un
# signe de vie toutes les 15 s, et repris jusqu'à trois fois (l'extraction réécrit les mêmes fichiers).
SSH=(ssh -o ServerAliveInterval=15 -o ServerAliveCountMax=8 "$HOST")
send() {
    local what="$1"; shift
    for attempt in 1 2 3; do
        if "$@" | gzip -1 | "${SSH[@]}" "tar -xzf - -C $PACKAGE"; then return 0; fi
        echo "Envoi $what interrompu (essai $attempt), nouvelle tentative…" >&2; sleep 5
    done
    echo "Envoi $what impossible après 3 essais." >&2; exit 1
}
echo "== Envoi de $SHA ($BRANCH)"
"${SSH[@]}" "install -d -o avatawork -g avatawork $RELEASES/$SHA $PACKAGE"
send code git archive --format=tar HEAD
# Les assets pèsent 500 Mo (3 000 fichiers) et la liaison tombait en plein envoi, trois essais de suite (09/11).
# Ceux de la release précédente sont recopiés sur le serveur ; ne partent que les nouveaux, ou ceux dont la taille
# a changé (les noms Vite portent un hash, la taille couvre les autres). Sans release précédente, tout part.
PREVIOUS="$("${SSH[@]}" "ls -1dt $RELEASES/*/package 2>/dev/null | grep -v '/$SHA/' | head -1" || true)"
LISTS="$(mktemp -d)"
trap 'rm -rf "$LISTS"' EXIT
if [[ -n "$PREVIOUS" ]] && "${SSH[@]}" "test -d $PREVIOUS/public/assets && mkdir -p $PACKAGE/public && rm -rf $PACKAGE/public/assets && cp -a $PREVIOUS/public/assets $PACKAGE/public/assets"; then
    "${SSH[@]}" "cd $PACKAGE/public/assets && find . -type f -printf '%P\t%s\n'" | LC_ALL=C sort > "$LISTS/server"
    (cd public/assets && find . -type f -printf '%P\t%s\n') | LC_ALL=C sort > "$LISTS/here"
    LC_ALL=C comm -23 "$LISTS/here" "$LISTS/server" | cut -f1 | sed 's#^#public/assets/#' > "$LISTS/new"
    echo "== Assets : $(wc -l < "$LISTS/new") nouveaux sur $(wc -l < "$LISTS/here"), les autres repris de $(basename "$(dirname "$PREVIOUS")")"
    send assets tar -cf - public/.vite -T "$LISTS/new"
else
    send assets tar -cf - public/.vite public/assets
fi

ssh "$HOST" bash -s -- "$SHA" "$BRANCH" "$SITE" <<'REMOTE'
set -Eeuo pipefail
SHA="$1"; BRANCH="$2"; SITE="$3"
RELEASES=/home/avatawork/avatawork-releases
PACKAGE="$RELEASES/$SHA/package"
chown -R avatawork:avatawork "$RELEASES/$SHA"
# The newest release whose dependencies are complete: a release cut short (two installs at once, 22/11) left a
# vendor without its autoload.php, and copying it made every next install stop at « Dépendances PHP absentes ».
previous=""
for candidate in $(ls -1dt "$RELEASES"/*/package 2>/dev/null | grep -v "/$SHA/" || true); do
    if [[ -f "$candidate/vendor/autoload.php" ]]; then previous="$candidate"; break; fi
done
if [[ -n "$previous" ]] && cmp -s "$previous/composer.lock" "$PACKAGE/composer.lock"; then
    echo "== Dépendances reprises de $(basename "$(dirname "$previous")")"
    cp -a "$previous/vendor" "$PACKAGE/vendor"
    [[ ! -d "$previous/public/e" ]] || cp -a "$previous/public/e" "$PACKAGE/public/e"
else
    echo "== composer install"
    (cd "$PACKAGE" && sudo -u avatawork -H composer install --no-dev --no-interaction --no-progress --prefer-dist --optimize-autoloader)
fi
echo "== deploy-remote.sh"
cd /home/avatawork
sudo -u avatawork -H env DEPLOY_SHA="$SHA" DEPLOY_REF="$BRANCH" AVATAWORK_ROOT=/var/www/avatawork \
    AVATAWORK_RELEASES="$RELEASES" AVATAWORK_BACKUPS=/home/avatawork/avatawork-release-backups AVATAWORK_SITE="$SITE" AVATAWORK_OPCACHE_BY_CALLER=1 \
    bash "$PACKAGE/scripts/deploy-remote.sh" 2>&1 | grep -E '^\[|ERREUR|SITE_|BACKUP='
# Recharger PHP-FPM vide l'OPcache sans couper les requêtes en cours (le VPS ne sert plus d'autre PHP qu'index.php).
systemctl reload php8.3-fpm.service && echo '[OPCACHE_VIDE]'
systemctl restart avatawork-missions.service avatawork-missions-events.service
# Le rendu des montages (t15) : installé, il redémarre avec le reste ; sinon les montages se rendent sur place.
if [[ -f /etc/systemd/system/avatawork-missions-renders.service ]]; then systemctl restart avatawork-missions-renders.service; fi
# Le serveur d'événements : ses workers PHP redémarrent pour charger le nouveau code. Centrifugo ne redémarre
# jamais ici : chaque abonné connecté serait coupé (docs/infrastructure/REALTIME.md).
if [[ -f /etc/systemd/system/avatawork-realtime.service ]]; then systemctl restart avatawork-realtime.service; fi
systemctl is-active avatawork-missions.service avatawork-missions-events.service
REMOTE
