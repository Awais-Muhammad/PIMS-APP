"""Optional: turns google-services.json (Firebase console > Project settings > Your apps > Android) into the Android string
resources Firebase reads at runtime, because python-for-android does not run the google-services Gradle plugin.
Usage:  python build/make_firebase_resources.py path/to/google-services.json
Package name registered in Firebase MUST equal package.domain + '.' + package.name from buildozer.spec (org.university.universityapp)."""
import json
import os
import sys
from xml.sax.saxutils import escape

if len(sys.argv) < 2:
    print(__doc__)
    sys.exit(1)
src = sys.argv[1]
j = json.load(open(src, encoding="utf-8"))
pi = j["project_info"]
client = next(c for c in j["client"] if c["client_info"]["android_client_info"]["package_name"] == "org.university.universityapp")
vals = {
    "google_app_id": client["client_info"]["mobilesdk_app_id"],
    "gcm_defaultSenderId": pi["project_number"],
    "project_id": pi["project_id"],
    "google_api_key": client["api_key"][0]["current_key"],
    "google_storage_bucket": pi.get("storage_bucket", ""),
    "default_web_client_id": "",
}
out = os.path.join(os.path.dirname(os.path.dirname(os.path.abspath(__file__))), "mobile_app", "android_extra", "res", "values", "firebase.xml")
os.makedirs(os.path.dirname(out), exist_ok=True)
with open(out, "w", encoding="utf-8") as fh:
    fh.write('<?xml version="1.0" encoding="utf-8"?>\n<resources>\n')
    for k, v in vals.items():
        fh.write('    <string name="%s" translatable="false">%s</string>\n' % (k, escape(v)))
    fh.write("</resources>\n")
print("wrote", out)
