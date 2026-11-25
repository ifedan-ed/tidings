#!/usr/bin/env bash
# Build the front end and install the app into the Nextcloud AIO container.
# Usage: ./deploy.sh            build and install
#        ./deploy.sh --no-build install what is already built
set -euo pipefail
APP_ID=tidings
SRC="$(cd "$(dirname "$0")" && pwd)"
CONTAINER=${CONTAINER:-nextcloud-aio-nextcloud}
DEST=/var/www/html/custom_apps/$APP_ID
occ() { docker exec -u www-data "$CONTAINER" php occ "$@"; }

if [ "${1:-}" != "--no-build" ]; then
	cd "$SRC"
	npm ci --no-audit --no-fund
	rm -rf js css
	npx vite build
fi

# Nextcloud busts browser caches for js/ and css/ with a ?v= value made from
# the app version. New assets under an unchanged version would leave browsers
# mixing a cached stylesheet with a new script (an unstyled page), so changed
# assets need a new version in appinfo/info.xml.
new_version=$(sed -n 's#.*<version>\(.*\)</version>.*#\1#p' "$SRC/appinfo/info.xml")
installed_version=$(docker exec "$CONTAINER" sh -c "sed -n 's#.*<version>\\(.*\\)</version>.*#\\1#p' '$DEST/appinfo/info.xml' 2>/dev/null" || true)
assets_hash() { (cd "$1" && find js css -type f -print0 | LC_ALL=C sort -z | xargs -0 sha256sum | sha256sum | cut -c1-16); }
new_assets=$(assets_hash "$SRC")
old_assets=$(docker exec "$CONTAINER" sh -c "cd '$DEST' 2>/dev/null && find js css -type f -print0 | LC_ALL=C sort -z | xargs -0 sha256sum | sha256sum | cut -c1-16" || true)
if [ "$new_version" = "$installed_version" ] && [ -n "$old_assets" ] && [ "$new_assets" != "$old_assets" ]; then
	echo "The front end changed but the version is still $new_version: raise <version> in appinfo/info.xml." >&2
	exit 1
fi

# Copy to a fresh folder, then swap, so a request never sees half a copy.
docker exec "$CONTAINER" rm -rf "$DEST.new"
docker exec "$CONTAINER" mkdir -p "$DEST.new"
tar -C "$SRC" -cf - appinfo lib templates img js css LICENSE | docker exec -i "$CONTAINER" tar -C "$DEST.new" -xf -
docker exec "$CONTAINER" chown -R www-data:www-data "$DEST.new"
docker exec "$CONTAINER" sh -c "rm -rf '$DEST.old'; if [ -d '$DEST' ]; then mv '$DEST' '$DEST.old'; fi; mv '$DEST.new' '$DEST'; rm -rf '$DEST.old'"

if occ app:list --enabled | grep -q "^  - $APP_ID:"; then
	# A version bump in info.xml needs Nextcloud's upgrade step.
	occ upgrade --no-interaction | tail -1
else
	# ENABLE_GROUPS="admin staff" limits the app to those groups.
	groups=()
	for g in ${ENABLE_GROUPS:-}; do groups+=("--groups=$g"); done
	occ app:enable "${groups[@]}" "$APP_ID"
fi
# Nextcloud may still hold the old app version in its cache when the
# upgrade above runs; it then finds nothing to do, and the next web request
# sees the new version and answers 503 ("update needed") for everyone. So
# check what Nextcloud's status page reports and upgrade until it serves
# again (NC_URL overrides the address; default overwrite.cli.url).
NC_URL=${NC_URL:-$(occ config:system:get overwrite.cli.url)}
needs_upgrade() {
	# What users get: Nextcloud's public status page.
	curl -fsS --max-time 20 "${NC_URL%/}/status.php" | python3 -c 'import sys, json; print("yes" if json.load(sys.stdin).get("needsDbUpgrade") else "no")' 2>/dev/null || echo unknown
}
for attempt in 1 2 3 4 5; do
	[ "$(needs_upgrade)" = "no" ] && break
	echo "Nextcloud still needs the upgrade (try $attempt), running it again" >&2
	occ upgrade --no-interaction | tail -1
	sleep 2
done
if [ "$(needs_upgrade)" != "no" ]; then
	echo "Nextcloud still reports an upgrade is needed: run occ upgrade now." >&2
	exit 1
fi
echo "Installed $APP_ID $(occ app:list --enabled | grep "$APP_ID:" | sed 's/.*: //')"
