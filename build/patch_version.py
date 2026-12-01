"""Usage: python build/patch_version.py 1.2.0 12 [https://your-domain.com/api]
Writes version into mobile_app/uniapp/version.py + buildozer.spec and (optionally) the default server URL into assets/server.json."""
import json
import os
import re
import sys

root = os.path.join(os.path.dirname(os.path.dirname(os.path.abspath(__file__))), "mobile_app")
name, code = sys.argv[1], int(sys.argv[2])
if not re.fullmatch(r"\d+\.\d+\.\d+", name) or code < 1:
    sys.exit("version must look like 1.2.3 and code must be a positive integer")
open(os.path.join(root, "uniapp", "version.py"), "w").write('VERSION_NAME = "%s"\nVERSION_CODE = %d\n' % (name, code))
spec = os.path.join(root, "buildozer.spec")
s = open(spec).read()
s = re.sub(r"(?m)^version = .*$", "version = " + name, s)
s = re.sub(r"(?m)^android\.numeric_version = .*$", "android.numeric_version = %d" % code, s)
open(spec, "w").write(s)
if len(sys.argv) > 3 and sys.argv[3]:
    url = sys.argv[3].rstrip("/")
    if not url.startswith("https://"):
        sys.exit("server URL must start with https://")
    json.dump({"server_url": url}, open(os.path.join(root, "assets", "server.json"), "w"))
print("version", name, code)
