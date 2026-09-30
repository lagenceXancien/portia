#!/usr/bin/env bash
# Tells whether the main branch is protected as US-151 asks: pull request
# required, code owner approval, green CI required, no force push.
#
#   scripts/check-branch-protection.sh [owner/repository]
#
# Read-only: it changes nothing on GitHub. Needs the gh command, signed in
# with an account that can read the repository settings. Exit code 0 when
# every rule is in force, 1 otherwise.

set -uo pipefail

REPOSITORY="${1:-lagenceX/portia}"
BRANCH="main"
FAILED=0

check() {
    if [ "$2" = "true" ]; then
        printf 'OK       %s\n' "$1"
    else
        printf 'MISSING  %s\n' "$1"
        FAILED=1
    fi
}

command -v gh >/dev/null 2>&1 || { echo "ERROR: the gh command is required" >&2; exit 2; }

# Rules that apply to the branch, whatever their origin (ruleset or classic
# branch protection).
RULES="$(gh api "repos/$REPOSITORY/rules/branches/$BRANCH" 2>/dev/null || true)"
PROTECTION="$(gh api "repos/$REPOSITORY/branches/$BRANCH/protection" 2>/dev/null || true)"

has_rule() {
    printf '%s' "$RULES" | grep -q "\"type\": *\"$1\"" && echo true || echo false
}
protection() {
    printf '%s' "$PROTECTION" | grep -q "$1" && echo true || echo false
}
either() {
    if [ "$1" = "true" ] || [ "$2" = "true" ]; then echo true; else echo false; fi
}

check "pull request required before merging" \
    "$(either "$(has_rule pull_request)" "$(protection '"required_pull_request_reviews"')")"
check "approval of the code owners required" \
    "$(either "$(printf '%s' "$RULES" | grep -q '"require_code_owner_review": *true' && echo true || echo false)" \
              "$(protection '"require_code_owner_reviews": *true')")"
check "green CI required" \
    "$(either "$(has_rule required_status_checks)" "$(protection '"required_status_checks"')")"
check "force push forbidden" \
    "$(either "$(has_rule non_fast_forward)" "$(protection '"allow_force_pushes": *{[^}]*"enabled": *false')")"
check "branch deletion forbidden" \
    "$(either "$(has_rule deletion)" "$(protection '"allow_deletions": *{[^}]*"enabled": *false')")"

if [ "$FAILED" -ne 0 ]; then
    echo "The branch $BRANCH of $REPOSITORY is not protected as required."
    exit 1
fi
echo "The branch $BRANCH of $REPOSITORY is protected as required."
