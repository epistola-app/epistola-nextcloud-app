#!/usr/bin/env bash
# Fails when a change that reaches users comes without a changelog entry.
#
#   scripts/check-changelog.sh <base> <head>
#
# What reaches users is what the app ships: lib/, src/, appinfo/, templates/,
# img/ and the JavaScript dependencies. Set NO_CHANGELOG=true, as the
# `no-changelog` pull request label does, for a change that has nothing to tell
# someone upgrading.
set -euo pipefail

base="${1:?base commit}"
head="${2:?head commit}"

if [ "${NO_CHANGELOG:-false}" = "true" ]; then
  echo "Labelled no-changelog: not checked."
  exit 0
fi

changed="$(git diff --name-only "${base}...${head}")"
shipped="$(grep -E '^(lib|src|appinfo|templates|img)/|^package\.json$' <<<"${changed}" || true)"

if [ -n "${shipped}" ] && ! grep -qx 'CHANGELOG.md' <<<"${changed}"; then
  echo "::error::This changes what the app ships, but not CHANGELOG.md:"
  echo "  ${shipped//$'\n'/$'\n'  }"
  echo "Add an entry, or label the pull request no-changelog if nothing here concerns someone upgrading."
  exit 1
fi
echo "Changelog entry present where needed."
