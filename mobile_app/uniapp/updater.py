"""In-app update check. The server decides (GET /app/version?code=N); the APK is downloaded through a signed,
short-lived link. Android verifies the APK signature itself: an update only installs over the old app if it was
signed with the same keystore."""
from . import version


def check(api):
    j = api.get("/app/version", code=version.VERSION_CODE)
    return j if j.get("update_available") else None


def download_url(api, info):
    path = info["latest"]["download_path"]
    # Server returns a path relative to the API base, e.g. /app/download/3?exp=..&sig=..
    return api.base_url + path


def open_in_browser(url):
    """Hand the (signed) link to the system browser/download manager; the user then taps the downloaded APK."""
    try:
        from jnius import autoclass  # type: ignore
        Intent = autoclass("android.content.Intent")
        Uri = autoclass("android.net.Uri")
        PythonActivity = autoclass("org.kivy.android.PythonActivity")
        intent = Intent(Intent.ACTION_VIEW, Uri.parse(url))
        PythonActivity.mActivity.startActivity(intent)
    except Exception:
        import webbrowser
        webbrowser.open(url)
