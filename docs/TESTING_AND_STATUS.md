# Testing & honest status

## What was actually run
| Area | How | Result |
|---|---|---|
| PHP backend (53 API tests: auth, lockout, JWT, refresh rotation, permissions, CRUD, student QR, teacher QR+GPS, timetable conflicts, results/GPA, fees, uploads, notifications/FCM, APK versions, leaves, exports) | `php tests/run.php` (in-memory **SQLite** through `tests/SchemaConverter.php`) | 53 passed, 0 failed |
| QR encoder | `python3 tests/qr_decode_check.py` (decoded with OpenCV) | pass |
| Mobile logic (API client, token refresh, cache rules, URL rules, haversine) | `python -m unittest mobile_app/tests/test_core.py` | pass |
| Mobile screens | `mobile_app/tests/test_ui_smoke.py`: every screen executed against **stub** Kivy modules + fake API (catches typos/logic errors) | pass |
| Live HTTP stack | PHP built-in server + real `api/index.php` front controller (SQLite): login, refresh, bootstrap, ~25 endpoints used by the app, backup, cron scripts, APK upload → publish → `/app/version` → signed download with matching SHA-256 | pass |
| Admin web panel | headless Chrome (`python3 tests/admin_ui_check.py URL user pass`): login, all 38 menu screens, add department/teacher, temporary-password dialog, permission matrix save, APK upload + publish | pass (Chrome only; one favicon 404 in the dev copy) |

## NOT verified (be aware before go-live)
1. **No APK has been built or installed.** Kivy/KivyMD/Buildozer/Android SDK were unavailable. The GitHub workflow, `buildozer.spec`, ZXing/FileProvider/Firebase glue are written from documentation and untested; expect to fix 1-3 build issues on the first run.
2. **Real MySQL/MariaDB not run.** Tests use SQLite via a converter; the migration SQL, `ON DUPLICATE KEY`, `FOR UPDATE`, ENUM/strict-mode behaviour are unverified. Use a staging database first; the installer reports SQL errors.
3. **KivyMD widget rendering** (layouts, dialogs, text wrapping) has never been seen on a screen; the smoke test cannot judge visuals.
4. **Camera/GPS/FCM on a real phone**, and installing an update APK on a device, are untested (the update check/download logic was verified against a live local server).
5. The web installer (`install/`) was written and syntax-checked but not run against a real MySQL server.
6. No load testing; no penetration test.

## Known limitations
* Android shows the APK update through the browser download (no silent install; sideloading rules apply).
* No iOS build. No Google Play packaging (AAB not configured).
* Mobile permission editor handles roles and profiles; per-user overrides and creating profiles are in the web panel.
* Mobile timetable manager is basic (list, add/remove lecture, publish); use the web panel for bulk work.
* Tokens are stored in the app's private storage, not the Android Keystore.
* Reports in the mobile app are simple lists; exports (CSV/XLSX/PDF) are in the web panel.
* Offline mode is read-only (timetable, schedules, menu); all writes need internet.

## Run the tests yourself
```
php tests/run.php            # backend (needs PHP 8.1+, pdo_sqlite, zip, mbstring, gd)
python3 tests/qr_decode_check.py
cd mobile_app && python3 -m unittest tests.test_core tests.test_ui_smoke
```
