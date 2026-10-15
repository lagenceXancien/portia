#!/usr/bin/env bash
# Delivery archives and their fingerprints (US-171, US-172).
#
#   scripts/release-archive.sh [commit] [output directory]
#
# Builds, from the given commit (default HEAD), the two archives of the
# delivery package with "git archive", which applies the export-ignore rules
# of .gitattributes, then writes SHA256SUMS: the two archives, the core
# perimeter (src/, config/, migrations/, tests/) and the key files. Every
# value is computed from the git objects of the commit, never from the
# working tree, so anyone with the repository obtains the same numbers.
#
# Exit code 1 when the archives contain something they must not.

set -euo pipefail

COMMIT="$(git rev-parse --verify "${1:-HEAD}^{commit}")"
SHORT="$(git rev-parse --short=12 "$COMMIT")"
OUT="${2:-dist}"
NAME="avatawork-$(git show "$COMMIT:VERSION" | tr -d '[:space:]')-$SHORT"
# C2-24: "(.*/)?\._" also catches a "._*" file at the root of the archive.
FORBIDDEN='^[^/]+/(\.env($|\.(?!example))|vendor/|node_modules/|var/.+|public/uploads/.+|empreinte_output/|(.*/)?\._|.*\.DS_Store)'

mkdir -p "$OUT"

git archive --format=tar.gz --prefix="$NAME/" -o "$OUT/$NAME.tar.gz" "$COMMIT"
git archive --format=zip --prefix="$NAME/" -o "$OUT/$NAME.zip" "$COMMIT"

# What the archives hold, against what they must not.
tar -tzf "$OUT/$NAME.tar.gz" > "$OUT/$NAME.files.txt"
# grep -c rather than grep -q: with pipefail, an early exit of grep -q would
# hide the match behind a broken pipe.
FOUND="$(grep -vE "/(\.htaccess|\.gitkeep)$" "$OUT/$NAME.files.txt" | grep -cP "$FORBIDDEN" || true)"
if [ "$FOUND" -gt 0 ]; then
    echo "ERROR: the archive holds $FOUND entries that must stay out of the delivery package:" >&2
    grep -vE "/(\.htaccess|\.gitkeep)$" "$OUT/$NAME.files.txt" | grep -P "$FORBIDDEN" >&2
    exit 1
fi

# Fingerprint of a set of tracked paths: for every file, its blob content
# hashed, listed with its path, sorted, then hashed as a whole.
perimeter() {
    git ls-tree -r --name-only "$COMMIT" -- "$@" \
        | LC_ALL=C sort \
        | while IFS= read -r path; do
            printf '%s  %s\n' "$(git cat-file blob "$COMMIT:$path" | sha256sum | cut -c1-64)" "$path"
        done \
        | sha256sum | cut -c1-64
}

{
    printf '# Avatawork delivery package, commit %s, built with git %s\n' "$COMMIT" "$(git --version | cut -d' ' -f3)"
    printf '# Archives\n'
    (cd "$OUT" && sha256sum "$NAME.tar.gz" "$NAME.zip")
    printf '# Core perimeter: every tracked file under the path, content hashed, sorted, hashed\n'
    for path in src config migrations tests; do
        printf '%s  perimeter:%s/ (%s files)\n' "$(perimeter "$path")" "$path" "$(git ls-tree -r --name-only "$COMMIT" -- "$path" | wc -l)"
    done
    printf '%s  perimeter:core (src config migrations tests)\n' "$(perimeter src config migrations tests)"
    printf '# Key files, content of the blob\n'
    for file in composer.json composer.lock package.json package-lock.json VERSION README.md LICENSE CHANGELOG.md .env.example cron.php Dockerfile docker-compose.yml; do
        if git cat-file -e "$COMMIT:$file" 2>/dev/null; then
            printf '%s  %s\n' "$(git cat-file blob "$COMMIT:$file" | sha256sum | cut -c1-64)" "$file"
        fi
    done
} > "$OUT/$NAME.SHA256SUMS"

printf '%s\n' "$OUT/$NAME.tar.gz" "$OUT/$NAME.zip" "$OUT/$NAME.SHA256SUMS"
