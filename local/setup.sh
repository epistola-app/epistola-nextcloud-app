#!/usr/bin/env bash
# Starts a local Nextcloud with this app, connected to the Epistola Suite's demo
# tenant on http://localhost:4000. Start the Suite first, from its own checkout:
#
#   ./gradlew :apps:epistola-demo:bootRun --args='--spring.profiles.active=demo,local \
#       --epistola.generation.interactive.public-base-url=http://localhost:4000'
#
# Then open http://localhost:8080 as admin/admin, or as alice/alice-password.
set -euo pipefail
cd "$(dirname "$0")/.."

: "${EPISTOLA_URL:=http://host.containers.internal:4000/api}"
: "${EPISTOLA_TENANT:=demo}"
# The demo tenant's well-known development key; never a real one.
: "${EPISTOLA_API_KEY:=epk_demo_000000000000000000000000000000000000}"
: "${SUITE_DB_CONTAINER:=epistola-postgres}"

occ() { docker compose exec -T -u www-data nextcloud php occ "$@"; }

echo "Building the front end"
pnpm install --frozen-lockfile >/dev/null
pnpm build >/dev/null

echo "Starting Nextcloud"
docker compose up -d

echo "Waiting for Nextcloud to install itself"
until occ status --output=json 2>/dev/null | grep -q '"installed":true'; do sleep 3; done

occ app:enable epistola
# The Suite runs on this machine, which Nextcloud treats as a local address.
occ config:system:set allow_local_remote_servers --value true --type boolean >/dev/null
EPISTOLA_API_KEY="$EPISTOLA_API_KEY" docker compose exec -T -u www-data -e EPISTOLA_API_KEY nextcloud \
	php occ epistola:connection:set default \
	--label "Epistola demo" --url "$EPISTOLA_URL" --tenant "$EPISTOLA_TENANT" \
	--organisation "Gemeente Voorbeeld"

echo "Creating a user with a profile to prefill from"
if ! occ user:info alice >/dev/null 2>&1; then
	docker compose exec -T -u www-data -e OC_PASS=alice-password nextcloud php occ user:add --password-from-env --display-name "Alice van Dijk" alice
fi
occ user:profile alice address "Stadhuisplein 1, Utrecht" >/dev/null
occ user:profile alice role "Beleidsmedewerker" >/dev/null
occ user:setting alice settings email alice@gemeente.example >/dev/null
docker compose exec -T -u www-data nextcloud sh -c 'mkdir -p data/alice/files/Brieven && php occ files:scan --path=/alice/files/Brieven -q'

echo "Letting Epistola's form send people back to this Nextcloud"
docker exec "$SUITE_DB_CONTAINER" psql -U epistola -d epistola -q -c \
	"update applications set allowed_return_urls = array(select distinct unnest(allowed_return_urls || '{http://localhost:8080}')) where tenant_key = '$EPISTOLA_TENANT' and id = '00000000-0000-0000-0000-200000000001'"

occ epistola:connection:list
echo "Ready: http://localhost:8080/apps/epistola/"
