"""Teacher screens: dynamic-QR attendance sessions, permanent-station QR + GPS check-in/out, marks entry."""
import io

from kivy.clock import Clock
from kivy.core.image import Image as CoreImage
from kivy.metrics import dp
from kivymd.uix.boxlayout import MDBoxLayout
from kivymd.uix.textfield import MDTextField
from kivy.uix.image import Image

from .. import geo, ui
from ..ui import app, column, label, row_card, run_bg, say, scroll_column
from ..scanner import request_permissions, scanner
from .base import FormPage, ListPage, Page


def teacher_courses_page():
    def row(c):
        return row_card("%s  (%s)" % (c["subject"], c["code"]), ["%s %s" % (c["class_name"], c.get("section_name") or "")], on_tap=lambda: start(c), icon="qrcode")

    def start(c):
        def go(res):
            app().push(session_page(res["session"]["id"], c))
        run_bg(lambda: app().api.post("/attendance/sessions", {"course_id": c["id"]}), go)
    return ListPage("Take Attendance", lambda q: app().api.get("/me/courses"), row, empty="No courses are assigned to you.")


def qr_texture(text):
    import segno
    buf = io.BytesIO()
    segno.make(text, error="m", micro=False).save(buf, kind="png", scale=8, border=2, dark="black", light="white")
    buf.seek(0)
    return CoreImage(buf, ext="png").texture


def session_page(sid, course):
    pg = Page("%s - Live attendance" % course["subject"])
    st = {"remaining": 0, "ev": None, "poll": None, "closed": False}
    img = Image(size_hint=(1, None), height=dp(300))
    timer = label("", "Subtitle1", bold=True, halign="center")
    counts = label("", "Body1", halign="center")
    roster_col = column()

    def build():
        pg.body.clear_widgets()
        sv, col = scroll_column(8)
        col.add_widget(label("Show this screen to students. The code refreshes automatically; screenshots expire in seconds.", "Caption", secondary=True, halign="center"))
        col.add_widget(img)
        col.add_widget(timer)
        col.add_widget(counts)
        col.add_widget(ui.button("Close session (absentees marked)", close, size_hint_x=1))
        col.add_widget(label("Students (tap to mark manually)", "Subtitle1", bold=True))
        col.add_widget(roster_col)
        pg.body.add_widget(sv)
        refresh_qr()
        refresh_roster()
        st["poll"] = Clock.schedule_interval(lambda dt: refresh_roster(), 8)
        st["ev"] = Clock.schedule_interval(tick, 1)

    def tick(dt):
        if not pg.alive or st["closed"]:
            return False
        st["remaining"] -= 1
        timer.text = "Refreshes in %ds" % max(0, st["remaining"])
        if st["remaining"] <= 0:
            st["remaining"] = 9999
            refresh_qr()

    def refresh_qr():
        def ok(res):
            img.texture = qr_texture(res["token"])
            st["remaining"] = max(5, int(res.get("refresh_seconds") or app().settings.get("qr_refresh_seconds") or 30))
        def fail(e):
            st["remaining"] = 5
            if getattr(e, "code", "") == "session_closed":
                st["closed"] = True
                timer.text = "Session closed"
            else:
                timer.text = ui.error_text(e)
        run_bg(lambda: app().api.get("/attendance/sessions/%s/qr" % sid), ok, fail, owner=pg)

    def refresh_roster():
        run_bg(lambda: app().api.get("/attendance/sessions/%s/roster" % sid), show_roster, lambda e: None, owner=pg)

    def show_roster(res):
        roster_col.clear_widgets()
        c = {"present": 0, "late": 0, "absent": 0, "excused": 0}
        for s in res["students"]:
            if s["status"] in c:
                c[s["status"]] += 1
            roster_col.add_widget(row_card("%s  %s" % (s["reg_no"], s["full_name"]), [], tag=(s["status"] or "—").upper(), on_tap=lambda s=s: mark(s)))
        counts.text = "Present %d   Late %d   Absent %d   Excused %d   of %d" % (c["present"], c["late"], c["absent"], c["excused"], len(res["students"]))

    def mark(s):
        def pick(v, _):
            run_bg(lambda: app().api.post("/attendance/sessions/%s/mark" % sid, {"student_id": s["student_id"], "status": v}), lambda r: refresh_roster(), owner=pg)
        ui.choose(s["full_name"], [(x, x.title()) for x in ("present", "late", "absent", "excused")], pick)

    def close():
        def do():
            def ok(res):
                st["closed"] = True
                say("Session closed. Absent: %s" % res.get("absent", 0))
                app().pop()
            run_bg(lambda: app().api.post("/attendance/sessions/%s/close" % sid), ok, owner=pg)
        ui.confirm("Close session", "Students not marked will be set Absent (approved leave = Excused).", do, "Close")

    def destroy():
        pg.alive = False
        for k in ("ev", "poll"):
            if st[k]:
                st[k].cancel()
    pg.destroy = destroy
    pg.on_show = build
    return pg


def station_scan_page():
    pg = Page("Check In / Out")

    def build():
        pg.body.clear_widgets()
        sv, col = scroll_column(20)
        col.add_widget(label("Scan the QR code displayed at your campus station. Your GPS location must be inside the station's allowed area.", "Body1", secondary=True))
        status = label("", "Body1", bold=True)
        col.add_widget(ui.button("Scan station QR", lambda: start(status), size_hint_x=1))
        col.add_widget(status)
        col.add_widget(label("Today", "Subtitle1", bold=True))
        today = column()
        col.add_widget(today)
        pg.today = today
        pg.body.add_widget(sv)
        load_today()

    def load_today():
        def show(res):
            pg.today.clear_widgets()
            t = res.get("today")
            if t:
                pg.today.add_widget(row_card("In: %s   Out: %s" % ((t["check_in_time"] or "-")[-8:-3], (t["check_out_time"] or "-")[-8:-3]), [t.get("station"), t.get("verification_status")], icon="clock-check"))
            else:
                pg.today.add_widget(label("No check-in yet today.", secondary=True))
        run_bg(lambda: app().api.get("/teacher-attendance/me"), show, lambda e: None, owner=pg)

    def start(status):
        status.text = ""
        request_permissions(["camera", "location"], lambda g: scanner.scan(lambda text: got(status, text)))

    def got(status, text):
        if not text:
            import os
            if "ANDROID_ARGUMENT" not in os.environ:
                tf = MDTextField(hint_text="Paste station code (desktop testing)", size_hint_y=None, height=dp(60))
                ui.dialog("Desktop test", content=tf, buttons=(("Cancel", None), ("Send", lambda: send(status, tf.text.strip()))))
            else:
                status.text = "Scan cancelled."
            return
        send(status, text)

    def send(status, code):
        status.text = "Getting your location…"

        def work():
            fix = geo.get_fix(timeout=15, want_accuracy=30)
            return app().api.post("/teacher-attendance/scan", {"code": code, "lat": fix["lat"], "lng": fix["lng"], "accuracy": fix["accuracy"], "mock": fix["mock"], "device_id": app().device_id})

        def ok(res):
            status.theme_text_color = "Custom"
            status.text_color = (0.1, 0.55, 0.2, 1)
            flagged = "  (flagged for review)" if res.get("verification_status") == "flagged" else ""
            status.text = "%s recorded at %s, %s m from station%s" % (res["action"].replace("_", " ").title(), res.get("time", ""), int(res.get("distance_m", 0)), flagged)
            load_today()

        def fail(e):
            status.theme_text_color = "Error"
            status.text = (str(e) if isinstance(e, RuntimeError) else ui.error_text(e))
            d = getattr(e, "details", {}) or {}
            if d.get("distance_m"):
                status.text += " (you are %d m away)" % int(d["distance_m"])
        run_bg(work, ok, fail, owner=pg)
    pg.on_show = build
    return pg


def my_teacher_attendance_page():
    def row(r):
        return row_card(r["attendance_date"], ["In: %s   Out: %s" % ((r["check_in_time"] or "-")[-8:-3], (r["check_out_time"] or "-")[-8:-3]), r.get("station")], icon="clock-check", tag=str(r["status"]).upper())
    return ListPage("My Attendance", lambda q: app().api.get("/teacher-attendance/me"), row, empty="No records this month.")


def marks_page():
    def row(e):
        return row_card("%s - %s" % (e["subject"], e["exam"]), ["%s  Total %s" % (e["exam_date"], e["total_marks"])], on_tap=lambda: entry(e), icon="pencil-box")
    return ListPage("Enter Marks", lambda q: app().api.get("/me/exams"), row, empty="No exam papers for your courses.")


def entry(paper):
    pg = Page("%s - %s" % (paper["subject"], paper["exam"]))
    inputs = {}

    def show(res):
        pg.body.clear_widgets()
        total = float(res["paper"]["total_marks"])
        sv, col = scroll_column()
        col.add_widget(label("Total marks: %s. Leave blank to skip. Type A for absent." % total, "Caption", secondary=True))
        for s in res["students"]:
            tf = MDTextField(hint_text="%s  %s" % (s["reg_no"], s["full_name"]), text=("A" if int(s.get("is_absent") or 0) else ("" if s.get("obtained_marks") is None else str(s["obtained_marks"]))), mode="rectangle", size_hint_y=None)
            inputs[s["student_id"]] = tf
            col.add_widget(tf)
        col.add_widget(ui.button("Save marks", lambda: save(total), size_hint_x=1))
        pg.body.add_widget(sv)

    def save(total):
        entries = []
        for sid, tf in inputs.items():
            t = tf.text.strip()
            if t == "":
                continue
            if t.upper() in ("A", "ABS", "ABSENT"):
                entries.append({"student_id": sid, "is_absent": True})
            else:
                try:
                    entries.append({"student_id": sid, "obtained_marks": float(t)})
                except ValueError:
                    say("Invalid marks: " + t)
                    return
        if not entries:
            say("Nothing to save")
            return

        def ok(res):
            say("Marks saved")
        run_bg(lambda: app().api.put("/papers/%s/marks" % paper["id"], {"entries": entries}), ok, owner=pg)
    pg.on_show = lambda: (pg.busy(), run_bg(lambda: app().api.get("/papers/%s/marks" % paper["id"]), show, lambda e: pg.message(ui.error_text(e)), owner=pg))
    return pg
