import itertools

from kivy.metrics import dp
from kivymd.uix.boxlayout import MDBoxLayout
from kivymd.uix.screen import MDScreen
from kivymd.uix.spinner import MDSpinner
from kivymd.uix.textfield import MDTextField
from kivymd.uix.toolbar import MDTopAppBar

from .. import geo, scanner, ui
from ..ui import app, column, label, row_card, run_bg, say, scroll_column

_ids = itertools.count(1)


class Page(MDScreen):
    """Screen with a toolbar and a back arrow. Subclasses fill self.body and override on_show()."""
    def __init__(self, title, **kw):
        super().__init__(name="p%d" % next(_ids), **kw)
        self.alive = True
        self._shown = False
        root = MDBoxLayout(orientation="vertical")
        self.bar = MDTopAppBar(title=title, elevation=2, left_action_items=[["arrow-left", lambda *_: app().pop()]],
                               right_action_items=[])
        root.add_widget(self.bar)
        self.body = MDBoxLayout(orientation="vertical")
        root.add_widget(self.body)
        self.add_widget(root)

    def on_enter(self, *a):
        if not self._shown:
            self._shown = True
            self.on_show()

    def on_show(self):
        pass

    def destroy(self):
        self.alive = False

    def set_title(self, t):
        self.bar.title = t

    def busy(self, text="Loading…"):
        self.body.clear_widgets()
        box = MDBoxLayout(orientation="vertical", spacing=dp(16), padding=dp(40))
        box.add_widget(MDSpinner(size_hint=(None, None), size=(dp(40), dp(40)), pos_hint={"center_x": .5}))
        box.add_widget(label(text, halign="center", secondary=True))
        self.body.add_widget(box)

    def message(self, text, retry=None):
        self.body.clear_widgets()
        box = column(padding=dp(24), spacing=dp(16), pos_hint={"center_y": .5})
        box.add_widget(label(text, halign="center", secondary=True))
        if retry:
            box.add_widget(ui.button("Retry", retry, pos_hint={"center_x": .5}))
        self.body.add_widget(box)


class ListPage(Page):
    """Fetch -> list of cards. fetch(query) runs in a worker thread and returns a list or {'data': [...]}.
    row(item) returns a widget. cache_key enables an offline copy (NON-sensitive data only)."""

    def __init__(self, title, fetch, row, empty="Nothing here yet.", search=False, actions=(), cache_key=None, header=None, **kw):
        super().__init__(title, **kw)
        self.bar.right_action_items = [["refresh", lambda *_: self.reload()]]
        self.fetch, self.row, self.empty, self.search, self.cache_key, self.header = fetch, row, empty, search, cache_key, header
        self.actions = actions
        self.query = ""

    def on_show(self):
        self.reload()

    def reload(self):
        self.busy()
        q = self.query
        run_bg(lambda: self.fetch(q), self._loaded, self._failed, owner=self)

    def _items(self, res):
        return res.get("data", []) if isinstance(res, dict) else res

    def _failed(self, e):
        if getattr(e, "is_network", False) and self.cache_key and app().user:
            cached = app().cache.get(app().user["id"], self.cache_key)
            if cached is not None:
                age = app().cache.age(app().user["id"], self.cache_key) or 0
                self._render(cached, "Offline copy from %d min ago" % (age // 60))
                return
        self.message(ui.error_text(e), self.reload)

    def _loaded(self, res):
        items = self._items(res)
        if self.cache_key and app().user:
            try:
                app().cache.put(app().user["id"], self.cache_key, res)
            except ValueError:
                pass
        self._render(res, None)

    def _render(self, res, banner):
        items = self._items(res)
        self.body.clear_widgets()
        if self.search:
            tf = MDTextField(hint_text="Search", mode="rectangle", size_hint_y=None, height=dp(56), text=self.query, on_text_validate=self._do_search)
            self.search_field = tf
            holder = MDBoxLayout(size_hint_y=None, height=dp(72), padding=dp(8))
            holder.add_widget(tf)
            self.body.add_widget(holder)
        sv, col = scroll_column()
        if banner:
            col.add_widget(label(banner, "Caption", secondary=True))
        if self.header:
            h = self.header(res)
            if h is not None:
                col.add_widget(h)
        for it in items:
            col.add_widget(self.row(it))
        if not items:
            col.add_widget(label(self.empty, secondary=True, halign="center"))
        self.body.add_widget(sv)
        if self.actions:
            bar = MDBoxLayout(size_hint_y=None, height=dp(56), padding=dp(8), spacing=dp(8))
            for text, cb in self.actions:
                bar.add_widget(ui.button(text, cb))
            self.body.add_widget(bar)

    def _do_search(self, *_):
        self.query = self.search_field.text.strip()
        self.reload()


class FormPage(Page):
    """Generic form: fields are specs like the server schema ({name,label,t,req,values,ref}). submit(values) runs in a worker."""

    def __init__(self, title, fields, values=None, submit=None, on_done=None, submit_text="Save", extra=None, **kw):
        super().__init__(title, **kw)
        values = values or {}
        self.fields = [ui.Field(f, values.get(f["name"]), lookup=self._lookup) for f in fields]
        self.submit, self.on_done = submit, on_done
        sv, col = scroll_column()
        if extra is not None:
            col.add_widget(extra)
        by_name = {f.name: f for f in self.fields}
        self.geo_fields = (by_name["lat"], by_name["lng"]) if "lat" in by_name and "lng" in by_name else None
        for f in self.fields:
            col.add_widget(f.widget)
            if self.geo_fields and f is self.geo_fields[1]:
                self.geo_status = label("", "Caption", secondary=True)
                col.add_widget(ui.button("Use my current location", self._use_location, primary=False))
                col.add_widget(self.geo_status)
        self.err = label("", "Body2")
        self.err.theme_text_color = "Error"
        col.add_widget(self.err)
        col.add_widget(ui.button(submit_text, self._save))
        self.body.add_widget(sv)

    def _use_location(self):
        """Fill latitude/longitude from the phone's GPS (ask for the location permission first)."""
        self.geo_status.text = "Getting your location…"

        def go(granted=True):
            run_bg(lambda: geo.get_fix(timeout=20, want_accuracy=15), self._got_fix, lambda e: setattr(self.geo_status, "text", str(e) if isinstance(e, RuntimeError) else ui.error_text(e)), owner=self)
        scanner.request_permissions(["location"], go)

    def _got_fix(self, fix):
        lat, lng = self.geo_fields
        lat.set_text("%.7f" % fix["lat"])
        lng.set_text("%.7f" % fix["lng"])
        acc = int(round(fix["accuracy"]))
        self.geo_status.text = "Location filled (accuracy about %d m)%s" % (acc, " - low accuracy, stand outdoors and try again" if acc > 50 else "")

    @staticmethod
    def _lookup(ref):
        res = app().api.get("/lookup/" + ref)
        return [(r["id"], r["label"]) for r in res["data"]]

    def _save(self):
        try:
            data = {f.name: f.get() for f in self.fields}
        except ValueError as e:
            self.err.text = str(e)
            return
        missing = [f.spec.get("label", f.name) for f in self.fields if f.req and data[f.name] in (None, "")]
        if missing:
            self.err.text = "Required: " + ", ".join(missing)
            return
        self.err.text = ""
        payload = {k: v for k, v in data.items() if v is not None}
        run_bg(lambda: self.submit(payload), self._ok, lambda e: setattr(self.err, "text", ui.error_text(e)), owner=self)

    def _ok(self, res):
        say("Saved")
        app().pop()
        if self.on_done:
            self.on_done(res)
