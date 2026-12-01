#!/usr/bin/env bash
# Clone python-for-android at the pinned tag and add the FileProvider to its manifest template.
# usage: bash build/prepare_p4a.sh <destination-dir>
set -euo pipefail
DEST="${1:?usage: prepare_p4a.sh <destination-dir>}"
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
rm -rf "$DEST"
git clone --depth 1 --branch v2024.01.21 https://github.com/kivy/python-for-android "$DEST"
python3 "$ROOT/build/patch_p4a_manifest.py" \
  "$DEST/pythonforandroid/bootstraps/sdl2/build/templates/AndroidManifest.tmpl.xml" \
  "$ROOT/mobile_app/android_extra/provider.xml"
