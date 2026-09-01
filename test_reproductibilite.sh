#!/usr/bin/env bash
#===============================================================================
# TEST DE REPRODUCTIBILITE — Avatawork (build from scratch, sans Docker)
# Principe : copie propre du code + installation depuis zéro + démarrage
# Usage : ./test_reproductibilite.sh /chemin/source /tmp/avatawork-test
#===============================================================================
set -uo pipefail

SOURCE="${1:?Usage: $0 <dossier-source> <dossier-test>}"
WORKDIR="${2:?Usage: $0 <dossier-source> <dossier-test>}"
LOG="$(dirname "$0")/reproductibilite_$(date +%Y%m%d_%H%M).log"

step() {
  local label="$1"; shift
  echo "=== $label ===" | tee -a "$LOG"
  local start=$(date +%s)
  if "$@" >>"$LOG" 2>&1; then
    local end=$(date +%s)
    echo "✅ SUCCÈS ($((end-start))s)" | tee -a "$LOG"
  else
    local end=$(date +%s)
    echo "❌ ÉCHEC ($((end-start))s) — voir $LOG" | tee -a "$LOG"
    echo ">>> Continuer ou corriger puis relancer." | tee -a "$LOG"
  fi
}

echo "TEST DE REPRODUCTIBILITE — $(date)" | tee "$LOG"
echo "Environnement:" | tee -a "$LOG"
echo "  OS       : $(uname -s) $(uname -r)" | tee -a "$LOG"
echo "  PHP      : $(php -v 2>/dev/null | head -1 || echo 'ABSENT')" | tee -a "$LOG"
echo "  Composer : $(composer --version 2>/dev/null || echo 'ABSENT')" | tee -a "$LOG"
echo "  Node     : $(node -v 2>/dev/null || echo 'ABSENT')" | tee -a "$LOG"
echo "  npm      : $(npm -v 2>/dev/null || echo 'ABSENT')" | tee -a "$LOG"

#--- 1. Copie propre SANS les artefacts existants ------------------------------
rm -rf "$WORKDIR"; mkdir -p "$WORKDIR"
step "1. Copie du code (sans vendor/, node_modules/, var/, .git)" \
  rsync -a --exclude 'node_modules' --exclude 'vendor' \
        --exclude 'var' --exclude '.git' --exclude '.env' \
        "$SOURCE/" "$WORKDIR/"
cd "$WORKDIR"

#--- 2. Installation des dépendances -------------------------------------------
step "2a. Dépendances PHP (composer install)" \
  composer install --no-interaction --prefer-dist
step "2b. Dépendances JS (npm ci)" npm ci
step "2c. Build frontend (Vite)" npm run build

#--- 3. Configuration depuis .env.example uniquement ----------------------------
step "3. Création .env depuis .env.example" cp .env.example .env
echo ">>> ACTION MANUELLE : adapter .env (DB SQLite conseillée pour le test)," | tee -a "$LOG"
echo "    puis relancer ce script avec SKIP_INSTALL=1 si nécessaire." | tee -a "$LOG"

#--- 4. Initialisation base de données (À ADAPTER selon ta procédure réelle) ----
# Décommente/adapte la ligne qui correspond à ce que tu as réellement fait :
# step "4. Migrations" php bin/console doctrine:migrations:migrate --no-interaction
# step "4. Migrations" php vendor/bin/doctrine-migrations migrate --no-interaction
# step "4. Init DB"    php scripts/install.php

#--- 5. Démarrage serveur (sans Docker) -----------------------------------------
php -S 127.0.0.1:8080 -t public/ >>"$LOG" 2>&1 &
SERVER_PID=$!
sleep 3
HTTP_CODE="$(curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:8080/ || echo '000')"
if [ "$HTTP_CODE" = "200" ] || [ "$HTTP_CODE" = "302" ]; then
  echo "✅ 5. Serveur démarré — HTTP $HTTP_CODE sur http://127.0.0.1:8080/" | tee -a "$LOG"
else
  echo "❌ 5. Serveur — HTTP $HTTP_CODE (attendu 200/302)" | tee -a "$LOG"
fi
kill $SERVER_PID 2>/dev/null

echo "===============================================" | tee -a "$LOG"
echo "TERMINE — journal complet : $LOG" | tee -a "$LOG"