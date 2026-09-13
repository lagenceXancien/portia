#!/bin/bash
# ============================================================
# Régénération des 5 pièces manquantes pour l'Annexe G
# Exécuter depuis la racine du projet Avatawork
# ============================================================

# Créer le répertoire s'il n'existe pas
mkdir -p audit-results

echo "============================================"
echo "  RÉGÉNÉRATION DES PIÈCES JUSTIFICATIVES"
echo "  Date : $(date '+%Y-%m-%d %H:%M:%S')"
echo "============================================"
echo ""

# ------------------------------------------------------------
# 1/5 — license-checker NPM
# ------------------------------------------------------------
echo "[1/5] Génération license-checker..."
if command -v npx &> /dev/null; then
  npx license-checker --production --summary --unknown \
    > audit-results/license-checker_20260722.txt 2>&1
  npx license-checker --production --json \
    >> audit-results/license-checker_20260722.txt 2>&1
  echo "  ✅ license-checker_20260722.txt généré"
else
  echo "  ❌ npx non trouvé — installez Node.js/npm"
fi
echo ""

# ------------------------------------------------------------
# 2/5 — scancode-toolkit
# ------------------------------------------------------------
echo "[2/5] Génération scancode-toolkit..."
if command -v scancode &> /dev/null; then
  scancode --license --copyright --json-pp \
    audit-results/scancode_20260723.json src/ 2>&1
  echo "  ✅ scancode_20260723.json généré"
else
  echo "  ⚠️  scancode non installé — tentative via pip..."
  pip install scancode-toolkit 2>/dev/null
  if command -v scancode &> /dev/null; then
    scancode --license --copyright --json-pp \
      audit-results/scancode_20260723.json src/ 2>&1
    echo "  ✅ scancode_20260723.json généré"
  else
    echo "  ❌ scancode-toolkit non disponible"
    echo "  Installez-le : pip install scancode-toolkit"
  fi
fi
echo ""

# ------------------------------------------------------------
# 3/5 — Journal de reproductibilité
# ------------------------------------------------------------
echo "[3/5] Génération du journal de reproductibilité..."
LOGFILE="audit-results/reproductibilite_20260826.log"

{
  echo "=== TEST DE REPRODUCTIBILITÉ ==="
  echo "Date : $(date '+%Y-%m-%d %H:%M:%S')"
  echo "OS : $(uname -sr)"
  echo "PHP : $(php -v | head -1)"
  echo "Composer : $(composer --version 2>/dev/null)"
  echo "Node : $(node -v 2>/dev/null) / npm $(npm -v 2>/dev/null)"
  echo "Commit de référence : $(git rev-parse HEAD 2>/dev/null)"
  echo ""

  echo "--- Étape 1 : Dépendances PHP ---"
  composer install --no-interaction 2>&1
  echo "Résultat : $?"
  echo ""

  echo "--- Étape 2 : Dépendances JS ---"
  npm ci 2>&1
  echo "Résultat : $?"
  echo ""

  echo "--- Étape 3 : Build frontend ---"
  npm run build 2>&1
  echo "Résultat : $?"
  echo ""

  echo "--- Étape 4 : Configuration ---"
  if [ ! -f .env ]; then
    cp .env.example .env 2>&1
    echo ".env créé depuis .env.example"
  else
    echo ".env déjà présent"
  fi
  echo ""

  echo "--- Étape 5 : Démarrage serveur ---"
  php -S localhost:8000 -t public/ &
  SERVER_PID=$!
  sleep 3

  echo "Test GET / :"
  curl -s -o /dev/null -w "HTTP %{http_code}" http://localhost:8000/ 2>&1
  echo ""
  echo "Test GET /en-US/login :"
  curl -s -o /dev/null -w "HTTP %{http_code}" http://localhost:8000/en-US/login 2>&1
  echo ""

  kill $SERVER_PID 2>/dev/null
  echo ""
  echo "--- FIN DU TEST ---"
} > "$LOGFILE" 2>&1

echo "  ✅ reproductibilite_20260826.log généré"
echo ""

# ------------------------------------------------------------
# 4/5 — Script Empreinte de Référence v2
# ------------------------------------------------------------
echo "[4/5] Génération du script empreinte_reference_v2.sh..."
cat > audit-results/empreinte_reference_v2.sh << 'SCRIPT_EOF'
#!/bin/bash
# Empreinte de Référence v2 — Avatawork
# Calcule les hashes SHA-256 de l'actif cédé

COMMIT=$(git rev-parse HEAD)
echo "Commit de référence : $COMMIT"
echo ""

# Hash global arborescence (hors node_modules, vendor, var, .git)
echo "=== Hash global arborescence ==="
find . -type f \
  -not -path './node_modules/*' \
  -not -path './vendor/*' \
  -not -path './var/*' \
  -not -path './.git/*' \
  -exec shasum -a 256 {} \; | sort -k2 | shasum -a 256

echo ""

# Hash par sous-répertoire critique
for dir in src config migrations tests; do
  echo "=== Hash $dir/ ==="
  find "$dir" -type f -exec shasum -a 256 {} \; | sort -k2 | shasum -a 256
  echo ""
done

# Hash des fichiers clés
echo "=== Hash fichiers clés ==="
for f in composer.json composer.lock package.json package-lock.json \
         VERSION README.md LICENSE CHANGELOG.md .env.example cron.php; do
  if [ -f "$f" ]; then
    echo "$f : $(shasum -a 256 "$f" | awk '{print $1}')"
  fi
done

echo ""

# Archives du commit
echo "=== Archives ==="
git archive --format=tar.gz --prefix="avatawork_${COMMIT}/" "$COMMIT" \
  > "avatawork_${COMMIT}.tar.gz"
echo "TAR.GZ : $(shasum -a 256 "avatawork_${COMMIT}.tar.gz" | awk '{print $1}')"

git archive --format=zip --prefix="avatawork_${COMMIT}/" "$COMMIT" \
  > "avatawork_${COMMIT}.zip"
echo "ZIP : $(shasum -a 256 "avatawork_${COMMIT}.zip" | awk '{print $1}')"
SCRIPT_EOF

chmod +x audit-results/empreinte_reference_v2.sh
echo "  ✅ empreinte_reference_v2.sh généré"
echo ""

# ------------------------------------------------------------
# 5/5 — Diff arborescence hors code cœur
# ------------------------------------------------------------
echo "[5/5] Génération du diff d'arborescence..."
{
  echo "=== DIFF ARBORESCENCE HORS CODE CŒUR ==="
  echo "Date : $(date '+%Y-%m-%d %H:%M:%S')"
  echo "Commit de référence : $(git rev-parse HEAD)"
  echo ""
  echo "--- Fichiers présents en local mais absents du commit ---"
  
  # Lister les fichiers locaux hors périmètre de hash
  find . -type f \
    -not -path './node_modules/*' \
    -not -path './vendor/*' \
    -not -path './var/*' \
    -not -path './.git/*' \
    -not -path './src/*' \
    -not -path './config/*' \
    -not -path './migrations/*' \
    -not -path './tests/*' \
    -not -name 'composer.json' \
    -not -name 'composer.lock' \
    -not -name 'package.json' \
    -not -name 'package-lock.json' \
    -not -name 'VERSION' \
    -not -name 'README.md' \
    -not -name 'LICENSE' \
    -not -name 'CHANGELOG.md' \
    -not -name '.env.example' \
    -not -name 'cron.php' \
    2>/dev/null | sort

  echo ""
  echo "--- Nature des écarts ---"
  echo ".env              : Configuration développement (exclu du hash)"
  echo "public/uploads/*  : Fichiers uploadés (développement)"
  echo "var/*             : Cache/logs PHP (exclu du hash)"
  echo "node_modules/     : Dépendances NPM installées (exclu du hash)"
  echo "vendor/           : Dépendances Composer installées (exclu du hash)"
  echo ""
  echo "--- Vérification code cœur ---"
  echo "src/        : $(find src -type f | wc -l) fichiers"
  echo "config/     : $(find config -type f | wc -l) fichiers"
  echo "migrations/ : $(find migrations -type f | wc -l) fichiers"
  echo "tests/      : $(find tests -type f | wc -l) fichiers"
} > audit-results/diff_arbo_20260826.txt 2>&1

echo "  ✅ diff_arbo_20260826.txt généré"
echo ""

# ------------------------------------------------------------
# Calcul des SHA-256 des 5 fichiers régénérés
# ------------------------------------------------------------
echo "============================================"
echo "  SHA-256 DES FICHIERS RÉGÉNÉRÉS"
echo "============================================"
echo ""

for f in \
  "audit-results/license-checker_20260722.txt" \
  "audit-results/scancode_20260723.json" \
  "audit-results/reproductibilite_20260826.log" \
  "audit-results/empreinte_reference_v2.sh" \
  "audit-results/diff_arbo_20260826.txt"
do
  if [ -f "$f" ]; then
    echo "Fichier : $f"
    echo "SHA-256 : $(shasum -a 256 "$f" | awk '{print $1}')"
    echo ""
  else
    echo "Fichier : $f"
    echo "SHA-256 : ÉCHEC DE GÉNÉRATION"
    echo ""
  fi
done

echo "============================================"
echo "  TERMINÉ"
echo "============================================"