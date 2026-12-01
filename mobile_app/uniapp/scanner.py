"""QR scanning through ZXing (zxing-android-embedded) via pyjnius. On desktop a paste dialog is used (development only)."""
import os

REQUEST_CODE = 49374  # IntentIntegrator.REQUEST_CODE


def is_android():
    return "ANDROID_ARGUMENT" in os.environ


def request_permissions(perms, callback=None):
    if not is_android():
        if callback:
            callback([True] * len(perms))
        return
    from android.permissions import request_permissions as rp, Permission  # type: ignore
    mapping = {"camera": Permission.CAMERA, "location": [Permission.ACCESS_FINE_LOCATION, Permission.ACCESS_COARSE_LOCATION]}
    flat = []
    for p in perms:
        v = mapping[p]
        flat.extend(v if isinstance(v, list) else [v])
    rp(flat, (lambda p, g: callback(g)) if callback else None)


def has_permission(name):
    if not is_android():
        return True
    from android.permissions import check_permission, Permission  # type: ignore
    return bool(check_permission({"camera": Permission.CAMERA, "location": Permission.ACCESS_FINE_LOCATION}[name]))


class Scanner:
    def __init__(self):
        self._cb = None
        self._bound = False

    def scan(self, callback, prompt="Point the camera at the QR code"):
        """callback(text_or_None). Runs on the Kivy main thread."""
        self._cb = callback
        if not is_android():
            callback(None)
            return False
        from android import activity  # type: ignore
        from jnius import autoclass  # type: ignore
        if not self._bound:
            activity.bind(on_activity_result=self._on_result)
            self._bound = True
        PythonActivity = autoclass("org.kivy.android.PythonActivity")
        IntentIntegrator = autoclass("com.google.zxing.integration.android.IntentIntegrator")
        ii = IntentIntegrator(PythonActivity.mActivity)
        ii.setDesiredBarcodeFormats(IntentIntegrator.QR_CODE)
        ii.setPrompt(prompt)
        ii.setBeepEnabled(False)
        ii.setOrientationLocked(False)
        ii.setBarcodeImageEnabled(False)
        ii.initiateScan()
        return True

    def _on_result(self, request_code, result_code, intent):
        if request_code != REQUEST_CODE:
            return
        text = None
        try:
            from jnius import autoclass  # type: ignore
            IntentIntegrator = autoclass("com.google.zxing.integration.android.IntentIntegrator")
            res = IntentIntegrator.parseActivityResult(request_code, result_code, intent)
            if res is not None:
                text = res.getContents()
        except Exception:
            text = None
        from kivy.clock import Clock
        cb = self._cb
        self._cb = None
        if cb:
            Clock.schedule_once(lambda dt: cb(text), 0)


scanner = Scanner()
