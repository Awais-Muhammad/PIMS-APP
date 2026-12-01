"""Location + helpers. Pure functions (haversine) are unit-tested; the Android part uses pyjnius LocationManager."""
import math
import os
import threading
import time


def haversine_m(lat1, lng1, lat2, lng2):
    r = 6371000.0
    p1, p2 = math.radians(lat1), math.radians(lat2)
    dp, dl = p2 - p1, math.radians(lng2 - lng1)
    a = math.sin(dp / 2) ** 2 + math.cos(p1) * math.cos(p2) * math.sin(dl / 2) ** 2
    return 2 * r * math.asin(math.sqrt(a))


def is_android():
    return "ANDROID_ARGUMENT" in os.environ or "ANDROID_ROOT" in os.environ and os.path.exists("/system/build.prop")


def get_fix(timeout=15, want_accuracy=30.0):
    """Blocking call (run in a worker thread). Returns dict(lat,lng,accuracy,mock). Raises RuntimeError with a user message."""
    fake = os.environ.get("UNI_FAKE_GPS")  # desktop development only
    if fake and not is_android():
        lat, lng = [float(x) for x in fake.split(",")]
        return {"lat": lat, "lng": lng, "accuracy": 5.0, "mock": False}
    if not is_android():
        raise RuntimeError("GPS is available on the Android app only.")
    from jnius import autoclass, PythonJavaClass, java_method  # type: ignore
    PythonActivity = autoclass("org.kivy.android.PythonActivity")
    Context = autoclass("android.content.Context")
    Looper = autoclass("android.os.Looper")
    activity = PythonActivity.mActivity
    lm = activity.getSystemService(Context.LOCATION_SERVICE)
    if not lm.isProviderEnabled("gps") and not lm.isProviderEnabled("network"):
        raise RuntimeError("Turn on Location (GPS) in your phone settings.")
    best = {}
    done = threading.Event()

    class Listener(PythonJavaClass):
        __javainterfaces__ = ["android/location/LocationListener"]
        __javacontext__ = "app"

        @java_method("(Landroid/location/Location;)V")
        def onLocationChanged(self, loc):
            mock = False
            try:
                mock = bool(loc.isMock()) if hasattr(loc, "isMock") else bool(loc.isFromMockProvider())
            except Exception:
                try:
                    mock = bool(loc.isFromMockProvider())
                except Exception:
                    mock = False
            acc = float(loc.getAccuracy()) if loc.hasAccuracy() else 9999.0
            if not best or acc < best["accuracy"]:
                best.update({"lat": loc.getLatitude(), "lng": loc.getLongitude(), "accuracy": acc, "mock": mock})
            if acc <= want_accuracy:
                done.set()

        @java_method("(Ljava/lang/String;)V")
        def onProviderEnabled(self, p):
            pass

        @java_method("(Ljava/lang/String;)V")
        def onProviderDisabled(self, p):
            pass

        @java_method("(Ljava/lang/String;ILandroid/os/Bundle;)V")
        def onStatusChanged(self, p, s, b):
            pass

    listener = Listener()
    for prov in ("gps", "network"):
        if lm.isProviderEnabled(prov):
            lm.requestLocationUpdates(prov, 0, 0.0, listener, Looper.getMainLooper())
    done.wait(timeout)
    lm.removeUpdates(listener)
    if not best:
        last = lm.getLastKnownLocation("gps") or lm.getLastKnownLocation("network")
        if last is not None and time.time() * 1000 - last.getTime() < 120000:
            best.update({"lat": last.getLatitude(), "lng": last.getLongitude(), "accuracy": float(last.getAccuracy()), "mock": False})
    if not best:
        raise RuntimeError("Could not get your location. Go outside / near a window and try again.")
    return best
