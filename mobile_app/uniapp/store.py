"""Small JSON stores in the app's private storage.
 - KV:    settings + session tokens (private app sandbox; not world readable on Android).
 - Cache: NON-sensitive data only (menu, permissions, timetable, schedules, announcements) for offline viewing.
Marks, fees, attendance details and any password are never cached."""
import json
import os
import tempfile
import threading
import time

SENSITIVE_NEVER_CACHE = ("marks", "fees", "results", "password", "attendance")


class JsonFile:
    def __init__(self, path: str):
        self.path = path
        self._lock = threading.Lock()
        self._data = {}
        try:
            with open(path, "r", encoding="utf-8") as fh:
                self._data = json.load(fh)
        except (OSError, ValueError):
            self._data = {}

    def get(self, key, default=None):
        with self._lock:
            return self._data.get(key, default)

    def set(self, key, value):
        with self._lock:
            self._data[key] = value
            self._flush()

    def delete(self, key):
        with self._lock:
            if key in self._data:
                del self._data[key]
                self._flush()

    def clear(self):
        with self._lock:
            self._data = {}
            self._flush()

    def _flush(self):
        d = os.path.dirname(self.path) or "."
        os.makedirs(d, exist_ok=True)
        fd, tmp = tempfile.mkstemp(dir=d, suffix=".tmp")
        try:
            with os.fdopen(fd, "w", encoding="utf-8") as fh:
                json.dump(self._data, fh)
            os.replace(tmp, self.path)
            try:
                os.chmod(self.path, 0o600)
            except OSError:
                pass
        finally:
            if os.path.exists(tmp):
                os.remove(tmp)


class Cache:
    def __init__(self, store: JsonFile):
        self.store = store

    @staticmethod
    def _check(name: str):
        low = name.lower()
        for bad in SENSITIVE_NEVER_CACHE:
            if bad in low:
                raise ValueError("Refusing to cache sensitive data: " + name)

    def put(self, user_id, name, value):
        self._check(name)
        self.store.set(f"u{user_id}:{name}", {"at": int(time.time()), "v": value})

    def get(self, user_id, name, max_age=None):
        row = self.store.get(f"u{user_id}:{name}")
        if not row:
            return None
        if max_age is not None and time.time() - row["at"] > max_age:
            return None
        return row["v"]

    def age(self, user_id, name):
        row = self.store.get(f"u{user_id}:{name}")
        return None if not row else int(time.time() - row["at"])

    def purge_user(self, user_id):
        prefix = f"u{user_id}:"
        for k in [k for k in list(self.store._data.keys()) if k.startswith(prefix)]:
            self.store.delete(k)
