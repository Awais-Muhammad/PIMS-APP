"""Headless smoke test of ALL screen code paths against stub Kivy/KivyMD modules and a fake API.
It catches NameError/TypeError/KeyError/typos in our logic. It does NOT validate real widget rendering - that needs a device."""
import contextlib
import os
import sys
import types
import unittest

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))


class W:
    def __init__(self, *a, **kw):
        self.children = []
        self.parent = None
        self.canvas = types.SimpleNamespace(before=contextlib.nullcontext())
        self.__dict__.update(kw)
        self.text = kw.get("text", "")

    def add_widget(self, w, *a, **k):
        self.children.append(w)
        try:
            w.parent = self
        except Exception:
            pass

    def remove_widget(self, w):
        if w in self.children:
            self.children.remove(w)

    def clear_widgets(self):
        self.children = []

    def bind(self, **kw):
        pass

    def open(self, *a):
        pass

    def dismiss(self, *a):
        pass

    def __getattr__(self, name):
        if name.startswith("__"):
            raise AttributeError(name)
        return None


class StubModule(types.ModuleType):
    def __getattr__(self, name):
        if name.startswith("__"):
            raise AttributeError(name)
        cls = type(name, (W,), {})
        setattr(self, name, cls)
        return cls


FAKE = {}


def install_stubs():
    for m in ["kivy", "kivy.clock", "kivy.core", "kivy.core.window", "kivy.core.image", "kivy.metrics", "kivy.graphics", "kivy.graphics.texture", "kivy.uix", "kivy.uix.image", "kivy.uix.anchorlayout", "kivy.app",
              "kivymd", "kivymd.app", "kivymd.toast", "kivymd.icon_definitions", "plyer"] + ["kivymd.uix." + x for x in
              ["boxlayout", "button", "card", "dialog", "label", "scrollview", "selectioncontrol", "textfield", "gridlayout", "screen", "screenmanager", "spinner", "toolbar"]]:
        sys.modules[m] = StubModule(m)
    sys.modules["kivy.metrics"].dp = lambda x: x

    class Clock:
        @staticmethod
        def schedule_once(fn, t=0):
            fn(0)

        @staticmethod
        def schedule_interval(fn, t):
            return types.SimpleNamespace(cancel=lambda: None)
    sys.modules["kivy.clock"].Clock = Clock

    class MDApp(W):
        @classmethod
        def get_running_app(cls):
            return FAKE["app"]
    sys.modules["kivymd.app"].MDApp = MDApp
    sys.modules["kivy.app"].App = MDApp
    sys.modules["kivymd.toast"].toast = lambda m: FAKE.setdefault("toasts", []).append(m)
    sys.modules["kivymd.icon_definitions"].md_icons = {}
    sys.modules["kivy.core.image"].Image = lambda buf, ext=None: types.SimpleNamespace(texture="tex")


install_stubs()
_seg = types.ModuleType("segno")
_seg.make = lambda *a, **k: types.SimpleNamespace(save=lambda buf, **kw: buf.write(b"PNG"))
sys.modules["segno"] = _seg
import threading  # noqa: E402


class SyncThread:
    def __init__(self, target=None, daemon=None):
        self.t = target

    def start(self):
        self.t()


from uniapp import ui  # noqa: E402
ui.threading = types.SimpleNamespace(Thread=SyncThread)   # patch only the UI module, not the global threading
from uniapp.api import ApiError  # noqa: E402
from uniapp.perms import Perms  # noqa: E402
from uniapp.screens import registry, learn, teach, admin, home  # noqa: E402


class FakeApi:
    base_url = "https://x/api"
    calls = []

    def _resp(self, path):
        P = path
        if P.startswith("/me/timetable"):
            return {"days": [{"date": "2026-12-02", "weekday": 2, "entries": [{"start_time": "09:00:00", "end_time": "10:00:00", "subject_name": "Math", "teacher_name": "T One", "room_name": "R1"}]}], "holidays": [{"holiday_date": "2026-12-03", "title": "Holiday"}]}
        if P.startswith("/me/attendance"):
            return {"overall_percentage": 80.0, "minimum_required": 75, "subjects": [{"subject": "Math", "present": 4, "late": 1, "absent": 1, "excused": 0, "percentage": 83.3, "below_minimum": False}]}
        if P.startswith("/me/exams"):
            return {"data": [{"id": 1, "exam": "Mid", "subject": "Math", "exam_date": "2026-12-10", "start_time": "09:00:00", "end_time": "11:00:00", "room": "A", "total_marks": 50}]}
        if P.startswith("/me/results/"):
            return {"subjects": [{"subject": "Math", "obtained_marks": 40, "total_marks": 50, "grade": "A", "gpa": 4}]}
        if P.startswith("/me/results"):
            return {"data": [{"examination_id": 1, "exam": "Mid", "exam_type": "mid", "semester": "S1", "total_marks": 50, "obtained_marks": 40, "percentage": 80, "grade": "A", "gpa": 4, "result_status": "pass"}], "cgpa": {"cgpa": 3.9}}
        if P.startswith("/me/fees"):
            c = {"total": 100, "paid": 40, "outstanding": 60, "fine": 0}
            return {"vouchers": [{"id": 1, "title": "Tuition", "voucher_no": "FV1", "due_date": "2026-12-20", "status": "partial", "calc": c}], "total_outstanding": 60, "total_paid": 40}
        if P.startswith("/assignments/") and P.endswith("/submissions"):
            return {"data": [{"student_id": 1, "reg_no": "R1", "full_name": "S One", "submission": {"id": 1, "submitted_at": "2026-12-01 10:00:00", "is_late": 0, "answer_text": "x", "marks": None, "file_id": 5}}, {"student_id": 2, "reg_no": "R2", "full_name": "S Two", "submission": None}]}
        if P.startswith("/assignments"):
            return {"data": [{"id": 1, "course_id": 1, "title": "HW1", "instructions": "Do it", "due_at": "2026-12-05 10:00:00", "max_marks": 10, "status": "published", "file_id": 3, "subject": "Math", "file_name": "a.pdf"}]}
        if P.startswith("/materials"):
            return {"data": [{"id": 1, "course_id": 1, "title": "Notes", "description": "d", "file_id": 4, "file_name": "n.pdf", "size_bytes": 2048, "subject": "Math"}]}
        if P.startswith("/leaves"):
            return {"data": [{"id": 1, "from_date": "2026-12-01", "to_date": "2026-12-02", "reason": "sick leave", "status": "pending", "full_name": "S One", "role": "student", "decision_note": None}]}
        if P.startswith("/me/courses"):
            return {"data": [{"id": 1, "code": "M1", "subject": "Math", "class_name": "BS-1", "section_name": "A"}]}
        if P.endswith("/roster"):
            return {"session": {}, "students": [{"student_id": 1, "reg_no": "R1", "full_name": "S One", "status": "present", "method": "qr"}, {"student_id": 2, "reg_no": "R2", "full_name": "S Two", "status": None, "method": None}]}
        if P.endswith("/qr") and "sessions" in P:
            return {"token": "UMA1.1.abc.999.sig", "expires_at": 9999999999, "refresh_seconds": 30}
        if P.startswith("/teacher-attendance/me"):
            return {"data": [{"attendance_date": "2026-12-01", "check_in_time": "2026-12-01 08:00:00", "check_out_time": None, "status": "present", "station": "Gate", "verification_status": "verified"}], "today": {"check_in_time": "2026-12-01 08:00:00", "check_out_time": None, "station": "Gate", "verification_status": "verified"}}
        if P.startswith("/teacher-attendance"):
            return {"data": [{"attendance_date": "2026-12-01", "teacher_name": "T", "check_in_time": "2026-12-01 08:00:00", "check_out_time": None, "station": "Gate", "verification_status": "flagged", "flags": "[]"}]}
        if P.startswith("/papers/"):
            return {"paper": {"id": 1, "total_marks": 50}, "students": [{"student_id": 1, "reg_no": "R1", "full_name": "S", "obtained_marks": 40, "is_absent": 0}]}
        if P.startswith("/r-schema/"):
            return {"name": "departments", "title": "Departments", "module": "departments", "readonly": False, "fields": [{"name": "code", "label": "Code", "t": "string", "req": True}, {"name": "name", "label": "Name", "t": "string", "req": True}, {"name": "status", "label": "Status", "t": "enum", "values": ["active", "inactive"], "req": False}]}
        if P.startswith("/r/"):
            return {"data": [{"id": 1, "code": "CS", "name": "CS", "status": "active", "_label": "CS - CS"}], "meta": {"total": 1}}
        if P.startswith("/lookup/"):
            return {"data": [{"id": 1, "label": "One"}]}
        if P.startswith("/users"):
            return {"data": [{"id": 1, "username": "u", "full_name": "User", "email": None, "status": "active", "code": "R1"}], "meta": {}}
        if P.startswith("/admin/settings"):
            return {"settings": {"qr_refresh_seconds": "30", "institution_name": "Uni"}}
        if P.startswith("/admin/audit"):
            return {"data": [{"action": "login", "entity": "user", "full_name": "A", "created_at": "2026-12-01", "ip": "1.1.1.1"}]}
        if P.startswith("/admin/devices"):
            return {"data": [{"id": 1, "full_name": "A", "name": "Phone", "device_uid": "abcdefghijkl", "app_version": "1", "last_seen_at": "x", "status": "active"}]}
        if P.startswith("/admin/backups"):
            return {"data": [{"file": "b.sql.gz", "size": 2048, "created_at": "x"}]}
        if P.startswith("/admin/app-versions"):
            return {"data": [{"id": 1, "version_name": "1.0", "version_code": 1, "release_notes": "n", "size_bytes": 1048576, "is_mandatory": 0, "status": "draft"}]}
        if P.startswith("/admin/roles"):
            return {"data": [{"id": 2, "code": "coordinator", "name": "Coordinator"}, {"id": 1, "code": "super_admin", "name": "SA"}]}
        if P.startswith("/admin/profiles"):
            return {"data": [{"id": 1, "name": "P", "users": 2, "description": None}]}
        if P.startswith("/admin/permissions/catalog"):
            return {"modules": [{"code": "fees", "name": "Fees", "actions": ["view", "create"]}], "actions": ["view", "create"]}
        if P.startswith("/admin/permissions/"):
            return {"modules": {"fees": True}, "permissions": {"fees.view": True}}
        if P.startswith("/fees/vouchers"):
            c = {"total": 100, "paid": 0, "outstanding": 100, "fine": 0}
            return {"data": [{"id": 1, "reg_no": "R1", "full_name": "S", "title": "T", "voucher_no": "FV1", "status": "unpaid", "calc": c}]}
        if P.startswith("/timetables/"):
            return {"entries": [{"id": 1, "day_of_week": 1, "start_time": "09:00:00", "end_time": "10:00:00", "subject_name": "Math", "teacher_name": "T", "room_name": None}]}
        if P.startswith("/timetables"):
            return {"data": [{"id": 1, "name": "TT", "class_name": "C", "section_name": None, "version": 1, "status": "draft"}]}
        if P.startswith("/notifications"):
            return {"data": [{"id": 1, "title": "Hi", "body": "Body", "is_read": 0, "created_at": "x"}], "meta": {"unread": 1}}
        if P.startswith("/me/profile"):
            return {"full_name": "S", "username": "s", "role": "student", "profile": {"reg_no": "R1"}}
        if P.startswith("/reports"):
            return {"title": "R", "headers": ["Reg", "Name", "Present"], "rows": [["R1", "S One", 3]]}
        if P.startswith("/stations/"):
            return {"payload": "UMST1:" + "a" * 32}
        return {"data": []}

    def get(self, path, **kw):
        self.calls.append(("GET", path))
        return self._resp(path)

    def post(self, path, body=None):
        self.calls.append(("POST", path, body))
        return {"session": {"id": 1}, "ok": True, "absent": 1, "temporary_password": "Tmp12345!x"}

    put = post

    def delete(self, path):
        self.calls.append(("DELETE", path))
        return {}

    def download(self, path, dest, **kw):
        return dest

    def upload(self, *a, **k):
        return {}


class FakeCache:
    def __init__(self):
        self.d = {}

    def put(self, uid, name, v):
        self.d[(uid, name)] = v

    def get(self, uid, name, max_age=None):
        return self.d.get((uid, name))

    def age(self, uid, name):
        return 5


class FakeApp:
    def __init__(self, role="super_admin"):
        self.api = FakeApi()
        self.user = {"id": 1, "role": role, "full_name": "Tester"}
        self.perms = Perms(None, True)
        self.menu = []
        self.settings = {"institution_name": "Uni"}
        self.cache = FakeCache()
        self.pushed = []
        self.device_id = "dev"
        self.theme_cls = types.SimpleNamespace(bg_light=(1, 1, 1, 1), primary_color=(0, 0, 1, 1))
        self.offline = False
        self.version_name = "1.0.0"

    def push(self, p):
        self.pushed.append(p)
        p.on_enter()

    def open(self, key, title=None):
        self.push(registry.build(key))

    def pop(self):
        pass

    def replace(self, old, new):
        self.pushed.append(new)
        new.on_enter()

    def session_expired(self):
        pass

    def logout(self):
        pass


KEYS_ALL = ["notifications", "profile", "password", "my_timetable", "scan_attendance", "my_attendance", "assignments", "materials", "exams_schedule", "results", "fees", "leaves",
            "teacher_courses", "station_scan", "my_teacher_attendance", "marks", "users:student", "users:teacher", "users:coordinator", "resource:departments", "timetable_manager", "reports",
            "teacher_attendance_admin", "results_admin", "fees_admin", "leaves_admin", "broadcast", "devices", "backups", "settings", "audit", "apk_versions", "permissions", "bogus_key"]


class Smoke(unittest.TestCase):
    def run_role(self, role):
        FAKE["app"] = FakeApp(role)
        for key in KEYS_ALL:
            page = registry.build(key)
            page.on_enter()
            self.assertTrue(page.alive)
        return FAKE["app"]

    def test_all_screens_as_super_admin(self):
        a = self.run_role("super_admin")
        self.assertTrue(len(a.pushed) > 0)

    def test_all_screens_as_student_and_teacher(self):
        self.run_role("student")
        self.run_role("teacher")

    def test_home_tiles_and_actions(self):
        FAKE["app"] = FakeApp("teacher")
        FAKE["app"].menu = [{"key": "k", "title": "T", "icon": "qrcode", "screen": "station_scan"}]
        h = home.HomePage()
        h.on_enter()
        h.set_update({"latest": {"version_name": "2", "release_notes": "n"}, "mandatory": False})

    def test_login_page_and_banner(self):
        from uniapp.screens import auth
        FAKE["app"] = FakeApp("teacher")
        lp = auth.LoginPage()
        self.assertTrue(lp.alive)
        h = home.HomePage()
        self.assertIsNotNone(h.banner({"full_name": "A [x] B", "role": "super_admin"}))

    def test_station_form_location_and_pickers(self):
        from uniapp.screens.base import FormPage
        FAKE["app"] = FakeApp("super_admin")
        fields = [{"name": "name", "label": "Name", "t": "string", "req": True}, {"name": "lat", "label": "Latitude", "t": "decimal", "req": True},
                  {"name": "lng", "label": "Longitude", "t": "decimal", "req": True}, {"name": "allowed_from", "label": "From", "t": "time"},
                  {"name": "valid_on", "label": "Date", "t": "date"}]
        pg = FormPage("Station", fields, values={"allowed_from": "08:30:00"})
        self.assertIsNotNone(pg.geo_fields)
        os.environ["UNI_FAKE_GPS"] = "32.7743219,74.2150876"
        try:
            pg._use_location()
        finally:
            del os.environ["UNI_FAKE_GPS"]
        lat, lng = pg.geo_fields
        self.assertEqual(lat.tf.text, "32.7743219")
        self.assertEqual(lng.tf.text, "74.2150876")
        for f in pg.fields:
            if f.t in ("time", "date"):
                f._open_picker()  # must not raise even when the picker class is unavailable
        pg2 = FormPage("Plain", [{"name": "a", "label": "A", "t": "string"}])
        self.assertIsNone(pg2.geo_fields)

    def test_session_page_and_marks_flow(self):
        FAKE["app"] = FakeApp("teacher")
        pg = teach.session_page(1, {"subject": "Math"})
        pg.on_enter()
        pg.destroy()

    def test_detail_pages(self):
        for role in ("student", "teacher"):
            FAKE["app"] = FakeApp(role)
            a = {"id": 1, "title": "HW", "subject": "Math", "instructions": "i", "due_at": None, "max_marks": 5, "file_id": 3, "file_name": "a.pdf"}
            for pg in (learn.assignment_detail(a), learn.submissions_page(a), teach.entry({"id": 1, "subject": "Math", "exam": "Mid"}), admin.matrix_page("role", 2, "Coordinator"),
                       admin.timetable_detail(1), admin.station_qr_page({"id": 1, "name": "Gate", "radius_m": 100}), teach.station_scan_page(), learn.scan_attendance_page()):
                pg.on_enter()
        learn.download_file(3, "a.pdf")
        FAKE["app"] = FakeApp("super_admin")
        rp = admin.reports_page()
        rp.on_enter()
        FAKE["app"].api.get("/reports/fees")

    def test_field_values(self):
        F = ui.Field
        self.assertEqual(F({"name": "n", "t": "int", "label": "N"}, 5).get(), 5)
        f = F({"name": "d", "t": "string", "label": "D", "req": True}, "abc")
        self.assertEqual(f.get(), "abc")
        f.tf.text = "  "
        self.assertIsNone(f.get())
        g = F({"name": "x", "t": "decimal", "label": "X"}, "1.5")
        g.tf.text = "abc"
        with self.assertRaises(ValueError):
            g.get()
        e = F({"name": "e", "t": "enum", "label": "E", "values": ["a", "b"]}, "a")
        e._picked("b", "b")
        self.assertEqual(e.get(), "b")
        k = F({"name": "k", "t": "fk", "label": "K", "ref": "x"}, None)
        k._picked(7, "seven")
        self.assertEqual(k.get(), 7)
        t = F({"name": "t", "t": "time", "label": "T"}, "09:30:00")
        self.assertEqual(t.get(), "09:30:00")

    def test_error_text(self):
        self.assertIn("name: required", ui.error_text(ApiError(422, "validation_failed", "Bad", {"fields": {"name": "required"}})))


if __name__ == "__main__":
    unittest.main()
