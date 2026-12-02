from kivy.metrics import dp
from kivymd.uix.boxlayout import MDBoxLayout
from kivymd.uix.button import MDIconButton
from kivymd.uix.card import MDCard
from kivymd.uix.label import MDLabel
from kivymd.uix.screen import MDScreen
from kivymd.uix.textfield import MDTextField

from .. import config, ui
from ..ui import app, column, label, run_bg, say, scroll_column
from .base import FormPage


class LoginPage(MDScreen):
    def __init__(self, **kw):
        super().__init__(name="login", **kw)
        self.alive = True
        sv, col = scroll_column(24)
        col.add_widget(self.header())
        col.add_widget(ui.spacer(12))
        form = MDCard(orientation="vertical", adaptive_height=True, padding=dp(18), spacing=dp(12), radius=[dp(24)], elevation=4,
                      md_bg_color=app().theme_cls.bg_light)
        form.add_widget(label("Sign in", "H6", bold=True))
        self.user = MDTextField(hint_text="Username", mode="rectangle", size_hint_y=None, write_tab=False)
        self.pw = MDTextField(hint_text="Password", mode="rectangle", password=True, size_hint_y=None, write_tab=False)
        form.add_widget(self.user)
        form.add_widget(self.pw)
        self.err = label("", "Body2", halign="center")
        self.err.theme_text_color = "Error"
        form.add_widget(self.err)
        self.btn = ui.button("Sign in", self.do_login, size_hint_x=1)
        form.add_widget(self.btn)
        col.add_widget(form)
        srv = MDBoxLayout(size_hint_y=None, height=dp(48))
        self.srv_lbl = label(self._server_text(), "Caption", secondary=True)
        srv.add_widget(self.srv_lbl)
        gear = MDIconButton(icon="cog")
        gear.bind(on_release=lambda *_: self.server_dialog())
        srv.add_widget(gear)
        col.add_widget(srv)
        ver = label("v" + app().version_name, "Caption", secondary=True, halign="center")
        col.add_widget(ver)
        self.add_widget(sv)

    def header(self):
        box = ui.Gradient((0.31, 0.27, 0.90, 1), (0.60, 0.36, 0.96, 1), radius=28, orientation="vertical", size_hint_y=None, height=dp(190),
                          padding=dp(20), spacing=dp(6))
        ico = ui.centered_icon("school", 64, (1, 1, 1, 1))
        ico.size_hint_y = None
        ico.height = dp(72)
        box.add_widget(ico)
        self.title_lbl = MDLabel(text="[b]%s[/b]" % ui.esc(app().settings.get("institution_name", "University")), markup=True, font_style="H5", halign="center",
                                 theme_text_color="Custom", text_color=(1, 1, 1, 1), adaptive_height=True)
        box.add_widget(self.title_lbl)
        box.add_widget(MDLabel(text="Welcome - sign in to continue", font_style="Body2", halign="center", theme_text_color="Custom",
                               text_color=(1, 1, 1, .85), adaptive_height=True))
        return box

    def destroy(self):
        self.alive = False

    def _server_text(self):
        return "Server: " + app().api.base_url

    def server_dialog(self):
        tf = MDTextField(text=app().api.base_url, hint_text="Server address (https://…)", size_hint_y=None, height=dp(60))

        def save():
            try:
                url = config.normalize_server_url(tf.text)
            except ValueError as e:
                say(e)
                return
            app().set_server(url)
            self.srv_lbl.text = self._server_text()
        ui.dialog("Server address", content=tf, buttons=(("Cancel", None), ("Save", save)))

    def do_login(self):
        u, p = self.user.text.strip(), self.pw.text
        if not u or not p:
            self.err.text = "Enter username and password"
            return
        self.err.text = ""
        self.btn.disabled = True

        def fail(e):
            self.btn.disabled = False
            self.err.text = ui.error_text(e)

        def ok(res):
            self.btn.disabled = False
            self.pw.text = ""
            app().after_login(res["user"])
        run_bg(lambda: app().api.login(u, p), ok, fail, owner=self)


def change_password_page(force=False):
    fields = [
        {"name": "current_password", "label": "Current password", "t": "string", "req": True, "password": True},
        {"name": "new_password", "label": "New password (10+ chars, upper, lower, digit)", "t": "string", "req": True, "password": True},
    ]

    def submit(v):
        return app().api.post("/auth/change-password", v)

    def done(_):
        if force:
            app().user["must_change_password"] = 0
    return FormPage("Change password", fields, submit=submit, on_done=done, submit_text="Change password")
