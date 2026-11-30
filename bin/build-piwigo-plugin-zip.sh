#!/bin/sh
# Builds sitewright-piwigo-plugin.zip (folder sitewright/ holding the plugin) for a GitHub release tagged piwigo-plugin-vX.Y.Z; Piwigo needs the folder name to be the plugin id.
# Usage: bin/build-piwigo-plugin-zip.sh [output-dir]   then: gh release create piwigo-plugin-vX.Y.Z <output-dir>/sitewright-piwigo-plugin.zip --title "Sitewright plugin for Piwigo X.Y.Z"
set -e
cd "$(dirname "$0")/.."; OUT="${1:-.}"; T=$(mktemp -d); cp -R agent/piwigo/sitewright "$T/sitewright"
( cd "$T" && zip -qr sitewright-piwigo-plugin.zip sitewright ); mv "$T/sitewright-piwigo-plugin.zip" "$OUT/sitewright-piwigo-plugin.zip"; rm -rf "$T"; echo "$OUT/sitewright-piwigo-plugin.zip"
