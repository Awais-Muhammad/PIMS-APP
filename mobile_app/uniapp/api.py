"""REST client. The app NEVER talks to MySQL - only to the HTTPS PHP API. Handles JWT refresh transparently."""
import threading

import requests


class ApiError(Exception):
    def __init__(self, status, code, message, details=None):
        super().__init__(message)
        self.status = status
        self.code = code
        self.message = message
        self.details = details or {}

    @property
    def is_network(self):
        return self.status == 0

    def fields_text(self):
        f = (self.details or {}).get("fields")
        if isinstance(f, dict) and f:
            return "; ".join(f"{k}: {v}" for k, v in f.items())
        return ""


class Api:
    TIMEOUT = (8, 30)

    def __init__(self, base_url, store, device_info=None):
        self.base_url = base_url.rstrip("/")
        self.store = store
        self.device = device_info or {}
        self.access = None
        self.perm_version = None
        self.on_perm_version = None   # callback(version) when the server says permissions changed
        self.on_session_expired = None
        self._refresh_lock = threading.Lock()
        self.session = requests.Session()
        self.session.headers["User-Agent"] = "UniApp/" + str(self.device.get("app_version", "?"))

    # --- plumbing ---
    def _url(self, path):
        return self.base_url + path

    def _headers(self):
        h = {"Accept": "application/json"}
        if self.access:
            h["Authorization"] = "Bearer " + self.access
        return h

    def _send(self, method, path, **kw):
        try:
            return self.session.request(method, self._url(path), headers=self._headers(), timeout=self.TIMEOUT, **kw)
        except requests.exceptions.SSLError:
            raise ApiError(0, "ssl", "Secure connection failed. Check the server address and certificate.")
        except requests.exceptions.RequestException:
            raise ApiError(0, "network", "Cannot reach the server. Check your internet connection.")

    def request(self, method, path, params=None, json_body=None, files=None, data=None, raw=False, retry=True):
        kw = {}
        if params:
            kw["params"] = {k: v for k, v in params.items() if v is not None and v != ""}
        if json_body is not None:
            kw["json"] = json_body
        if files is not None:
            kw["files"] = files
            kw["data"] = data or {}
        r = self._send(method, path, **kw)
        if r.status_code == 401 and retry and self.store.get("refresh_token") and path != "/auth/refresh":
            if self._refresh():
                return self.request(method, path, params, json_body, files, data, raw, retry=False)
            if self.on_session_expired:
                self.on_session_expired()
        ver = r.headers.get("X-Perm-Version")
        if ver and ver != self.perm_version:
            self.perm_version = ver
            if self.on_perm_version:
                self.on_perm_version(ver)
        if r.status_code >= 400:
            try:
                j = r.json().get("error", {})
            except ValueError:
                j = {}
            raise ApiError(r.status_code, j.get("code", "http_" + str(r.status_code)), j.get("message") or "Request failed (%d)" % r.status_code, j.get("details"))
        if raw:
            return r
        if not r.content:
            return {}
        try:
            return r.json()
        except ValueError:
            raise ApiError(r.status_code, "bad_response", "Unexpected server response")

    def _refresh(self):
        with self._refresh_lock:
            rt = self.store.get("refresh_token")
            if not rt:
                return False
            try:
                r = self._send("POST", "/auth/refresh", json={"refresh_token": rt})
            except ApiError:
                return False
            if r.status_code != 200:
                if r.status_code in (401, 403):
                    self.store.delete("refresh_token")
                return False
            j = r.json()
            self.access = j["access_token"]
            self.store.set("refresh_token", j["refresh_token"])
            return True

    # --- verbs ---
    def get(self, path, **params):
        return self.request("GET", path, params=params)

    def post(self, path, body=None):
        return self.request("POST", path, json_body=body if body is not None else {})

    def put(self, path, body=None):
        return self.request("PUT", path, json_body=body if body is not None else {})

    def delete(self, path):
        return self.request("DELETE", path)

    def upload(self, path, file_path, field="file", data=None):
        with open(file_path, "rb") as fh:
            return self.request("POST", path, files={field: (file_path.replace("\\", "/").split("/")[-1], fh)}, data=data)

    def download(self, path, dest_path, **params):
        r = self.request("GET", path, params=params, raw=True)
        with open(dest_path, "wb") as fh:
            fh.write(r.content)
        return dest_path

    # --- auth ---
    def login(self, username, password):
        r = self._send("POST", "/auth/login", json={"username": username, "password": password, "device": self.device})
        if r.status_code >= 400:
            try:
                j = r.json().get("error", {})
            except ValueError:
                j = {}
            raise ApiError(r.status_code, j.get("code", "login_failed"), j.get("message", "Login failed"), j.get("details"))
        j = r.json()
        self.access = j["access_token"]
        self.store.set("refresh_token", j["refresh_token"])
        return j

    def restore(self):
        """Use the stored refresh token to get an access token (app start)."""
        return self._refresh()

    def logout(self):
        rt = self.store.get("refresh_token")
        try:
            if rt and self.access:
                self._send("POST", "/auth/logout", json={"refresh_token": rt})
        except ApiError:
            pass
        self.access = None
        self.store.delete("refresh_token")
