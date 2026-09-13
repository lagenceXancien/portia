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
