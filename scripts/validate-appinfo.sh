#!/usr/bin/env bash
# Validates appinfo/info.xml against the App Store's schema, which refuses a
# release whose info.xml does not validate.
set -euo pipefail
cd "$(dirname "$0")/.."
mkdir -p build
curl -sSfL -o build/info.xsd https://apps.nextcloud.com/schema/apps/info.xsd
xmllint --noout --schema build/info.xsd appinfo/info.xml
