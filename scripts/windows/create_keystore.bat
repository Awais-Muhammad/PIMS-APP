@echo off
REM Creates your signing key (run ONCE). Requires Java JDK (keytool) in PATH: https://adoptium.net
setlocal
if exist release.keystore (echo release.keystore already exists - refusing to overwrite. & exit /b 1)
where keytool >nul 2>nul || (echo keytool not found. Install JDK 17 from https://adoptium.net & exit /b 1)
keytool -genkeypair -v -keystore release.keystore -alias universityapp -keyalg RSA -keysize 4096 -validity 36500
if errorlevel 1 exit /b 1
echo.
echo Creating base64 text for GitHub secret KEYSTORE_BASE64 -> keystore_base64.txt (DO NOT SHARE OR COMMIT)
powershell -NoProfile -Command "[Convert]::ToBase64String([IO.File]::ReadAllBytes('release.keystore')) | Out-File -Encoding ascii -NoNewline keystore_base64.txt"
echo Done. Add GitHub secrets: KEYSTORE_BASE64 (contents of keystore_base64.txt), KEYSTORE_PASSWORD, KEY_ALIAS=universityapp, KEY_PASSWORD
echo Keep release.keystore in a safe place and delete keystore_base64.txt afterwards.
endlocal
