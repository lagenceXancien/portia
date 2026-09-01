#!/bin/bash
# audit-tools.sh
# Usage: chmod +x audit-tools.sh && ./audit-tools.sh /chemin/vers/Avatawork

set -e

PROJECT_DIR="${1:-.}"
OUTPUT_DIR="$PROJECT_DIR/audit-results"
mkdir -p "$OUTPUT_DIR"

echo "============================================"
echo "  Audit complémentaire - Avatawork"
echo "  Projet: $PROJECT_DIR"
echo "  Résultats: $OUTPUT_DIR"
echo "============================================"

# 1. gitleaks
echo ""
echo "[1/5] gitleaks — Scan de secrets..."
if command -v gitleaks &> /dev/null; then
    gitleaks detect \
        --source "$PROJECT_DIR" \
        --no-git \
        --report-format json \
        --report-path "$OUTPUT_DIR/gitleaks-report.json" \
        --verbose 2>&1 || true
    echo "  ✅ Terminé → $OUTPUT_DIR/gitleaks-report.json"
else
    echo "  ❌ gitleaks non installé"
fi

# 2. semgrep
echo ""
echo "[2/5] semgrep — Analyse SAST..."
if command -v semgrep &> /dev/null; then
    semgrep scan \
        --config auto \
        --config p/owasp-top-ten \
        --config p/php \
        "$PROJECT_DIR/src" \
        --json \
        --output "$OUTPUT_DIR/semgrep-report.json" \
        --timeout 300 2>&1 || true
    echo "  ✅ Terminé → $OUTPUT_DIR/semgrep-report.json"
else
    echo "  ❌ semgrep non installé"
fi

# 3. scancode-toolkit
echo ""
echo "[3/5] scancode-toolkit — Analyse des licences..."
if command -v scancode &> /dev/null; then
    scancode-cli \
        "$PROJECT_DIR/src" \
        --license \
        --copyright \
        --package \
        --json-pp "$OUTPUT_DIR/scancode-report.json" \
        --timeout 300 \
        --processes 4 2>&1 || true
    echo "  ✅ Terminé → $OUTPUT_DIR/scancode-report.json"
else
    echo "  ❌ scancode-toolkit non installé"
fi

# 4. trivy
echo ""
echo "[4/5] trivy — Scan CVE..."
if command -v trivy &> /dev/null; then
    trivy fs \
        "$PROJECT_DIR" \
        --scanners vuln \
        --severity HIGH,CRITICAL,MEDIUM \
        --format json \
        --output "$OUTPUT_DIR/trivy-report.json" \
        --ignore-unfixed=false 2>&1 || true
    echo "  ✅ Terminé → $OUTPUT_DIR/trivy-report.json"
else
    echo "  ❌ trivy non installé"
fi

# 5. grype
echo ""
echo "[5/5] grype — Scan CVE complémentaire..."
if command -v grype &> /dev/null; then
    grype \
        "dir:$PROJECT_DIR" \
        --only-fixed \
        --output json \
        --file "$OUTPUT_DIR/grype-report.json" 2>&1 || true
    echo "  ✅ Terminé → $OUTPUT_DIR/grype-report.json"
else
    echo "  ❌ grype non installé"
fi

echo ""
echo "============================================"
echo "  Audit terminé !"
echo "  Résultats dans: $OUTPUT_DIR"
echo "============================================"
ls -la "$OUTPUT_DIR"