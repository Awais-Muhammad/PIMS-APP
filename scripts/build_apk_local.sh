#!/usr/bin/env bash
# Local APK build on Ubuntu / WSL2.   ./scripts/build_apk_local.sh debug [NAME CODE SERVER_URL]
#                                      ./scripts/build_apk_local.sh release NAME CODE SERVER_URL   (needs KEYSTORE_PATH, KEYSTORE_PASSWORD, KEY_ALIAS, KEY_PASSWORD in env)
set -euo pipefail
cd "$(dirname "$0")/.."
TYPE="${1:-debug}"; NAME="${2:-1.0.0}"; CODE="${3:-1}"; URL="${4:-}"
if ! command -v buildozer >/dev/null; then
  sudo apt-get update && sudo apt-get install -y --no-install-recommends git zip unzip openjdk-17-jdk python3-pip python3-venv autoconf automake libtool pkg-config zlib1g-dev libncurses5-dev libncursesw5-dev libtinfo5 cmake libffi-dev libssl-dev ccache
  python3 -m venv .buildenv && . .buildenv/bin/activate && pip install --upgrade pip "cython<3" "buildozer==1.5.0" pillow
else . .buildenv/bin/activate 2>/dev/null || true; fi
python3 build/make_assets.py
python3 build/patch_version.py "$NAME" "$CODE" "$URL"
cd mobile_app
if [ "$TYPE" = "release" ]; then
  : "${KEYSTORE_PATH:?set KEYSTORE_PATH}" "${KEYSTORE_PASSWORD:?}" "${KEY_ALIAS:?}" "${KEY_PASSWORD:?}"
  export P4A_RELEASE_KEYSTORE="$KEYSTORE_PATH" P4A_RELEASE_KEYSTORE_PASSWD="$KEYSTORE_PASSWORD" P4A_RELEASE_KEYALIAS="$KEY_ALIAS" P4A_RELEASE_KEYALIAS_PASSWD="$KEY_PASSWORD"
  buildozer -v android release
else
  buildozer -v android debug
fi
ls -la bin/*.apk
sha256sum bin/*.apk
