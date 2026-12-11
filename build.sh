#!/bin/sh
# Baut die beiden ZIP-Dateien zum Hochladen in WordPress:
#   onebet-plugin.zip  (Plugins > Installieren > Plugin hochladen)
#   onebet-theme.zip   (Design > Themes > Hinzufügen > Theme hochladen)
#   onebet-import.zip  (Plugins > Installieren > Plugin hochladen, optional)
set -e
cd "$(dirname "$0")"
cp index.html wordpress/onebet/app.html
mkdir -p dist
rm -f dist/onebet-plugin.zip dist/onebet-theme.zip dist/onebet-import.zip
(cd wordpress && zip -qr ../dist/onebet-plugin.zip onebet && zip -qr ../dist/onebet-theme.zip onebet-theme && zip -qr ../dist/onebet-import.zip onebet-import)
echo "Fertig: dist/onebet-plugin.zip, dist/onebet-theme.zip und dist/onebet-import.zip"
