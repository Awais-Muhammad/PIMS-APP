# University / College Management System

One Android app (Kivy/KivyMD) + PHP REST API + MySQL, built for **cPanel hosting** (no Python on the server). Roles: Super Admin, Coordinator, Teacher, Student. Distribute the signed APK privately (WhatsApp etc.); the app checks your server for updates.

```
server/public_html/   api/ (REST front controller)  admin/ (web panel)  install/ (one-time web installer)  download/ (APK landing page)
server/uni_private/   src/ (PHP code)  database/migrations  bin/ + cron/  storage/ (uploads, backups, APKs, logs)  .env.example
mobile_app/           main.py  uniapp/ (app code)  buildozer.spec  assets/  android_extra/
build/                make_assets.py  patch_version.py  make_firebase_resources.py
scripts/              create_keystore.*  build_apk_local.sh  package_server.py  windows/*.bat
.github/workflows/    build-apk.yml   (tests + signed APK build)
tests/                backend test suites (php tests/run.php)
docs/                 DEPLOY_CPANEL.md  APK_BUILD.md  GITHUB_QUICKSTART_UR.md  USER_GUIDE.md  ARCHITECTURE_SECURITY.md  TESTING_AND_STATUS.md  API_ENDPOINTS.md
```

## Quick start
1. **Server:** `docs/DEPLOY_CPANEL.md` (upload two zips from `python scripts/package_server.py`, create MySQL DB, open `/install/`, add cron jobs).
2. **APK:** `docs/APK_BUILD.md` (or Roman Urdu: `docs/GITHUB_QUICKSTART_UR.md`) - GitHub Actions builds and signs it.
3. **Use:** `docs/USER_GUIDE.md`.

## Features
Dynamic permissions in MySQL (module ON/OFF + view/create/edit/delete/approve/publish/export/manage, role → profile → user) · student dynamic-QR attendance (anti-replay, one-device-one-student, late/absent/excused) · teacher permanent-station QR + GPS geofence attendance with spoofing flags and audit · timetable builder with conflict detection, publish and cancel/reschedule · exams, marks, grading scale, GPA/CGPA, result PDF · fees with discounts, scholarships, fines, partial payments, voucher PDF · assignments, notes, secure uploads · leave workflow · FCM + in-app notifications · APK version management with in-app update check and signed downloads · audit log, backups, CSV/XLSX/PDF exports · offline cache of non-sensitive data.

**Read `docs/TESTING_AND_STATUS.md` before go-live: the PHP API is test-covered on SQLite, but the APK build, MySQL run and on-device behaviour have not been exercised yet.**

No credentials, keys or sample data are included. The first Super Admin is created by you during installation. Signing keys never belong in the repository (`.gitignore` protects them).
