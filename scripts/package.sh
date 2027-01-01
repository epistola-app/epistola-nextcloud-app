#!/usr/bin/env bash
# Builds the tarball a Nextcloud server installs: build/artifacts/epistola.tar.gz,
# holding epistola/ with only what the server loads (ADR 0011). The same build
# runs locally (`mise run package`), on every pull request, and at release.
#
#   scripts/package.sh                build the front end, then package
#   SKIP_BUILD=1 scripts/package.sh   package the js/ already built
#
# To sign the app for release, as Nextcloud checks when it installs it, set
# SIGN_OCC to the occ of a Nextcloud server, and SIGN_KEY and SIGN_CERT to the
# app's private key and its certificate. The release workflow does.
set -euo pipefail
cd "$(dirname "$0")/.."

app=epistola
version="$(sed -n 's:.*<version>\(.*\)</version>.*:\1:p' appinfo/info.xml | head -1)"
package_version="$(sed -n 's/^[[:space:]]*"version": "\(.*\)",$/\1/p' package.json | head -1)"
if [ -z "$version" ] || [ "$version" != "$package_version" ]; then
  echo "::error::appinfo/info.xml says ${version:-nothing}, package.json says ${package_version:-nothing}: they must agree." >&2
  exit 1
fi

if [ -z "${SKIP_BUILD:-}" ]; then
  pnpm install --frozen-lockfile
  pnpm build
fi
[ -f js/epistola-main.mjs ] || { echo "::error::js/ is not built" >&2; exit 1; }

scripts/contract_client.py

out=build/artifacts
rm -rf "$out"
mkdir -p "$out/$app"
# What the server needs, and what the licence asks to travel with it. Nextcloud
# autoloads lib/ itself, with Epistola's client in lib/Vendor (ADR 0014); the app has
# no runtime Composer dependencies.
cp -R appinfo lib templates img LICENSE LICENSES README.md "$out/$app/"
python3 scripts/changelog.py packaged "$version" > "$out/$app/CHANGELOG.md"
mkdir -p "$out/$app/js"
find js -maxdepth 1 -type f -name '*.mjs' -exec cp {} "$out/$app/js/" \;

signed=
if [ -n "${SIGN_OCC:-}" ]; then
  php "$SIGN_OCC" integrity:sign-app --privateKey="$SIGN_KEY" --certificate="$SIGN_CERT" --path="$PWD/$out/$app"
  signed=1
fi

# macOS tar otherwise adds AppleDouble files (._Name.php) and extended attributes.
# Nextcloud scans lib/Controller for routes and fails on a ._ file there.
COPYFILE_DISABLE=1 tar --no-xattrs -czf "$out/$app.tar.gz" -C "$out" "$app"

# What must, and must never, be in it. Listed with Python, because macOS tar -t
# hides the AppleDouble entries it would itself have written.
listing="$(python3 -I -c 'import sys, tarfile; print("\n".join(tarfile.open(sys.argv[1]).getnames()))' "$out/$app.tar.gz")"
required=("$app/appinfo/info.xml" "$app/lib/AppInfo/Application.php" "$app/lib/Vendor/Epistola/Client/EpistolaClient.php" "$app/lib/Vendor/Epistola/Client/LICENSE" "$app/js/epistola-main.mjs" "$app/js/epistola-files.mjs" "$app/LICENSE")
[ -n "$signed" ] && required+=("$app/appinfo/signature.json")
for file in "${required[@]}"; do
  grep -qx "$file" <<<"$listing" || { echo "::error::$file is missing from the package" >&2; exit 1; }
done
if grep -E "^$app/(src|tests|node_modules|vendor|local|docs|bin|scripts|\.git|\.github)/|\.map$|/\._|/\.DS_Store$" <<<"$listing"; then
  echo "::error::the package carries files a server does not need (above)" >&2
  exit 1
fi
echo "$out/$app.tar.gz: $app $version${signed:+, signed}, $(wc -l <<<"$listing" | tr -d ' ') entries, $(du -h "$out/$app.tar.gz" | cut -f1)"
