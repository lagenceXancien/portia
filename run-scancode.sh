#!/bin/bash
set -e

PROJECT_DIR="${1:-/Users/macbook/Desktop/Avatawork-main-3a25f206}"
OUTPUT_DIR="$PROJECT_DIR/audit-results"
mkdir -p "$OUTPUT_DIR"

echo "🔍 Scancode-toolkit — Audit Avatawork"
echo "   Projet : $PROJECT_DIR"
echo "   Résultats : $OUTPUT_DIR"
echo ""

# Vérification installation
if ! command -v scancode &> /dev/null; then
    echo "❌ scancode non installé. Exécution : pip install scancode-toolkit"
    pip install scancode-toolkit
fi

echo "📂 [1/2] Scan de src/ ..."
scancode "$PROJECT_DIR/src" \
  --license --copyright --package \
  --json-pp "$OUTPUT_DIR/scancode-src-report.json" \
  --timeout 300 --processes 4 \
  2>&1 | tail -5

echo ""
echo "📦 [2/2] Scan de vendor/ ..."
scancode "$PROJECT_DIR/vendor" \
  --license --copyright \
  --json-pp "$OUTPUT_DIR/scancode-vendor-report.json" \
  --timeout 1200 --processes 4 \
  2>&1 | tail -5

echo ""
echo "✅ Scans terminés. Exécutez les commandes d'extraction ci-dessus."