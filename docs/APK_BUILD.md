# Building the APK with GitHub Actions (no Android tools needed on your PC)

GitHub builds the APK for you on its servers (free for private repos within the monthly minutes; a build takes about 25-45 minutes).

> **Status:** the workflow and `buildozer.spec` are written but **have not been run yet** (the authoring environment had no network/Android SDK). The first run may need small fixes - if it fails, open the failed run, copy the red error lines and send them to me.

## One-time setup (about 20 minutes)

### 1. Put the project on GitHub
1. Create a **private** repository on github.com (e.g. `university-app`).
2. Upload this whole project folder (GitHub website → *Add file → Upload files*, or `git push`). Make sure `.github/workflows/build-apk.yml` is included (hidden folder!).
3. `.gitignore` already keeps `.env`, keystores and Firebase keys out of Git. **Never upload those.**

### 2. Create your signing key (once, keep it forever)
Every update must be signed with the **same** key, otherwise Android refuses to install it over the old app.

- Windows: install JDK 17 (https://adoptium.net), then double-click `scripts\windows\create_keystore.bat` (answer the questions, choose strong passwords).
- Linux/WSL/Mac: `./scripts/create_keystore.sh`

You get `release.keystore` (+ `keystore_base64.txt` on Windows). **Back up `release.keystore` and the passwords in two safe places. Never put them in the repo or share them on WhatsApp.**

### 3. Add GitHub secrets
Repository → *Settings → Secrets and variables → Actions → New repository secret*:

| Secret | Value |
|---|---|
| `KEYSTORE_BASE64` | contents of `keystore_base64.txt` (one long line) |
| `KEYSTORE_PASSWORD` | the keystore password |
| `KEY_ALIAS` | `universityapp` (or what you typed) |
| `KEY_PASSWORD` | the key password |
| `SERVER_URL` | `https://YOUR-DOMAIN/api` (your cPanel site; **https only**) |
| `GOOGLE_SERVICES_JSON` | *(optional)* full text of Firebase `google-services.json` for push notifications |

If `SERVER_URL` is empty users must type the server address on the login screen (gear icon) - it is never hard-coded.

## Every release
1. GitHub → *Actions → Build Android APK → Run workflow*.
2. Enter **Version name** (`1.0.0`) and **Version code** (`1`, then `2`, `3` ... **must increase every time**), build type **release**.
3. Wait for the green tick → open the run → download the artifact `UniversityApp-<version>-release` → inside: the `.apk`, `SHA256SUMS.txt`, `signing-info.txt`.
4. Test it on a phone (install, log in, scan a QR).
5. Log in to the admin web panel → *APK Versions → Upload new APK* (same version name/code) → *Publish*. Users now see **Update available** in the app. Or just share the APK on WhatsApp.

Tag builds: pushing a git tag like `v1.0.1` builds automatically and attaches the APK to a GitHub Release (version code = run number).

`debug` build type produces a test APK signed with a throw-away debug key. Do not distribute it: it cannot be updated by your release APKs.

## Firebase push notifications (optional)
1. console.firebase.google.com → create project → *Add Android app* with package name **`org.university.universityapp`** → download `google-services.json`.
2. Save its text as the `GOOGLE_SERVICES_JSON` secret.
3. Project settings → *Service accounts* → *Generate new private key* → upload that JSON to the server as `uni_private/storage/fcm-service-account.json` and set `FCM_SERVICE_ACCOUNT=storage/fcm-service-account.json` in `.env`.
4. Add the cron job `minutely.php` (see DEPLOY_CPANEL.md). Without Firebase the app still works; notifications appear in the in-app list.

## Building locally instead (optional)
Windows: install WSL2 (`wsl --install -d Ubuntu`), then `scripts\windows\build_apk_wsl.bat debug` (first run downloads ~10 GB, 30-60 min).

## Common problems
| Symptom | Fix |
|---|---|
| "App not installed" over an old version | Different signing key or lower version code. Use the same keystore and a higher code. |
| Workflow: `KEYSTORE_BASE64 is missing` | Add the 4 secrets (step 3). |
| Build fails on a requirement (kivymd/pillow/...) | Send me the red log lines; the requirement list is in `mobile_app/buildozer.spec`. |
| Camera/GPS permission denied | Android Settings → Apps → University → Permissions. |
| Login says cannot reach server | Wrong `SERVER_URL`, no HTTPS, or API not installed. Open `https://YOUR-DOMAIN/api/app/version` in a browser: you must see JSON. |
