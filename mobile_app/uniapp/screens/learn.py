"""Screens used by students (and partly by teachers): timetable, attendance, assignments, materials, exams, results, fees, leaves."""
import os

from kivy.metrics import dp
from kivymd.uix.textfield import MDTextField

from .. import fileshare, ui
from ..ui import app, column, label, row_card, run_bg, say, scroll_column
from ..scanner import request_permissions, scanner
from .base import FormPage, ListPage, Page

DAYS = ["", "Monday", "Tuesday", "Wednesday", "Thursday", "Friday", "Saturday", "Sunday"]


def timetable_page():
    def fetch(q):
        return app().api.get("/me/timetable")

    p = ListPage("My Timetable", fetch, lambda d: None, cache_key="timetable", empty="No classes scheduled.")

    def render(res, banner):
        p.body.clear_widgets()
        sv, col = scroll_column()
        if banner:
            col.add_widget(label(banner, "Caption", secondary=True))
        shown = False
        hol = {h["holiday_date"]: h["title"] for h in res.get("holidays", [])}
        for day in res.get("days", []):
            if not day["entries"] and day["date"] not in hol:
                continue
            shown = True
            col.add_widget(label("%s  %s" % (DAYS[int(day["weekday"])] if str(day.get("weekday", "")).isdigit() else day["weekday"], day["date"]), "Subtitle1", bold=True))
            if day["date"] in hol:
                col.add_widget(label("Holiday: " + hol[day["date"]], secondary=True))
            for e in day["entries"]:
                lines = [e["teacher_name"], "Room: %s" % (e.get("room_name") or "-")] + (["Rescheduled"] if e.get("rescheduled") else [])
                col.add_widget(row_card("%s - %s   %s" % (e["start_time"][:5], e["end_time"][:5], e["subject_name"]), lines, icon="clock-outline"))
        if not shown:
            col.add_widget(label("No classes scheduled in the next 2 weeks.", secondary=True))
        p.body.add_widget(sv)
    p._render = render
    return p


def scan_attendance_page():
    p = Page("Scan Attendance")
    p.on_show = lambda: build(p)

    def build(p):
        p.body.clear_widgets()
        sv, col = scroll_column(20)
        col.add_widget(label("Ask your teacher to show the attendance QR code, then scan it. The code changes every few seconds.", "Body1", secondary=True))
        status = label("", "Body1", bold=True)
        col.add_widget(ui.button("Scan QR code", lambda: start(p, status), size_hint_x=1))
        col.add_widget(status)
        p.body.add_widget(sv)

    def start(p, status):
        status.text = ""
        request_permissions(["camera", "location"], lambda g: scanner.scan(lambda text: got(p, status, text)))

    def got(p, status, text):
        if not text:
            if "ANDROID_ARGUMENT" not in os.environ:
                tf = MDTextField(hint_text="Paste QR text (desktop testing)", size_hint_y=None, height=dp(60))
                ui.dialog("Desktop test", content=tf, buttons=(("Cancel", None), ("Send", lambda: submit(p, status, tf.text.strip()))))
            else:
                status.text = "Scan cancelled."
            return
        submit(p, status, text)

    def submit(p, status, token):
        status.text = "Marking attendance…"

        def work():
            body = {"token": token, "device_id": app().device_id}
            try:
                from ..geo import get_fix
                fix = get_fix(timeout=6, want_accuracy=100)
                body["lat"], body["lng"] = fix["lat"], fix["lng"]
            except Exception:
                pass
            return app().api.post("/attendance/scan", body)

        def ok(res):
            status.theme_text_color = "Custom"
            status.text_color = (0.1, 0.55, 0.2, 1)
            status.text = "Attendance marked: %s" % str(res.get("status", "present")).upper()
            say("Attendance marked")

        def fail(e):
            status.theme_text_color = "Error"
            status.text = ui.error_text(e)
        run_bg(work, ok, fail, owner=p)
    return p


def my_attendance_page():
    def fetch(q):
        return app().api.get("/me/attendance")

    def header(res):
        c = column()
        pct = res.get("overall_percentage")
        c.add_widget(label("Overall: %s%%   (minimum %s%%)" % ("-" if pct is None else pct, res.get("minimum_required")), "H6", bold=True))
        return c

    def row(s):
        total = s["present"] + s["late"] + s["absent"]
        pct = s.get("percentage")
        low = bool(s.get("below_minimum"))
        return row_card(s["subject"], ["Present %d  Late %d  Absent %d  Excused %d" % (s["present"], s["late"], s["absent"], s["excused"])],
                        icon="alert-circle" if low else "check-circle", tag="" if pct is None else "%s%%" % pct)
    p = ListPage("My Attendance", fetch, row, header=header, empty="No attendance recorded yet.")
    p._items = lambda res: res.get("subjects", [])
    return p


def exams_schedule_page():
    def row(e):
        return row_card("%s - %s" % (e["subject"], e["exam"]), ["%s  %s-%s" % (e["exam_date"], (e["start_time"] or "")[:5], (e["end_time"] or "")[:5]), "Room: %s   Marks: %s" % (e.get("room") or "-", e["total_marks"])], icon="clipboard-text-clock")
    return ListPage("Exam Schedule", lambda q: app().api.get("/me/exams"), row, cache_key="exam_schedule", empty="No exams scheduled.")


def results_page():
    def header(res):
        c = column()
        cg = res.get("cgpa") or {}
        if isinstance(cg, dict) and cg.get("cgpa") is not None:
            c.add_widget(label("CGPA: %s" % cg["cgpa"], "H6", bold=True))
        return c

    def row(r):
        return row_card(r["exam"], ["%s  %s/%s  (%s%%)" % (r["semester"], r["obtained_marks"], r["total_marks"], r["percentage"]), "Grade %s   GPA %s   %s" % (r["grade"], r["gpa"], r["result_status"])], on_tap=lambda: result_detail(r), icon="school")

    def result_detail(r):
        pg = Page(r["exam"])

        def show(card):
            pg.body.clear_widgets()
            sv, col = scroll_column()
            for s in card.get("subjects", card.get("lines", [])):
                col.add_widget(row_card(s.get("subject", s.get("name", "")), ["Marks %s/%s" % (s.get("obtained_marks"), s.get("total_marks")), "Grade %s  GPA %s" % (s.get("grade"), s.get("gpa"))]))
            col.add_widget(ui.button("Download PDF result card", lambda: pdf(r), size_hint_x=1))
            pg.body.add_widget(sv)

        def pdf(r):
            def work():
                dest = os.path.join(fileshare.downloads_dir(), "result_%s.pdf" % r["examination_id"])
                return app().api.download("/me/results/%s/pdf" % r["examination_id"], dest)
            run_bg(work, lambda path: fileshare.open_file(path) or say("Saved: " + path), owner=pg)
        pg.on_show = lambda: (pg.busy(), run_bg(lambda: app().api.get("/me/results/%s" % r["examination_id"]), show, lambda e: pg.message(ui.error_text(e)), owner=pg))
        app().push(pg)
    return ListPage("Results & GPA", lambda q: app().api.get("/me/results"), row, header=header, empty="No published results yet.")


def fees_page():
    def row(v):
        c = v["calc"]
        return row_card("%s  (%s)" % (v["title"], v["voucher_no"]), ["Due %s   Total %s   Paid %s" % (v["due_date"], c["total"], c["paid"]), "Outstanding %s%s" % (c["outstanding"], ("  (fine %s)" % c["fine"]) if c["fine"] else "")],
                        on_tap=lambda: voucher_pdf(v), icon="cash", tag=v["status"].upper())

    def voucher_pdf(v):
        def work():
            return app().api.download("/me/fees/%s/pdf" % v["id"], os.path.join(fileshare.downloads_dir(), "voucher_%s.pdf" % v["id"]))
        run_bg(work, lambda path: fileshare.open_file(path) or say("Saved: " + path))

    def header(res):
        c = column()
        c.add_widget(label("Outstanding: %s   Paid: %s" % (res["total_outstanding"], res["total_paid"]), "H6", bold=True))
        c.add_widget(label("Tap a voucher to open the PDF.", "Caption", secondary=True))
        return c
    p = ListPage("Fees", lambda q: app().api.get("/me/fees"), row, header=header, empty="No fee vouchers.")
    p._items = lambda res: res.get("vouchers", [])
    return p


# ---------------- assignments & materials ----------------

def assignments_page():
    is_teacher = app().user["role"] == "teacher"

    def row(a):
        sub = ["Due: %s" % (a["due_at"] or "-"), "Marks: %s" % (a["max_marks"] or "-")]
        return row_card(a["title"], [a["subject"]] + sub, on_tap=lambda: assignment_detail(a), icon="file-document-edit", tag=a["status"].upper() if is_teacher else "")
    actions = (("+ New assignment", lambda: new_assignment()),) if is_teacher and app().perms.can("assignments.create") else ()
    p = ListPage("Assignments", lambda q: app().api.get("/assignments"), row, actions=actions, empty="No assignments.")

    def new_assignment():
        fields = [{"name": "course_id", "label": "Course", "t": "fk", "ref": "my_courses", "req": True}, {"name": "title", "label": "Title", "t": "string", "req": True},
                  {"name": "instructions", "label": "Instructions", "t": "text"}, {"name": "due_at", "label": "Due", "t": "datetime"}, {"name": "max_marks", "label": "Max marks", "t": "decimal"}]
        pg = FormPage("New assignment", fields, submit=lambda v: app().api.post("/assignments", dict(v, status="published")), on_done=lambda _: p.reload())
        pg.fields[0].lookup = lambda ref: [(c["id"], "%s - %s %s" % (c["subject"], c["class_name"], c.get("section_name") or "")) for c in app().api.get("/me/courses")["data"]]
        app().push(pg)
    return p


def assignment_detail(a):
    pg = Page(a["title"])
    is_student = app().user["role"] == "student"

    def build():
        pg.body.clear_widgets()
        sv, col = scroll_column()
        col.add_widget(label(a["subject"], "Subtitle1", bold=True))
        col.add_widget(label(a.get("instructions") or "No instructions.", "Body1"))
        col.add_widget(label("Due: %s   Max marks: %s" % (a["due_at"] or "-", a["max_marks"] or "-"), "Body2", secondary=True))
        if a.get("file_id"):
            col.add_widget(ui.button("Open attachment", lambda: download_file(a["file_id"], a.get("file_name")), size_hint_x=1))
        if is_student:
            answer = MDTextField(hint_text="Your answer (optional if attaching a file)", multiline=True, mode="rectangle")
            col.add_widget(answer)
            chosen = {}
            fl = label("", "Caption", secondary=True)

            def pick():
                fileshare.pick_file(lambda path: (chosen.update(path=path), setattr(fl, "text", os.path.basename(path) if path else "")))

            def submit():
                def work():
                    data = {"answer_text": answer.text}
                    if chosen.get("path"):
                        return app().api.upload("/assignments/%s/submit" % a["id"], chosen["path"], data=data)
                    return app().api.post("/assignments/%s/submit" % a["id"], data)
                run_bg(work, lambda r: (say("Submitted"), app().pop()), owner=pg)
            col.add_widget(ui.button("Attach file (PDF / image / doc)", pick, primary=False, size_hint_x=1))
            col.add_widget(fl)
            col.add_widget(ui.button("Submit", submit, size_hint_x=1))
        else:
            col.add_widget(ui.button("View submissions & grade", lambda: app().push(submissions_page(a)), size_hint_x=1))
        pg.body.add_widget(sv)
    pg.on_show = build
    return pg


def submissions_page(a):
    def row(r):
        sub = r.get("submission")
        if not sub:
            return row_card("%s (%s)" % (r["full_name"], r["reg_no"]), ["Not submitted"], icon="account-clock")
        return row_card("%s (%s)" % (r["full_name"], r["reg_no"]), ["Submitted: %s%s" % (sub["submitted_at"], " (late)" if int(sub.get("is_late") or 0) else ""), (sub.get("answer_text") or "")[:100],
                                                                    "Marks: %s" % (sub["marks"] if sub.get("marks") is not None else "-")], on_tap=lambda: grade(sub), icon="account-check")

    def grade(sub):
        fields = [{"name": "marks", "label": "Marks", "t": "decimal", "req": True}, {"name": "feedback", "label": "Feedback", "t": "text"}]
        extra = None
        if sub.get("file_id"):
            extra = column()
            extra.add_widget(ui.button("Open student's file", lambda: download_file(sub["file_id"], None), primary=False, size_hint_x=1))
        app().push(FormPage("Grade submission", fields, {"marks": sub.get("marks"), "feedback": sub.get("feedback")}, submit=lambda v: app().api.put("/submissions/%s/grade" % sub["id"], v),
                            on_done=lambda _: p.reload(), extra=extra))
    p = ListPage("Submissions", lambda q: app().api.get("/assignments/%s/submissions" % a["id"]), row, empty="No students enrolled.")
    return p


def download_file(file_id, name):
    def work():
        return app().api.download("/files/%s" % file_id, os.path.join(fileshare.downloads_dir(), fileshare.safe_name(name or "file_%s" % file_id)))
    run_bg(work, lambda path: fileshare.open_file(path) or say("Saved: " + path))


def materials_page():
    is_teacher = app().user["role"] == "teacher"

    def row(m):
        return row_card(m["title"], [m["subject"], m.get("description"), "%s  (%d KB)" % (m["file_name"], (m.get("size_bytes") or 0) // 1024)], on_tap=lambda: download_file(m["file_id"], m["file_name"]), icon="book-open-variant")
    actions = (("+ Upload material", lambda: upload()),) if is_teacher and app().perms.can("assignments.create") else ()
    p = ListPage("Lecture Notes & Materials", lambda q: app().api.get("/materials"), row, actions=actions, empty="No materials yet.")

    def upload():
        chosen = {}
        fields = [{"name": "course_id", "label": "Course", "t": "fk", "ref": "my_courses", "req": True}, {"name": "title", "label": "Title", "t": "string", "req": True},
                  {"name": "description", "label": "Description", "t": "string"}, {"name": "kind", "label": "Type", "t": "enum", "values": ["notes", "material"]}]
        holder = column()
        fl = label("No file chosen", "Caption", secondary=True)
        holder.add_widget(ui.button("Choose file", lambda: fileshare.pick_file(lambda path: (chosen.update(path=path), setattr(fl, "text", os.path.basename(path) if path else "No file chosen"))), primary=False, size_hint_x=1))
        holder.add_widget(fl)

        def submit(v):
            if not chosen.get("path"):
                raise ValueError("Choose a file first")
            return app().api.upload("/materials", chosen["path"], data={k: str(x) for k, x in v.items()})
        pg = FormPage("Upload material", fields, submit=submit, on_done=lambda _: p.reload(), extra=holder)
        pg.fields[0].lookup = lambda ref: [(c["id"], "%s - %s %s" % (c["subject"], c["class_name"], c.get("section_name") or "")) for c in app().api.get("/me/courses")["data"]]
        app().push(pg)
    return p


# ---------------- leaves ----------------

def leaves_page():
    def row(l):
        return row_card("%s → %s" % (l["from_date"], l["to_date"]), [l["reason"], l.get("decision_note")], icon="calendar-remove", tag=str(l["status"]).upper(),
                        on_tap=(lambda: cancel(l)) if l["status"] == "pending" else None)

    def cancel(l):
        ui.confirm("Cancel request", "Cancel this leave request?", lambda: run_bg(lambda: app().api.post("/leaves/%s/cancel" % l["id"]), lambda r: p.reload()), "Cancel request")
    actions = (("+ Apply for leave", lambda: apply()),) if app().perms.can("leaves.create") else ()
    p = ListPage("Leave", lambda q: app().api.get("/leaves"), row, actions=actions, empty="No leave applications.")

    def apply():
        fields = [{"name": "leave_type", "label": "Type", "t": "enum", "values": ["casual", "sick", "other"], "req": True}, {"name": "from_date", "label": "From", "t": "date", "req": True},
                  {"name": "to_date", "label": "To", "t": "date", "req": True}, {"name": "reason", "label": "Reason", "t": "text", "req": True}]
        app().push(FormPage("Apply for leave", fields, submit=lambda v: app().api.post("/leaves", v), on_done=lambda _: p.reload(), submit_text="Submit"))
    return p
