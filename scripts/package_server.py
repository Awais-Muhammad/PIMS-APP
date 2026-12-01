"""Creates two zips for cPanel File Manager upload:  dist/public_html.zip  and  dist/uni_private.zip  (no tests, no secrets).
Usage: python scripts/package_server.py"""
import os
import zipfile

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
DIST = os.path.join(ROOT, "dist")
os.makedirs(DIST, exist_ok=True)
SKIP_NAMES = {".env", ".DS_Store"}


def pack(src, out, skip_prefixes=(), empty_dirs=()):
    with zipfile.ZipFile(out, "w", zipfile.ZIP_DEFLATED) as z:
        for d in empty_dirs:
            z.writestr(d.rstrip('/') + '/', '')
        for base, dirs, files in os.walk(src):
            rel_base = os.path.relpath(base, src)
            if any(rel_base.replace("\\", "/").startswith(p) for p in skip_prefixes):
                continue
            for f in files:
                if f in SKIP_NAMES or f.endswith((".gz", ".log", ".apk", ".key", ".keystore", ".pem")):
                    continue
                z.write(os.path.join(base, f), os.path.normpath(os.path.join(rel_base, f)))
    print("wrote", out)


pack(os.path.join(ROOT, "server", "public_html"), os.path.join(DIST, "public_html.zip"))
pack(os.path.join(ROOT, "server", "uni_private"), os.path.join(DIST, "uni_private.zip"), skip_prefixes=("storage/backups", "storage/uploads", "storage/apk", "storage/cache", "storage/logs"),
     empty_dirs=("storage/backups", "storage/uploads", "storage/apk", "storage/cache", "storage/logs"))
