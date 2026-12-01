#!/usr/bin/env bash
# Creates the ONE signing key for your app. Do this once, keep release.keystore + passwords safe (password manager + offline copy).
# If you lose it you can never ship an update that installs over the old app. NEVER commit it to GitHub.
set -euo pipefail
OUT="${1:-release.keystore}"
ALIAS="${2:-universityapp}"
if [ -f "$OUT" ]; then echo "$OUT already exists - refusing to overwrite."; exit 1; fi
command -v keytool >/dev/null || { echo "keytool not found. Install a JDK (e.g. Temurin 17)."; exit 1; }
keytool -genkeypair -v -keystore "$OUT" -alias "$ALIAS" -keyalg RSA -keysize 4096 -validity 36500
echo
echo "Created $OUT (alias: $ALIAS)."
echo "Base64 for the GitHub secret KEYSTORE_BASE64 (single line):"
base64 -w0 "$OUT" 2>/dev/null || base64 "$OUT" | tr -d '\n'
echo
echo "Add these 4 repository secrets: KEYSTORE_BASE64, KEYSTORE_PASSWORD, KEY_ALIAS ($ALIAS), KEY_PASSWORD"
