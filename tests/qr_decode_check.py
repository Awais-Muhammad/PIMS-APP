"""Verifies the pure-PHP QR encoder by decoding its output with OpenCV. Skips if cv2 is not installed.
Run:  python3 tests/qr_decode_check.py"""
import json
import subprocess
import sys

try:
    import cv2
    import numpy as np
except ImportError:
    print("SKIP: opencv-python / numpy not installed")
    sys.exit(0)

here = __file__.rsplit("/", 1)[0] if "/" in __file__ else "."
data = json.loads(subprocess.check_output(["php", here + "/qr_dump.php"]))
det = cv2.QRCodeDetector()
bad = 0
for item in data:
    m = item["matrix"]
    n = len(m)
    scale, quiet = 8, 4
    img = np.full(((n + 2 * quiet) * scale,) * 2, 255, dtype=np.uint8)
    for y in range(n):
        for x in range(n):
            if m[y][x]:
                img[(y + quiet) * scale:(y + quiet + 1) * scale, (x + quiet) * scale:(x + quiet + 1) * scale] = 0
    text, pts, _ = det.detectAndDecode(img)
    ok = text == item["text"]
    print("OK  " if ok else "FAIL", item["text"][:40])
    bad += 0 if ok else 1
sys.exit(1 if bad else 0)
