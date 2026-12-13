#!/bin/sh
# Builds BetterViaBedrock.jar (ViaProxy plugin) into resources/java-bridge/.
# Usage: tools/java-bridge-plugin/build.sh /path/to/ViaProxy.jar
set -e
VIAPROXY="$1"
[ -f "$VIAPROXY" ] || { echo "usage: $0 /path/to/ViaProxy.jar"; exit 1; }
DIR=$(cd "$(dirname "$0")" && pwd)
OUT=$(mktemp -d)
javac --release 17 -nowarn -cp "$VIAPROXY" -d "$OUT" $(find "$DIR/src/main/java" -name '*.java')
cp -r "$DIR/src/main/resources/." "$OUT/"
(cd "$OUT" && jar --create --file "$DIR/../../resources/java-bridge/BetterViaBedrock.jar" .)
rm -rf "$OUT"
echo "built resources/java-bridge/BetterViaBedrock.jar"
