import os

from kivy.clock import Clock
from kivy.core.window import Window
from kivy.metrics import dp
from kivymd.app import MDApp
from kivymd.uix.screen import MDScreen
from kivymd.uix.screenmanager import MDScreenManager
from kivymd.uix.spinner import MDSpinner

from . import config, device, push, ui, updater, version
from .api import Api, ApiError
from .perms import Perms
from .screens import auth, registry
from .screens.home import HomePage
from .store import Cache, JsonFile
from .ui import column, label, run_bg, say


class UniApp(MDApp):
    title = "University"

    def build(self):
        self.theme_cls.primary_palette = "Indigo"
        self.theme_cls.accent_palette = "Teal"
        self.theme_cls.theme_style = "Light"
        os.makedirs(self.user_data_dir, exist_ok=True)
        self.store = JsonFile(os.path.join(self.user_data_dir, "app_state.json"))
        self.cache = Cache(JsonFile(os.path.join(self.user_data_dir, "offline_cache.json")))
        self.version_name = version.VERSION_NAME
        self.device_id = device.device_id(self.store)
        url = self.store.get("server_url") or config.default_server_url()
        self.api = Api(url, self.store, device.device_info(self.store))
        self.api.on_perm_version = lambda v: Clock.schedule_once(lambda dt: self.refresh_bootstrap(), 0)
        self.api.on_session_expired = lambda: Clock.schedule_once(lambda dt: self.session_expired(), 0)
        self.user = None
        self.perms = Perms()
        self.menu = []
        self.settings = {}
        self.offline = False
        self.home = None
        self.sm = MDScreenManager()
        self.stack = []
        Window.bind(on_keyboard=self._on_key)
        self.show_splash()
        return self.sm

    def on_start(self):
        if self.store.get("refresh_token"):
            self.resume()
        else:
            self.show_login()

    # ---------- navigation ----------
    def _show(self, screen):
        self.sm.add_widget(screen)
        self.sm.current = screen.name

    def push(self, screen):
        self.stack.append(screen)
        self._show(screen)

    def open(self, key, title=None):
        self.push(registry.build(key))

    def replace(self, old, new):
        if old in self.stack:
            self.stack[self.stack.index(old)] = new
        else:
            self.stack.append(new)
        self._show(new)
        Clock.schedule_once(lambda dt: self._drop(old), 0.3)

    def _drop(self, scr):
        if scr in self.sm.children or scr.parent is self.sm:
            try:
                scr.destroy() if hasattr(scr, "destroy") else None
                self.sm.remove_widget(scr)
            except Exception:
                pass

    def pop(self):
        if len(self.stack) <= 1:
            return False
        top = self.stack.pop()
        self.sm.current = self.stack[-1].name
        Clock.schedule_once(lambda dt: self._drop(top), 0.3)
        return True

    def reset(self, screen):
        old = list(self.stack)
        self.stack = [screen]
        self._show(screen)
        for s in old:
            Clock.schedule_once(lambda dt, s=s: self._drop(s), 0.3)

    def _on_key(self, window, key, *a):
        if key == 27:  # Android back button
            if not self.pop():
                return False
            return True
        return False

    # ---------- session ----------
    def show_splash(self):
        s = MDScreen(name="splash")
        s.alive = True
        box = column(padding=dp(60), pos_hint={"center_y": .5})
        box.add_widget(MDSpinner(size_hint=(None, None), size=(dp(44), dp(44)), pos_hint={"center_x": .5}))
        box.add_widget(label("Loading…", halign="center", secondary=True))
        s.add_widget(box)
        self.stack = [s]
        self._show(s)

    def show_login(self, message=None):
        page = auth.LoginPage()
        if message:
            page.err.text = message
        self.reset(page)

    def set_server(self, url):
        self.store.set("server_url", url)
        self.api.base_url = url

    def resume(self):
        def work():
            try:
                self.api.restore()
            except ApiError:
                pass
            if not self.api.access:
                if self.store.get("refresh_token") and self.store.get("last_user"):
                    return "offline"
                return "login"
            return self._fetch_boot()

        def ok(res):
            if res == "login":
                self.show_login()
            elif res == "offline":
                self.use_cached_boot()
            else:
                self.apply_boot(res)
        run_bg(work, ok, lambda e: self.use_cached_boot() if getattr(e, "is_network", False) else self.show_login(ui.error_text(e)))

    def _fetch_boot(self):
        return self.api.get("/me/bootstrap")

    def use_cached_boot(self):
        last = self.store.get("last_user")
        boot = self.cache.get(last["id"], "bootstrap") if last else None
        if not boot:
            self.show_login("No internet connection.")
            return
        self.offline = True
        self.apply_boot(boot, cached=True)

    def after_login(self, user):
        self.store.set("last_user", {"id": user["id"]})
        self.offline = False
        run_bg(self._fetch_boot, lambda boot: (self.apply_boot(boot), self.post_login(user)), lambda e: self.show_login(ui.error_text(e)))

    def apply_boot(self, boot, cached=False):
        self.user = boot["user"]
        self.perms = Perms(boot["permissions"], self.user["role"] == "super_admin")
        self.menu = boot["menu"]
        self.settings = boot.get("settings", {})
        self.store.set("last_user", {"id": self.user["id"]})
        if not cached:
            self.offline = False
            self.cache.put(self.user["id"], "bootstrap", boot)
        self.home = HomePage()
        self.reset(self.home)
        if not cached:
            self.check_update()
            if int(self.user.get("must_change_password") or 0):
                self.push(auth.change_password_page(force=True))
                ui.dialog("Password change required", "Please set a new password to continue.")

    def post_login(self, user):
        def got(token):
            run_bg(lambda: self.api.put("/me/device", {"fcm_token": token, "app_version": version.VERSION_NAME}), None, lambda e: None)
        push.fetch_token(lambda t: Clock.schedule_once(lambda dt: got(t), 0))

    def refresh_bootstrap(self):
        """Permissions changed on the server -> refresh menu without re-login."""
        if not self.user:
            return

        def ok(boot):
            self.apply_boot_quiet(boot)
        run_bg(self._fetch_boot, ok, lambda e: None)

    def apply_boot_quiet(self, boot):
        self.user = boot["user"]
        self.perms = Perms(boot["permissions"], self.user["role"] == "super_admin")
        self.menu = boot["menu"]
        self.settings = boot.get("settings", {})
        self.cache.put(self.user["id"], "bootstrap", boot)
        if self.home is not None:
            self.home.render()
        say("Your permissions were updated")

    def session_expired(self):
        if self.user is None:
            return
        self.user = None
        self.store.delete("refresh_token")
        self.show_login("Your session has ended. Please sign in again.")

    def logout(self):
        uid = self.user["id"] if self.user else None
        run_bg(lambda: self.api.logout(), None, lambda e: None)
        self.store.delete("refresh_token")
        self.store.delete("last_user")
        if uid:
            self.cache.purge_user(uid)
        self.user = None
        self.menu = []
        self.show_login()

    # ---------- updates ----------
    def check_update(self, manual=False):
        def ok(info):
            if self.home is not None:
                self.home.set_update(info)
            if info and info.get("mandatory"):
                ui.dialog("Update required", "Version %s must be installed to continue." % info["latest"]["version_name"], buttons=(("Download", lambda: self.download_update(info)),))
            elif manual:
                say("Update available" if info else "You have the latest version")
        run_bg(lambda: updater.check(self.api), ok, (lambda e: say(ui.error_text(e))) if manual else (lambda e: None))

    def download_update(self, info):
        lat = info["latest"]
        ui.confirm("Download update", "Version %s (%.1f MB). The file opens in your browser; tap it when finished to install over the current app. Your login and data are kept." % (lat["version_name"], (lat.get("size_bytes") or 0) / 1048576),
                   lambda: updater.open_in_browser(updater.download_url(self.api, info)), "Download")
