#!/usr/bin/env bash
#===============================================================================
# EMPREINTE DE REFERENCE v2 — Avatawork v4.1.1
# Compatible macOS (bash 3.2) et Linux — avec ou sans dépôt .git
# Usage : ./empreinte_reference_v2.sh
#===============================================================================
set -uo pipefail

OUT_DIR="empreinte_output"
DATE_EXEC="$(date '+%Y-%m-%d %H:%M:%S %Z')"
mkdir -p "$OUT_DIR"
REPORT="$OUT_DIR/EMPREINTE_REFERENCE.md"

sha256_file() {
  if command -v shasum >/dev/null 2>&1; then shasum -a 256 "$1" | awk '{print $1}'
  else sha256sum "$1" | awk '{print $1}'; fi
}

#--- Hashes de référence du rapport v1.0 (pour comparaison automatique) -------
REF_GLOBAL="9f3b64c9966a3e872b88193f0052c10f10a96fc969f2bfc4db3cf8fcf44eed48"
REF_SRC="3aaa14be472fcc55edd75850c6dad70b18936e9aca302b471ec25fe5c8e5fa68"
REF_CONFIG="395017535e3ab466890b278e124064dfb798f05031d9f5affde0aedf074d55eb"
REF_MIGRATIONS="6e82f61462e8158aca239df1e8b82282911c3dbe8ee62499b3697355cfc09c3a"
REF_TESTS="897f19c4afd409272cbdec729323838efb33ec86802209a7d161f9cfb3398a6b"

ref_fichier() {
  case "$1" in
    composer.json)      echo "08a0f135dc3a43b4b08baa25e302f9c646fda38a8323c9f5c81166267ef4683e";;
    composer.lock)      echo "56e08daebc5dce6091e1e613056fa9e179215faccb3e0b5cd5ebd4448defea7f";;
    package.json)       echo "1d534fb1b7303644ba04111f0bad45da936a3ec27a3737ecc9a313686d9a1629";;
    package-lock.json)  echo "8892a2d1b185fb0ee28ec0b5b54bd57c9c0e97d5d12cdf795473ee81112ec1a2";;
    VERSION)            echo "9737915fce5e934ea348658fccb82a4c532157d2161bb032a240c2837b8f66cb";;
    README.md)          echo "c14d14e6f5dc28312224ad6226963e6a05aaecc300beec576caa7780beab304a";;
    LICENSE)            echo "5702ed984c292602338476adf5f31d3738b630d8aeeb1e9931e32339aca4f3c1";;
    CHANGELOG.md)       echo "a275bdef18ca743c1e187c92c3853ae8931300530efdf838325c3ed8c982a31d";;
    .env.example)       echo "72f3e5324ba99463e4faa847c9f017d824ebe3ae118a1bfd664816cc5a022c4e";;
    cron.php)           echo "fc77c3f63dfbe99837edcee01b85aa03d9d46b451a0f28d419be951bd52bff28";;
    *) echo "";;
  esac
}

cmp_hash() {
  if [ "$1" = "$2" ]; then echo "✅ IDENTIQUE"; else echo "❌ DIFFÉRENT"; fi
}

echo "==============================================================="
echo " EMPREINTE DE REFERENCE — Avatawork — $DATE_EXEC"
echo "==============================================================="

#--- Détection commit (mode git ou nom de dossier ZIP GitHub) ------------------
GIT_MODE="non"
COMMIT="N/A"; BRANCH="N/A"; COMMIT_DATE="N/A"; COMMIT_AUTHOR="N/A"
NB_COMMITS="N/A"; REMOTE_URL="N/A"
ZIP_SHA="$(basename "$(pwd)" | sed -n 's/.*-\([0-9a-f][0-9a-f]*\)$/\1/p')"

if [ -d ".git" ]; then
  GIT_MODE="oui"
  COMMIT="$(git rev-parse HEAD)"
  BRANCH="$(git rev-parse --abbrev-ref HEAD)"
  COMMIT_DATE="$(git log -1 --format=%cI)"
  COMMIT_AUTHOR="$(git log -1 --format='%an <%ae>')"
  NB_COMMITS="$(git rev-list --count HEAD)"
  REMOTE_URL="$(git remote get-url origin 2>/dev/null || echo 'aucun remote')"
  echo "[OK] Dépôt Git détecté — commit HEAD : $COMMIT"
  STAMP="$COMMIT"
else
  echo "[ALERTE] Pas de dépôt .git détecté (ZIP GitHub probable)."
  if [ -n "$ZIP_SHA" ]; then
    echo "[INFO] Le nom du dossier indique le commit GitHub : $ZIP_SHA"
    COMMIT="$ZIP_SHA (SHA court — à confirmer par le SHA complet 40 caractères)"
  fi
  STAMP="local_$(date +%Y%m%d_%H%M%S)"
fi

#--- Génération des archives ----------------------------------------------------
echo "[..] Génération des archives..."
ARCHIVE_TGZ="$OUT_DIR/avatawork_${STAMP}.tar.gz"
ARCHIVE_ZIP="$OUT_DIR/avatawork_${STAMP}.zip"

if [ "$GIT_MODE" = "oui" ]; then
  git archive --format=tar.gz -o "$ARCHIVE_TGZ" "$(git rev-parse HEAD)"
  git archive --format=zip    -o "$ARCHIVE_ZIP" "$(git rev-parse HEAD)"
else
  tar -czf "$ARCHIVE_TGZ" \
      --exclude='./node_modules' --exclude='./vendor' --exclude='./var' \
      --exclude='./.git' --exclude='./empreinte_output' .
  if command -v zip >/dev/null 2>&1; then
    zip -qr "$ARCHIVE_ZIP" . -x "./node_modules/*" "./vendor/*" "./var/*" \
        "./.git/*" "./empreinte_output/*"
  fi
fi
SHA_TGZ="$(sha256_file "$ARCHIVE_TGZ")"
if [ -f "$ARCHIVE_ZIP" ]; then SHA_ZIP="$(sha256_file "$ARCHIVE_ZIP")"; else SHA_ZIP="N/A"; fi
echo "[OK] Archives hachées."

#--- Hashes d'arborescence (3 variantes pour diagnostiquer la divergence) ------
echo "[..] Calcul des hashes d'arborescence (2-3 min)..."
HASH_GLOBAL="$(find . -type f \
  -not -path './node_modules/*' -not -path './vendor/*' \
  -not -path './var/*' -not -path './.git/*' -not -path './empreinte_output/*' \
  -exec shasum -a 256 {} \; | sort -k2 | shasum -a 256 | awk '{print $1}')"

HASH_GLOBAL_SANS_ENV="$(find . -type f \
  -not -path './node_modules/*' -not -path './vendor/*' \
  -not -path './var/*' -not -path './.git/*' -not -path './empreinte_output/*' \
  -not -name '.env' \
  -exec shasum -a 256 {} \; | sort -k2 | shasum -a 256 | awk '{print $1}')"

HASH_GLOBAL_PROPRE="$(find . -type f \
  -not -path './node_modules/*' -not -path './vendor/*' \
  -not -path './var/*' -not -path './.git/*' -not -path './empreinte_output/*' \
  -not -path './public/uploads/*' -not -name '.env' \
  -exec shasum -a 256 {} \; | sort -k2 | shasum -a 256 | awk '{print $1}')"

hash_dir() {
  if [ -d "$1" ]; then
    find "$1" -type f $2 -exec shasum -a 256 {} \; | sort -k2 | shasum -a 256 | awk '{print $1}'
  else echo "ABSENT"; fi
}
HASH_SRC="$(find src/ -type f -name '*.php' -exec shasum -a 256 {} \; | sort -k2 | shasum -a 256 | awk '{print $1}')"
HASH_CONFIG="$(hash_dir config/ '')"
HASH_MIGRATIONS="$(hash_dir migrations/ '')"
HASH_TESTS="$(hash_dir tests/ '')"

#--- Génération du rapport Markdown --------------------------------------------
cat > "$REPORT" <<EOF
# Empreinte de Référence — Avatawork v4.1.1
Générée le $DATE_EXEC

## Identification (note de cadrage 3.a–3.c)

| Élément | Valeur |
|---|---|
| Dépôt audité (3.a) | yvesZIO10/Avatawork |
| Branche auditée (3.b) | main |
| Commit de référence (3.c) | \`$COMMIT\` |
| Mode de calcul | $([ "$GIT_MODE" = "oui" ] && echo "dépôt Git local" || echo "arborescence locale (ZIP GitHub, sans .git)") |

## Empreintes des archives (note de cadrage 3.d)

| Archive | SHA-256 |
|---|---|
| $(basename "$ARCHIVE_TGZ") | \`$SHA_TGZ\` |
| $(basename "$ARCHIVE_ZIP") | \`$SHA_ZIP\` |

## Artefacts de build (note de cadrage 3.e)

| Artefact | Empreinte |
|---|---|
| Exécutable / image Docker / package de déploiement | **N/A** — aucun artefact compilé dans le périmètre (pas de Docker) |

## ⚖️ Contrôle de conformité avec le rapport v1.0 (§3.8.1)

| Périmètre | Hash recalculé | Hash rapport v1.0 | Verdict |
|---|---|---|---|
| Arborescence complète (variante A, méthode rapport) | \`$HASH_GLOBAL\` | \`$REF_GLOBAL\` | $(cmp_hash "$HASH_GLOBAL" "$REF_GLOBAL") |
| Arborescence hors .env (variante B) | \`$HASH_GLOBAL_SANS_ENV\` | \`$REF_GLOBAL\` | $(cmp_hash "$HASH_GLOBAL_SANS_ENV" "$REF_GLOBAL") |
| Arborescence hors .env et uploads (variante C) | \`$HASH_GLOBAL_PROPRE\` | \`$REF_GLOBAL\` | $(cmp_hash "$HASH_GLOBAL_PROPRE" "$REF_GLOBAL") |
| src/ (PHP uniquement) | \`$HASH_SRC\` | \`$REF_SRC\` | $(cmp_hash "$HASH_SRC" "$REF_SRC") |
| config/ | \`$HASH_CONFIG\` | \`$REF_CONFIG\` | $(cmp_hash "$HASH_CONFIG" "$REF_CONFIG") |
| migrations/ | \`$HASH_MIGRATIONS\` | \`$REF_MIGRATIONS\` | $(cmp_hash "$HASH_MIGRATIONS" "$REF_MIGRATIONS") |
| tests/ | \`$HASH_TESTS\` | \`$REF_TESTS\` | $(cmp_hash "$HASH_TESTS" "$REF_TESTS") |

## Hashes des fichiers clés

| Fichier | SHA-256 recalculé | Rapport v1.0 | Verdict |
|---|---|---|---|
EOF

for f in composer.json composer.lock package.json package-lock.json VERSION \
         README.md LICENSE CHANGELOG.md .env.example cron.php; do
  if [ -f "$f" ]; then
    H="$(sha256_file "$f")"
    R="$(ref_fichier "$f")"
    echo "| \`$f\` | \`$H\` | \`$R\` | $(cmp_hash "$H" "$R") |" >> "$REPORT"
  else
    echo "| \`$f\` | **FICHIER ABSENT** | \`$(ref_fichier "$f")\` | ❌ ABSENT |" >> "$REPORT"
  fi
done

cat >> "$REPORT" <<EOF

## Interprétation

- Si la **variante B** (hors .env) est IDENTIQUE : la version locale correspond à la version auditée (le rapport v1.0 excluait le .env de développement du périmètre de hash).
- Si **src/, config/, migrations/, tests/** sont IDENTIQUES mais l'arborescence globale DIFFÉRENTE : l'écart porte sur des fichiers hors code cœur (assets, docs, racine) — à lister.
- Si **src/ est DIFFÉRENT** : divergence substantielle confirmée entre la version remise/GitHub et la version auditée → constat à qualifier selon la grille §4 (modification non déclarée = Anomalie Majeure si non déclarée par écrit par le Vendeur).
EOF

echo "==============================================================="
echo " TERMINÉ — Rapport : $REPORT"
echo "---------------------------------------------------------------"
echo " VERDICTS RAPIDES :"
echo "  Arborescence (A) : $(cmp_hash "$HASH_GLOBAL" "$REF_GLOBAL")"
echo "  Arborescence (B, hors .env) : $(cmp_hash "$HASH_GLOBAL_SANS_ENV" "$REF_GLOBAL")"
echo "  Arborescence (C, hors .env+uploads) : $(cmp_hash "$HASH_GLOBAL_PROPRE" "$REF_GLOBAL")"
echo "  src/     : $(cmp_hash "$HASH_SRC" "$REF_SRC")"
echo "  config/  : $(cmp_hash "$HASH_CONFIG" "$REF_CONFIG")"
echo "  migrat./ : $(cmp_hash "$HASH_MIGRATIONS" "$REF_MIGRATIONS")"
echo "  tests/   : $(cmp_hash "$HASH_TESTS" "$REF_TESTS")"
echo "==============================================================="