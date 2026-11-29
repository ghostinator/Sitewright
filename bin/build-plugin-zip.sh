#!/bin/sh
# Builds sitewright-agent.zip (folder sitewright-agent/ holding the plugin file) for a GitHub release tagged plugin-vX.Y.Z; WordPress needs exactly this folder name to update the plugin in place.
# Usage: bin/build-plugin-zip.sh [output-dir]   then: gh release create plugin-vX.Y.Z <output-dir>/sitewright-agent.zip --title "Sitewright plugin X.Y.Z"
set -e
cd "$(dirname "$0")/.."; OUT="${1:-.}"; T=$(mktemp -d); mkdir "$T/sitewright-agent"; cp agent/wordpress/sitewright-agent.php "$T/sitewright-agent/"
( cd "$T" && zip -qr sitewright-agent.zip sitewright-agent ); mv "$T/sitewright-agent.zip" "$OUT/sitewright-agent.zip"; rm -rf "$T"; echo "$OUT/sitewright-agent.zip"
