import json
import os
import sys
import tempfile
import threading
import unittest
from http.server import BaseHTTPRequestHandler, HTTPServer

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
os.environ["UNI_ALLOW_HTTP"] = "1"
from uniapp import config, geo, perms, store  # noqa: E402
from uniapp.api import Api, ApiError  # noqa: E402


class Handler(BaseHTTPRequestHandler):
    log = []
    expired_once = True

    def log_message(self, *a):
        pass

    def _send(self, code, obj, headers=None):
        b = json.dumps(obj).encode()
        self.send_response(code)
        self.send_header("Content-Type", "application/json")
        for k, v in (headers or {}).items():
            self.send_header(k, v)
        self.send_header("Content-Length", str(len(b)))
        self.end_headers()
        self.wfile.write(b)

    def do_POST(self):
        n = int(self.headers.get("Content-Length", 0))
        body = json.loads(self.rfile.read(n) or b"{}")
        Handler.log.append(("POST", self.path, body))
        if self.path == "/api/auth/login":
            if body["password"] != "good":
                return self._send(401, {"error": {"code": "invalid_credentials", "message": "Wrong"}})
            return self._send(200, {"access_token": "A1", "refresh_token": "R1", "user": {"id": 1, "role": "student"}})
        if self.path == "/api/auth/refresh":
            if body["refresh_token"] != "R1":
                return self._send(401, {"error": {"code": "refresh_invalid", "message": "x"}})
            return self._send(200, {"access_token": "A2", "refresh_token": "R2"})
        self._send(404, {"error": {"code": "not_found", "message": "no"}})

    def do_GET(self):
        Handler.log.append(("GET", self.path, self.headers.get("Authorization")))
        if self.path.startswith("/api/me/thing"):
            if self.headers.get("Authorization") != "Bearer A2":
                return self._send(401, {"error": {"code": "token_expired", "message": "expired"}})
            return self._send(200, {"ok": True}, {"X-Perm-Version": "7"})
        if self.path.startswith("/api/bad"):
            return self._send(422, {"error": {"code": "validation_failed", "message": "bad", "details": {"fields": {"name": "required"}}}})
        self._send(404, {"error": {"code": "not_found", "message": "no"}})


class ApiTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.srv = HTTPServer(("127.0.0.1", 0), Handler)
        threading.Thread(target=cls.srv.serve_forever, daemon=True).start()
        cls.base = f"http://127.0.0.1:{cls.srv.server_port}/api"

    @classmethod
    def tearDownClass(cls):
        cls.srv.shutdown()

    def setUp(self):
        self.tmp = tempfile.mkdtemp()
        self.kv = store.JsonFile(os.path.join(self.tmp, "kv.json"))
        self.api = Api(self.base, self.kv, {"id": "d1"})

    def test_login_failure_and_success(self):
        with self.assertRaises(ApiError) as c:
            self.api.login("u", "bad")
        self.assertEqual(c.exception.code, "invalid_credentials")
        j = self.api.login("u", "good")
        self.assertEqual(j["user"]["id"], 1)
        self.assertEqual(self.kv.get("refresh_token"), "R1")

    def test_auto_refresh_and_perm_version_header(self):
        self.api.login("u", "good")
        seen = []
        self.api.on_perm_version = seen.append
        self.assertEqual(self.api.get("/me/thing"), {"ok": True})   # 401 -> refresh -> retry
        self.assertEqual(self.kv.get("refresh_token"), "R2")
        self.assertEqual(seen, ["7"])

    def test_validation_error_details(self):
        with self.assertRaises(ApiError) as c:
            self.api.get("/bad")
        self.assertEqual(c.exception.status, 422)
        self.assertIn("name", c.exception.fields_text())

    def test_network_error(self):
        a = Api("http://127.0.0.1:1/api", self.kv, {})
        with self.assertRaises(ApiError) as c:
            a.get("/x")
        self.assertTrue(c.exception.is_network)


class MiscTests(unittest.TestCase):
    def test_normalize_url(self):
        self.assertEqual(config.normalize_server_url("example.com"), "https://example.com/api")
        self.assertEqual(config.normalize_server_url("https://example.com/api/"), "https://example.com/api")
        os.environ["UNI_ALLOW_HTTP"] = "0"
        try:
            with self.assertRaises(ValueError):
                config.normalize_server_url("http://example.com")
            with self.assertRaises(ValueError):
                config.normalize_server_url("")
        finally:
            os.environ["UNI_ALLOW_HTTP"] = "1"

    def test_haversine(self):
        self.assertAlmostEqual(geo.haversine_m(0, 0, 1, 0), 111195, delta=100)
        self.assertLess(geo.haversine_m(33.6844, 73.0479, 33.68445, 73.04795), 10)

    def test_cache_refuses_sensitive_and_expires(self):
        d = tempfile.mkdtemp()
        c = store.Cache(store.JsonFile(os.path.join(d, "c.json")))
        c.put(5, "timetable", {"a": 1})
        self.assertEqual(c.get(5, "timetable"), {"a": 1})
        self.assertIsNone(c.get(5, "timetable", max_age=-1))
        for bad in ("fees_summary", "my_marks", "results", "attendance_detail"):
            with self.assertRaises(ValueError):
                c.put(5, bad, {})
        c.purge_user(5)
        self.assertIsNone(c.get(5, "timetable"))

    def test_perms(self):
        p = perms.Perms({"modules": {"fees": True}, "permissions": {"fees.view": True, "fees.edit": False}})
        self.assertTrue(p.can("fees.view"))
        self.assertFalse(p.can("fees.edit"))
        self.assertFalse(p.can("nope"))
        self.assertTrue(perms.Perms(None, True).can("anything"))

    def test_server_url_not_hardcoded_placeholder_only(self):
        self.assertIn("example", config.PLACEHOLDER_URL)


if __name__ == "__main__":
    unittest.main()
