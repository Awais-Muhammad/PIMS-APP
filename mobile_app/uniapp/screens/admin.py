"""Management screens (Super Admin / Coordinator / anyone granted the module). Every action is re-checked by the server."""
from kivy.metrics import dp
from kivymd.uix.boxlayout import MDBoxLayout
from kivymd.uix.selectioncontrol import MDCheckbox, MDSwitch

from .. import ui
from ..ui import app, column, label, row_card, run_bg, say, scroll_column
from .base import FormPage, ListPage, Page


def can(p):
    return app().perms.can(p)


# ---------------- generic CRUD driven by the server schema ----------------

def resource_page(name, title=None):
    pg = Page(title or name)
    st = {"schema": None, "page": 1, "q": ""}

    def on_show():
        pg.busy()
        run_bg(lambda: app().api.get("/r-schema/" + name), got_schema, lambda e: pg.message(ui.error_text(e), on_show), owner=pg)

    def got_schema(sc):
        st["schema"] = sc
        lp = ListPage(sc["title"], lambda q: app().api.get("/r/" + name, per_page=100, q=q or None), row, search=True,
                      actions=(("+ Add", add),) if (not sc.get("readonly") and can(sc["module"] + ".create")) else (), empty="No records.")
        st["lp"] = lp
        app().replace(pg, lp)

    def row(r):
        sc = st["schema"]
        lines = []
        for f in sc["fields"][1:5]:
            v = r.get(f["name"])
            lab = r.get(f["name"] + "_label") or v
            if lab not in (None, ""):
                lines.append("%s: %s" % (f["label"], lab))
        return row_card(str(r.get("_label") or r.get("name") or r.get("id")), lines, on_tap=lambda: actions(r), icon="folder-table")

    def actions(r):
        sc = st["schema"]
        opts = []
        if not sc.get("readonly") and can(sc["module"] + ".edit"):
            opts.append(("edit", "Edit"))
        if not sc.get("readonly") and can(sc["module"] + ".delete"):
            opts.append(("del", "Delete"))
        if name == "attendance_stations":
            opts.append(("qr", "Show station QR"))
        if not opts:
            ui.dialog(str(r.get("_label") or r["id"]), "\n".join("%s: %s" % (k, v) for k, v in r.items() if not k.startswith("_") and v not in (None, "")))
            return

        def pick(v, _):
            if v == "edit":
                run_bg(lambda: app().api.get("/r/%s/%s" % (name, r["id"])), lambda full: edit(full), owner=pg)
            elif v == "del":
                ui.confirm("Delete", "Delete this record?", lambda: run_bg(lambda: app().api.delete("/r/%s/%s" % (name, r["id"])), lambda _: (say("Deleted"), st["lp"].reload()), owner=pg), "Delete")
            elif v == "qr":
                app().push(station_qr_page(r))
        ui.choose("Actions", opts, pick)

    def add():
        app().push(FormPage("Add " + st["schema"]["title"], st["schema"]["fields"], {}, submit=lambda v: app().api.post("/r/" + name, v), on_done=lambda _: st["lp"].reload()))

    def edit(full):
        app().push(FormPage("Edit " + st["schema"]["title"], st["schema"]["fields"], full, submit=lambda v: app().api.put("/r/%s/%s" % (name, full["id"]), v), on_done=lambda _: st["lp"].reload()))
    pg.on_show = on_show
    return pg


def station_qr_page(station):
    from .teach import qr_texture
    from kivy.uix.image import Image
    pg = Page(station["name"])

    def show(res):
        pg.body.clear_widgets()
        sv, col = scroll_column()
        col.add_widget(label("Print this QR and fix it at the station. Radius: %s m." % station.get("radius_m", ""), "Body2", secondary=True))
        col.add_widget(Image(texture=qr_texture(res["payload"]), size_hint=(1, None), height=dp(320)))
        col.add_widget(ui.button("Replace code (old printout stops working)", replace, primary=False, size_hint_x=1))
        pg.body.add_widget(sv)

    def replace():
        ui.confirm("Replace code", "The printed QR will stop working immediately.", lambda: run_bg(lambda: app().api.post("/stations/%s/replace-code" % station["id"]), lambda _: pg.on_show(), owner=pg), "Replace")
    pg.on_show = lambda: (pg.busy(), run_bg(lambda: app().api.get("/stations/%s/qr" % station["id"]), show, lambda e: pg.message(ui.error_text(e)), owner=pg))
    return pg


# ---------------- users ----------------

PROFILE = {
    "student": [{"name": "reg_no", "label": "Registration no.", "t": "string", "req": True}, {"name": "program_id", "label": "Program", "t": "fk", "ref": "programs", "req": True},
                {"name": "admission_date", "label": "Admission date", "t": "date"}, {"name": "guardian_name", "label": "Guardian", "t": "string"}, {"name": "guardian_phone", "label": "Guardian phone", "t": "string"}],
    "teacher": [{"name": "employee_no", "label": "Employee no.", "t": "string", "req": True}, {"name": "department_id", "label": "Department", "t": "fk", "ref": "departments", "req": True},
                {"name": "designation", "label": "Designation", "t": "string"}, {"name": "qualification", "label": "Qualification", "t": "string"}],
    "coordinator": [{"name": "employee_no", "label": "Employee no.", "t": "string", "req": True}, {"name": "department_id", "label": "Department", "t": "fk", "ref": "departments"}, {"name": "designation", "label": "Designation", "t": "string"}],
}


def users_page(role):
    base = [{"name": "full_name", "label": "Full name", "t": "string", "req": True}, {"name": "username", "label": "Username", "t": "string", "req": True}, {"name": "email", "label": "Email", "t": "string"},
            {"name": "phone", "label": "Phone", "t": "string"}, {"name": "status", "label": "Status", "t": "enum", "values": ["active", "inactive"]}]

    def row(u):
        return row_card("%s  %s" % (u.get("code") or "", u["full_name"]), [u["username"], u.get("email")], on_tap=lambda: actions(u), icon="account", tag=str(u["status"]).upper())

    def actions(u):
        def pick(v, _):
            if v == "edit":
                run_bg(lambda: app().api.get("/users/%s" % u["id"]), lambda full: app().push(FormPage("Edit " + role, base + PROFILE[role], dict(full, **(full.get("profile") or {})),
                                                                                                     submit=lambda b: app().api.put("/users/%s" % u["id"], b), on_done=lambda _: p.reload())))
            elif v == "pw":
                ui.confirm("Reset password", "Generate a temporary password?", lambda: run_bg(lambda: app().api.post("/users/%s/reset-password" % u["id"]),
                                                                                         lambda r: ui.dialog("Temporary password", "%s\n\nShare it securely. The user must change it at next login." % r["temporary_password"])), "Reset")
            elif v == "rev":
                run_bg(lambda: app().api.post("/users/%s/revoke-sessions" % u["id"]), lambda r: say("All sessions signed out"))
        ui.choose(u["full_name"], [("edit", "Edit"), ("pw", "Reset password"), ("rev", "Sign out all devices")], pick)

    def add():
        def submit(v):
            v["role"] = role
            return app().api.post("/users", v)

        def done(res):
            if res.get("temporary_password"):
                ui.dialog("User created", "Temporary password:\n%s\n\nShown once. The user must change it at first login." % res["temporary_password"])
            p.reload()
        app().push(FormPage("Add " + role, base + PROFILE[role] + [{"name": "password", "label": "Password (blank = generate)", "t": "string", "password": True}], {"status": "active"}, submit=submit, on_done=done))
    p = ListPage(role.title() + "s", lambda q: app().api.get("/users", role=role, per_page=100, q=q or None), row, search=True,
                 actions=(("+ Add " + role, add),) if can(role + "s.create") or can(role + "s.manage") else (), empty="No users.")
    return p


# ---------------- operations ----------------

def broadcast_page():
    fields = [{"name": "audience", "label": "Audience", "t": "enum", "values": ["all", "students", "teachers", "coordinators"], "req": True}, {"name": "title", "label": "Title", "t": "string", "req": True},
              {"name": "body", "label": "Message", "t": "text", "req": True}]
    return FormPage("Send Notification", fields, {"audience": "all"}, submit=lambda v: app().api.post("/admin/notifications/broadcast", v), submit_text="Send")


def settings_page():
    pg = Page("System Settings")
    inputs = {}

    def show(res):
        s = res["settings"]
        pg.body.clear_widgets()
        sv, col = scroll_column()
        from kivymd.uix.textfield import MDTextField
        for k, v in s.items():
            tf = MDTextField(text=str(v), hint_text=k.replace("_", " "), mode="rectangle", size_hint_y=None)
            inputs[k] = (tf, str(v))
            col.add_widget(tf)

        def save():
            body = {k: tf.text for k, (tf, old) in inputs.items() if tf.text != old}
            if not body:
                say("No changes")
                return
            run_bg(lambda: app().api.put("/admin/settings", body), lambda r: say("Saved"), owner=pg)
        col.add_widget(ui.button("Save", save, size_hint_x=1))
        pg.body.add_widget(sv)
    pg.on_show = lambda: (pg.busy(), run_bg(lambda: app().api.get("/admin/settings"), show, lambda e: pg.message(ui.error_text(e)), owner=pg))
    return pg


def audit_page():
    def row(a):
        return row_card("%s  %s" % (a["action"], a.get("entity") or ""), [a.get("full_name") or a.get("user_id"), a["created_at"], a.get("ip")], icon="text-box-search")
    return ListPage("Audit Logs", lambda q: app().api.get("/admin/audit", per_page=100), row, empty="No entries.")


def devices_page():
    def row(d):
        def act():
            blocked = d["status"] == "blocked"
            ui.confirm("Device", ("Unblock" if blocked else "Block") + " this device?", lambda: run_bg(lambda: app().api.post("/admin/devices/%s/%s" % (d["id"], "unblock" if blocked else "block")), lambda r: p.reload()), "Yes")
        return row_card("%s - %s" % (d.get("full_name") or d.get("username"), d.get("name") or d["device_uid"][:10]), ["App %s   Last seen %s" % (d.get("app_version"), d.get("last_seen_at"))], on_tap=act, icon="cellphone-lock", tag=d["status"].upper())
    p = ListPage("Devices", lambda q: app().api.get("/admin/devices"), row, empty="No devices.")
    return p


def backups_page():
    def row(b):
        return row_card(b["file"], ["%d KB   %s" % (b["size"] // 1024, b.get("created_at", ""))], icon="database-export")
    p = ListPage("Backups", lambda q: app().api.get("/admin/backups"), row, empty="No backups yet. Download them from the web panel.",
                 actions=(("Create backup now", lambda: run_bg(lambda: app().api.post("/admin/backups"), lambda r: (say("Backup created"), p.reload()))),) if can("backup.create") else ())
    return p


def apk_versions_page():
    def row(v):
        def act():
            opts = []
            if v["status"] != "published" and can("app_versions.edit"):
                opts.append(("publish", "Publish"))
            if v["status"] == "published" and can("app_versions.edit"):
                opts.append(("withdraw", "Withdraw"))
            if not opts:
                return
            ui.choose("v" + v["version_name"], opts, lambda a, _: run_bg(lambda: app().api.post("/admin/app-versions/%s/%s" % (v["id"], a)), lambda r: (say("Done"), p.reload())))
        return row_card("v%s  (code %s)" % (v["version_name"], v["version_code"]), [(v.get("release_notes") or "")[:80], "%.1f MB%s" % ((v.get("size_bytes") or 0) / 1048576, "  MANDATORY" if int(v.get("is_mandatory") or 0) else "")], on_tap=act, icon="android", tag=v["status"].upper())
    p = ListPage("APK Versions", lambda q: app().api.get("/admin/app-versions"), row, empty="No versions. Upload APKs from the web admin panel.")
    return p


def leaves_admin_page():
    def row(l):
        def act():
            if l["status"] != "pending":
                return
            ui.choose("%s: %s → %s" % (l["full_name"], l["from_date"], l["to_date"]), [("approved", "Approve"), ("rejected", "Reject")], lambda d, _: run_bg(lambda: app().api.post("/leaves/%s/decide" % l["id"], {"decision": d}), lambda r: p.reload()))
        return row_card("%s (%s)" % (l["full_name"], l["role"]), ["%s → %s" % (l["from_date"], l["to_date"]), l["reason"]], on_tap=act, icon="calendar-check", tag=str(l["status"]).upper())
    p = ListPage("Leave Requests", lambda q: app().api.get("/leaves", scope="all"), row, empty="No requests.")
    return p


def fees_admin_page():
    def row(v):
        c = v["calc"]
        def act():
            def pay():
                app().push(FormPage("Record payment", [{"name": "amount", "label": "Amount", "t": "decimal", "req": True}, {"name": "method", "label": "Method", "t": "enum", "values": ["cash", "bank", "online", "other"]},
                                                       {"name": "reference", "label": "Reference", "t": "string"}], {"method": "cash"}, submit=lambda b: app().api.post("/fees/vouchers/%s/payments" % v["id"], b), on_done=lambda _: p.reload()))
            ui.choose(v["voucher_no"], [("pay", "Record payment")], lambda a, _: pay())
        return row_card("%s  %s" % (v["reg_no"], v["full_name"]), ["%s (%s)" % (v["title"], v["voucher_no"]), "Total %s  Paid %s  Outstanding %s" % (c["total"], c["paid"], c["outstanding"])], on_tap=act, icon="cash", tag=v["status"].upper())
    p = ListPage("Fee Vouchers", lambda q: app().api.get("/fees/vouchers", per_page=100, q=q or None), row, search=True, empty="No vouchers.")
    return p


def results_admin_page():
    def row(e):
        def act():
            ui.choose(e["name"], [("publish-results", "Publish results"), ("unpublish-results", "Unpublish results")], lambda a, _: run_bg(lambda: app().api.post("/examinations/%s/%s" % (e["id"], a)), lambda r: (say("Done"), p.reload())))
        return row_card(e["name"], [e.get("exam_type")], on_tap=act, icon="school", tag=str(e.get("results_published") and "PUBLISHED" or "DRAFT"))
    p = ListPage("Results", lambda q: app().api.get("/r/examinations", per_page=100), row, empty="No examinations.")
    return p


def teacher_attendance_admin_page():
    def row(r):
        return row_card("%s  %s" % (r["attendance_date"], r.get("teacher_name") or r.get("full_name") or ""), ["In %s  Out %s" % ((r["check_in_time"] or "-")[-8:-3], (r["check_out_time"] or "-")[-8:-3]), r.get("station"), r.get("flags")], icon="clock-check", tag=str(r["verification_status"]).upper())
    return ListPage("Teacher Attendance", lambda q: app().api.get("/teacher-attendance", per_page=100), row, empty="No records.")


def reports_page():
    pg = Page("Reports")

    def build():
        pg.body.clear_widgets()
        sv, col = scroll_column()
        col.add_widget(row_card("Student attendance (by class)", ["Percentages, late and absent counts"], on_tap=pick_class, icon="chart-bar"))
        col.add_widget(row_card("Teacher workload", ["Courses and hours per week"], on_tap=lambda: show("teacher-workload", "Teacher workload"), icon="human-male-board"))
        col.add_widget(row_card("Teacher attendance (this month)", ["Days present, late, flagged"], on_tap=lambda: show("teacher-attendance", "Teacher attendance"), icon="clock-check"))
        col.add_widget(row_card("Fees", ["Billed, paid and outstanding per student"], on_tap=lambda: show("fees", "Fee report"), icon="cash"))
        col.add_widget(label("CSV / Excel / PDF exports are available in the web admin panel.", "Caption", secondary=True))
        pg.body.add_widget(sv)

    def pick_class():
        def got(rows):
            ui.choose("Class", rows, lambda cid, lab: show("attendance", "Attendance - " + lab, class_id=cid))
        run_bg(lambda: [(r["id"], r["label"]) for r in app().api.get("/lookup/classes")["data"]], got, owner=pg)

    def show(kind, title, **params):
        def fetch(q):
            res = app().api.get("/reports/" + kind, **params)
            return {"data": [dict(zip(res["headers"], r)) for r in res["rows"]], "headers": res["headers"]}

        def row(r):
            keys = list(r.keys())
            return row_card(str(r[keys[1]] if len(keys) > 1 else r[keys[0]]), ["%s: %s" % (k, r[k]) for k in keys if k != keys[1] and r[k] not in (None, "")][:5], icon="chart-bar")
        app().push(ListPage(title, fetch, row, empty="No data."))
    pg.on_show = build
    return pg


def timetable_manager_page():
    def row(t):
        return row_card(t["name"], ["%s %s" % (t["class_name"], t.get("section_name") or ""), "Version %s" % t["version"]], on_tap=lambda: app().push(timetable_detail(t["id"])), icon="calendar-edit", tag=t["status"].upper())
    return ListPage("Timetables", lambda q: app().api.get("/timetables"), row, empty="No timetables. Create from the web panel for the drag-friendly grid.")


def timetable_detail(tid):
    days = ["", "Mon", "Tue", "Wed", "Thu", "Fri", "Sat", "Sun"]

    def fetch(q):
        t = app().api.get("/timetables/%s" % tid)
        return {"data": t["entries"], "t": t}

    def row(e):
        return row_card("%s %s-%s  %s" % (days[int(e["day_of_week"])], e["start_time"][:5], e["end_time"][:5], e["subject_name"]), [e["teacher_name"], "Room: %s" % (e.get("room_name") or "-")], icon="clock-outline",
                        on_tap=(lambda: ui.confirm("Remove lecture", "Remove this lecture?", lambda: run_bg(lambda: app().api.delete("/timetable-entries/%s" % e["id"]), lambda r: p.reload()), "Remove")) if can("timetable.edit") else None)

    def add():
        fields = [{"name": "day_of_week", "label": "Day (1=Mon)", "t": "int", "req": True, "min": 1, "max": 7}, {"name": "period_id", "label": "Period", "t": "fk", "ref": "time_periods"},
                  {"name": "course_id", "label": "Course", "t": "fk", "ref": "courses", "req": True}, {"name": "teacher_id", "label": "Teacher", "t": "fk", "ref": "teachers", "req": True},
                  {"name": "classroom_id", "label": "Room", "t": "fk", "ref": "classrooms"}]

        def submit(v):
            try:
                return app().api.post("/timetables/%s/entries" % tid, v)
            except Exception as e:  # noqa: BLE001
                d = getattr(e, "details", {}) or {}
                if d.get("conflicts"):
                    raise RuntimeError("Conflict: " + " | ".join(c["message"] for c in d["conflicts"]))
                raise
        app().push(FormPage("Add lecture", fields, {}, submit=submit, on_done=lambda _: p.reload()))

    def publish():
        ui.confirm("Publish", "Publish and notify students and teachers?", lambda: run_bg(lambda: app().api.post("/timetables/%s/publish" % tid), lambda r: (say("Published"), p.reload())), "Publish")
    acts = []
    if can("timetable.create"):
        acts.append(("+ Lecture", add))
    if can("timetable.publish"):
        acts.append(("Publish", publish))
    p = ListPage("Timetable", fetch, row, actions=tuple(acts), empty="No lectures yet.")
    return p


# ---------------- permissions (Super Admin) ----------------

def permissions_page():
    pg = Page("Roles & Permissions")

    def on_show():
        pg.busy()

        def fetch():
            return {"roles": app().api.get("/admin/roles")["data"], "profiles": app().api.get("/admin/profiles")["data"]}
        run_bg(fetch, show, lambda e: pg.message(ui.error_text(e), on_show), owner=pg)

    def show(res):
        pg.body.clear_widgets()
        sv, col = scroll_column()
        col.add_widget(label("Roles", "Subtitle1", bold=True))
        for r in res["roles"]:
            if r["code"] != "super_admin":
                col.add_widget(row_card(r["name"], ["Tap to edit module and action permissions"], on_tap=lambda r=r: app().push(matrix_page("role", r["id"], r["name"])), icon="shield-key"))
        col.add_widget(label("Permission profiles", "Subtitle1", bold=True))
        for pr in res["profiles"]:
            col.add_widget(row_card(pr["name"], ["%s users" % pr["users"], pr.get("description")], on_tap=lambda pr=pr: app().push(matrix_page("profile", pr["id"], pr["name"])), icon="account-key"))
        col.add_widget(label("Per-user overrides and new profiles: use the web admin panel.", "Caption", secondary=True))
        pg.body.add_widget(sv)
    pg.on_show = on_show
    return pg


def matrix_page(target, tid, name):
    pg = Page("Permissions: " + name)
    state = {}

    def load():
        pg.busy()

        def fetch():
            return {"cat": app().api.get("/admin/permissions/catalog"), "raw": app().api.get("/admin/permissions/%s/%s" % (target, tid))}
        run_bg(fetch, show, lambda e: pg.message(ui.error_text(e), load), owner=pg)

    def show(res):
        cat, raw = res["cat"], res["raw"]
        state.clear()
        pg.body.clear_widgets()
        sv, col = scroll_column(8)
        col.add_widget(label("Switch OFF a module to hide it entirely. Tick the actions allowed. Changes apply on the user's next request.", "Caption", secondary=True))
        for m in cat["modules"]:
            card = column(padding=dp(8))
            head = MDBoxLayout(size_hint_y=None, height=dp(44))
            head.add_widget(label(m["name"], "Subtitle1", bold=True, size_hint_x=.8))
            sw = MDSwitch(active=bool(raw["modules"].get(m["code"])))
            head.add_widget(sw)
            card.add_widget(head)
            boxes = {}
            grid = column()
            for a in cat["actions"]:
                r = MDBoxLayout(size_hint_y=None, height=dp(34))
                cb = MDCheckbox(active=bool(raw["permissions"].get(m["code"] + "." + a)), size_hint=(None, None), size=(dp(34), dp(34)))
                r.add_widget(cb)
                r.add_widget(label(a, "Body2"))
                boxes[a] = cb
                grid.add_widget(r)
            card.add_widget(grid)
            state[m["code"]] = (sw, boxes)
            col.add_widget(card)

        def save():
            body = {"modules": {}, "permissions": {}}
            for code, (sw, boxes) in state.items():
                body["modules"][code] = bool(sw.active)
                for a, cb in boxes.items():
                    body["permissions"][code + "." + a] = bool(cb.active)
            run_bg(lambda: app().api.put("/admin/permissions/%s/%s" % (target, tid), body), lambda r: say("Permissions saved"), owner=pg)
        col.add_widget(ui.button("Save permissions", save, size_hint_x=1))
        pg.body.add_widget(sv)
    pg.on_show = load
    return pg
