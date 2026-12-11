#!/bin/sh
# Baut die beiden ZIP-Dateien zum Hochladen in WordPress:
#   onebet-plugin.zip  (Plugins > Installieren > Plugin hochladen)
#   onebet-theme.zip   (Design > Themes > Hinzufügen > Theme hochladen)
set -e
cd "$(dirname "$0")"
cp index.html wordpress/onebet/app.html
mkdir -p dist
rm -f dist/onebet-plugin.zip dist/onebet-theme.zip
(cd wordpress && zip -qr ../dist/onebet-plugin.zip onebet && zip -qr ../dist/onebet-theme.zip onebet-theme)
echo "Fertig: dist/onebet-plugin.zip und dist/onebet-theme.zip"
