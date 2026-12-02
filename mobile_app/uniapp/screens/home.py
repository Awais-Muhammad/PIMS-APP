from kivy.metrics import dp
from kivymd.uix.boxlayout import MDBoxLayout
from kivymd.uix.card import MDCard
from kivymd.uix.gridlayout import MDGridLayout
from kivymd.uix.label import MDIcon, MDLabel
from kivymd.uix.screen import MDScreen

from .. import ui, updater
from ..ui import app, column, label, row_card, run_bg, say, scroll_column
from .base import ListPage, Page


class HomePage(MDScreen):
    def __init__(self, **kw):
        super().__init__(name="home", **kw)
        self.alive = True
        from kivymd.uix.toolbar import MDTopAppBar
        root = MDBoxLayout(orientation="vertical")
        self.bar = MDTopAppBar(title=app().settings.get("institution_name", "University"), elevation=2, left_action_items=[],
                               right_action_items=[["bell-outline", lambda *_: app().open("notifications")], ["dots-vertical", lambda *_: self.more()]])
        root.add_widget(self.bar)
        self.body = MDBoxLayout(orientation="vertical")
        root.add_widget(self.body)
        self.add_widget(root)
        self.update_info = None
        self.render()

    def destroy(self):
        self.alive = False

    def on_enter(self, *a):
        self.refresh_unread()

    def refresh_unread(self):
        run_bg(lambda: app().api.get("/notifications", per_page=1, unread=1), self._unread, lambda e: None, owner=self)

    def _unread(self, res):
        n = (res.get("meta") or {}).get("unread", 0)
        self.bar.right_action_items = [["bell-badge" if n else "bell-outline", lambda *_: app().open("notifications")], ["dots-vertical", lambda *_: self.more()]]

    def more(self):
        opts = [("profile", "My profile"), ("password", "Change password"), ("update", "Check for updates"), ("logout", "Sign out")]

        def pick(v, _):
            if v == "profile":
                app().open("profile")
            elif v == "password":
                app().open("password")
            elif v == "update":
                app().check_update(manual=True)
            else:
                app().logout()
        ui.choose(app().user["full_name"], opts, pick)

    def set_update(self, info):
        self.update_info = info
        self.render()

    def render(self):
        self.body.clear_widgets()
        sv, col = scroll_column()
        u = app().user
        col.add_widget(self.banner(u))
        col.add_widget(ui.spacer(4))
        if app().offline:
            col.add_widget(label("Offline mode - showing saved data. Some features need internet.", "Caption", secondary=True))
        if self.update_info:
            lat = self.update_info["latest"]
            col.add_widget(row_card("Update available: v%s" % lat["version_name"], [lat.get("release_notes") or "", "Required" if self.update_info.get("mandatory") else "Tap to download"],
                                    on_tap=lambda: app().download_update(self.update_info), icon="update"))
        grid = MDGridLayout(cols=2, adaptive_height=True, spacing=dp(14))
        for i, item in enumerate(app().menu):
            grid.add_widget(self.tile(item, i))
        col.add_widget(grid)
        if not app().menu:
            col.add_widget(label("No modules are enabled for your account yet. Contact the administrator.", secondary=True))
        self.body.add_widget(sv)

    def banner(self, u):
        box = ui.Gradient((0.31, 0.27, 0.90, 1), (0.60, 0.36, 0.96, 1), radius=24, horizontal=True, orientation="vertical",
                          size_hint_y=None, height=dp(112), padding=dp(20), spacing=dp(4))
        white = (1, 1, 1, 1)
        box.add_widget(MDLabel(text="Welcome back,", font_style="Caption", theme_text_color="Custom", text_color=(1, 1, 1, .8), adaptive_height=True))
        box.add_widget(MDLabel(text="[b]%s[/b]" % ui.esc(u["full_name"]), markup=True, font_style="H5", theme_text_color="Custom", text_color=white, adaptive_height=True))
        box.add_widget(MDLabel(text=u["role"].replace("_", " ").title(), font_style="Subtitle2", theme_text_color="Custom", text_color=(1, 1, 1, .9), adaptive_height=True))
        return box

    def tile(self, item, idx=0):
        color = ui.PALETTE[idx % len(ui.PALETTE)]
        card = MDCard(orientation="vertical", size_hint_y=None, height=dp(124), padding=dp(12), spacing=dp(8), radius=[dp(22)], elevation=4,
                      ripple_behavior=True, md_bg_color=app().theme_cls.bg_light)
        badge = ui.icon_badge(item.get("icon", ""), color, 52)
        badge.pos_hint = {"center_x": .5}
        card.add_widget(badge)
        card.add_widget(label(item["title"], "Caption", bold=True, halign="center"))
        card.bind(on_release=lambda *_: app().open(item["screen"], title=item["title"]))
        return card


def notifications_page():
    def fetch(q):
        return app().api.get("/notifications", per_page=50)

    def row(n):
        def tap():
            if not int(n["is_read"]):
                run_bg(lambda: app().api.post("/notifications/%s/read" % n["id"]), None, lambda e: None)
            ui.dialog(n["title"], n["body"])
        return row_card(("• " if not int(n["is_read"]) else "") + n["title"], [n["body"][:120], n["created_at"]], on_tap=tap, icon="bell")
    p = ListPage("Notifications", fetch, row, empty="No notifications.", actions=(("Mark all read", lambda: run_bg(lambda: app().api.post("/notifications/read-all"), lambda r: (say("Done"), p.reload()))),))
    return p


def profile_page():
    p = Page("My profile")

    def show(res):
        p.body.clear_widgets()
        sv, col = scroll_column()
        for k in ("full_name", "username", "email", "phone", "role"):
            if res.get(k):
                col.add_widget(label(k.replace("_", " ").title(), "Caption", secondary=True))
                col.add_widget(label(res[k], "Subtitle1"))
        for k, v in (res.get("profile") or {}).items():
            if v:
                col.add_widget(label(k.replace("_", " ").title(), "Caption", secondary=True))
                col.add_widget(label(v, "Subtitle1"))
        enr = res.get("enrollment")
        if isinstance(enr, dict):
            for k, v in enr.items():
                if v and not k.endswith("_id") and k != "id":
                    col.add_widget(label(k.replace("_", " ").title(), "Caption", secondary=True))
                    col.add_widget(label(v, "Subtitle1"))
        p.body.add_widget(sv)
    p.on_show = lambda: (p.busy(), run_bg(lambda: app().api.get("/me/profile"), show, lambda e: p.message(ui.error_text(e), p.on_show), owner=p))
    return p
