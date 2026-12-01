import os
import uuid

from . import version


def device_id(store):
    did = store.get("device_id")
    if did:
        return did
    did = None
    if "ANDROID_ARGUMENT" in os.environ:
        try:
            from jnius import autoclass  # type: ignore
            Secure = autoclass("android.provider.Settings$Secure")
            PythonActivity = autoclass("org.kivy.android.PythonActivity")
            aid = Secure.getString(PythonActivity.mActivity.getContentResolver(), "android_id")
            if aid:
                did = "and-" + str(aid)
        except Exception:
            did = None
    did = did or "dev-" + uuid.uuid4().hex
    store.set("device_id", did)
    return did


def device_info(store):
    name = "Device"
    platform = "desktop"
    if "ANDROID_ARGUMENT" in os.environ:
        platform = "android"
        try:
            from jnius import autoclass  # type: ignore
            Build = autoclass("android.os.Build")
            name = f"{Build.MANUFACTURER} {Build.MODEL}"
        except Exception:
            pass
    return {"id": device_id(store), "name": name, "platform": platform, "app_version": version.VERSION_NAME}
