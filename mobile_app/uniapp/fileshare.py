"""Download a server file into the app's private folder and open it with the system viewer (FileProvider on Android)."""
import mimetypes
import os
import re

from kivy.app import App


def downloads_dir():
    d = os.path.join(App.get_running_app().user_data_dir, "downloads")
    os.makedirs(d, exist_ok=True)
    return d


def safe_name(name):
    return re.sub(r"[^A-Za-z0-9._-]+", "_", name or "file")[:80] or "file"


def open_file(path):
    """Returns True if a viewer was launched."""
    if "ANDROID_ARGUMENT" not in os.environ:
        try:
            import webbrowser
            webbrowser.open("file://" + path)
            return True
        except Exception:
            return False
    try:
        from jnius import autoclass, cast  # type: ignore
        PythonActivity = autoclass("org.kivy.android.PythonActivity")
        Intent = autoclass("android.content.Intent")
        File = autoclass("java.io.File")
        FileProvider = autoclass("androidx.core.content.FileProvider")
        activity = PythonActivity.mActivity
        uri = FileProvider.getUriForFile(activity, activity.getPackageName() + ".fileprovider", File(path))
        mime = mimetypes.guess_type(path)[0] or "*/*"
        intent = Intent(Intent.ACTION_VIEW)
        intent.setDataAndType(uri, mime)
        intent.addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION)
        activity.startActivity(Intent.createChooser(intent, "Open with"))
        return True
    except Exception:
        return False


def pick_file(callback):
    """Let the user choose a file (callback(path|None))."""
    try:
        from plyer import filechooser  # type: ignore
        filechooser.open_file(on_selection=lambda sel: callback(sel[0] if sel else None))
    except Exception:
        callback(None)
