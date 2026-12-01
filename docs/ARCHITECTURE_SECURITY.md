# Architecture & security

```
Android app (Kivy/KivyMD) --HTTPS/JSON--> PHP REST API (cPanel) --PDO--> MySQL
Admin web panel (static JS)  --HTTPS/JSON-->  same API
```
The app never connects to MySQL. All business rules and permission checks run on the server; the app only hides UI.

## Permissions (dynamic, stored in MySQL)
Resolution order: **user override > permission profile > role default**. A module switched OFF disables every action in it. Actions: view, create, edit, delete, approve, publish, export, manage. Super Admin bypasses checks and cannot be modified/deleted through the API. Changing permissions bumps a version; every API response carries `X-Perm-Version`, so apps refresh their menu immediately without re-login or a new APK. The menu itself is **server-driven** (`/me/bootstrap`).

## Authentication
JWT access token (15 min default, HS256 with `APP_KEY`) + rotating refresh token (hash stored). Reuse of an old refresh token revokes that whole login family. Devices are registered; admins can block a device or revoke sessions. Login rate-limit + lockout, forced password change after admin reset.

## Attendance
* **Students - dynamic QR.** The teacher's screen shows a signed token `UMA1.<session>.<jti>.<expiry>.<sig>` that changes every 30 s and is valid ~45 s. The server checks signature, expiry, that the `jti` exists, session open, student enrolled, one scan per student per session, and **one device = one student per session** (blocks sharing a QR with a friend's phone). Optional GPS check per session. Closing a session marks absentees (approved leave = Excused).
* **Teachers - permanent station QR + GPS.** The printed station QR identifies a *place* (`UMST1:<random>`); identity comes from the logged-in teacher. Server computes the Haversine distance to the station (default radius 100 m), requires acceptable GPS accuracy, rejects/flags mock locations, impossible travel, shared devices and out-of-window scans; every attempt (accepted or rejected) is written to `attendance_audit`. Admin can replace a station code; old printouts die instantly.

## Data safety
Uploads: extension allow-list + MIME sniffing + magic bytes + image/zip structure checks, random stored names, stored outside web root, served only through authorised endpoints. CSV export neutralises spreadsheet formulas. Every state-changing admin action goes to `audit_logs`. SQL backups via PDO (no shell access needed).

## Mobile storage
Tokens live in the app's private sandbox (Android Auto Backup is disabled in the APK). Offline cache holds only non-sensitive data (menu, timetable, exam schedule); marks, fees and attendance details are never cached; logout purges the cache.
