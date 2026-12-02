#!/usr/bin/env bash
# Pre-download source tarballs that python-for-android fetches from flaky servers
# (savannah.gnu.org often answers 502/504). Tries several mirrors; p4a then finds the
# cached file + marker and skips its own download.
# usage: bash build/prefetch_sources.sh <mobile_app dir>
set -uo pipefail
APP="${1:?usage: prefetch_sources.sh <mobile_app dir>}"
D="$APP/.buildozer/android/platform/build-arm64-v8a/packages/freetype"
F="freetype-2.10.1.tar.gz"
mkdir -p "$D"
MIRRORS=(
  "https://download.savannah.gnu.org/releases/freetype/$F"
  "https://download.savannah.nongnu.org/releases/freetype/$F"
  "https://sourceforge.net/projects/freetype/files/freetype2/2.10.1/$F/download"
  "https://mirrors.sarata.com/non-gnu/freetype/$F"
  "https://ftp.nluug.nl/pub/graphics/freetype/$F"
  "https://mirror.freedif.org/freetype/$F"
)
for round in 1 2 3 4; do
  for u in "${MIRRORS[@]}"; do
    echo "fetch freetype (round $round): $u"
    if curl -fsSL --connect-timeout 20 --max-time 180 -o "$D/$F.part" "$u" \
       && tar -tzf "$D/$F.part" >/dev/null 2>&1; then
      mv "$D/$F.part" "$D/$F"; touch "$D/.mark-$F"
      echo "freetype cached from $u"; exit 0
    fi
    rm -f "$D/$F.part"
  done
  sleep 20
done
echo "WARNING: no mirror worked; p4a will try on its own"; exit 0
