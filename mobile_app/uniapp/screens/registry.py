"""Maps server-driven menu 'screen' keys to page factories. Unknown keys show a friendly message (older APK, newer server)."""
from . import admin, auth, home, learn, teach
from .base import Page


def _unknown(key):
    p = Page("Not available")
    p.on_show = lambda: p.message("'%s' is not available in this version of the app. Please update the app." % key)
    return p


FACTORIES = {
    "notifications": lambda a: home.notifications_page(),
    "profile": lambda a: home.profile_page(),
    "password": lambda a: auth.change_password_page(),
    # student
    "my_timetable": lambda a: learn.timetable_page(),
    "scan_attendance": lambda a: learn.scan_attendance_page(),
    "my_attendance": lambda a: learn.my_attendance_page(),
    "assignments": lambda a: learn.assignments_page(),
    "materials": lambda a: learn.materials_page(),
    "exams_schedule": lambda a: learn.exams_schedule_page(),
    "results": lambda a: learn.results_page(),
    "fees": lambda a: learn.fees_page(),
    "leaves": lambda a: learn.leaves_page(),
    # teacher
    "teacher_courses": lambda a: teach.teacher_courses_page(),
    "station_scan": lambda a: teach.station_scan_page(),
    "my_teacher_attendance": lambda a: teach.my_teacher_attendance_page(),
    "marks": lambda a: teach.marks_page(),
    # management
    "users": lambda a: admin.users_page(a),
    "resource": lambda a: admin.resource_page(a),
    "timetable_manager": lambda a: admin.timetable_manager_page(),
    "reports": lambda a: admin.reports_page(),
    "teacher_attendance_admin": lambda a: admin.teacher_attendance_admin_page(),
    "results_admin": lambda a: admin.results_admin_page(),
    "fees_admin": lambda a: admin.fees_admin_page(),
    "leaves_admin": lambda a: admin.leaves_admin_page(),
    "broadcast": lambda a: admin.broadcast_page(),
    "devices": lambda a: admin.devices_page(),
    "backups": lambda a: admin.backups_page(),
    "settings": lambda a: admin.settings_page(),
    "audit": lambda a: admin.audit_page(),
    "apk_versions": lambda a: admin.apk_versions_page(),
    "permissions": lambda a: admin.permissions_page(),
}


def build(key):
    name, _, arg = key.partition(":")
    f = FACTORIES.get(name)
    return f(arg) if f else _unknown(key)
