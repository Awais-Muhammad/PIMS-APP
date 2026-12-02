"""Small UI toolkit on top of KivyMD 1.2.0: background tasks, list rows, form fields, dialogs."""
import datetime
import threading

from kivy.clock import Clock
from kivy.graphics import Color, RoundedRectangle
from kivy.graphics.texture import Texture
from kivy.metrics import dp
from kivy.uix.anchorlayout import AnchorLayout
from kivymd.app import MDApp
from kivymd.toast import toast
from kivymd.uix.boxlayout import MDBoxLayout
from kivymd.uix.button import MDFlatButton, MDFillRoundFlatButton, MDIconButton, MDRaisedButton
from kivymd.uix.card import MDCard
from kivymd.uix.dialog import MDDialog
from kivymd.uix.label import MDIcon, MDLabel
from kivymd.uix.scrollview import MDScrollView
from kivymd.uix.selectioncontrol import MDCheckbox, MDSwitch
from kivymd.uix.textfield import MDTextField

from .api import ApiError

try:
    from kivymd.icon_definitions import md_icons
except Exception:  # pragma: no cover
    md_icons = {}


def icon_name(name, fallback="circle-outline"):
    return name if (not md_icons or name in md_icons) else fallback


def app():
    return MDApp.get_running_app()


def say(msg):
    toast(str(msg))


def error_text(e):
    if isinstance(e, ApiError):
        extra = e.fields_text()
        return e.message + (" (" + extra + ")" if extra else "")
    return str(e) or e.__class__.__name__


def run_bg(fn, ok=None, err=None, owner=None):
    """Run fn() in a worker thread; deliver result/exception on the Kivy thread. owner: a screen with .alive."""
    def work():
        try:
            res = fn()
        except Exception as e:  # noqa: BLE001
            def fail(dt, e=e):
                if owner is not None and not getattr(owner, "alive", True):
                    return
                if isinstance(e, ApiError) and e.status in (401,) and e.code not in ("invalid_credentials",):
                    app().session_expired()
                    return
                (err or (lambda x: say(error_text(x))))(e)
            Clock.schedule_once(fail, 0)
            return

        def done(dt):
            if owner is not None and not getattr(owner, "alive", True):
                return
            if ok:
                ok(res)
        Clock.schedule_once(done, 0)
    threading.Thread(target=work, daemon=True).start()


def label(text, style="Body1", bold=False, secondary=False, **kw):
    lbl = MDLabel(text=("[b]%s[/b]" % esc(text)) if bold else str(text), markup=bold, font_style=style, adaptive_height=True,
                  theme_text_color="Secondary" if secondary else "Primary", **kw)
    return lbl


def esc(s):
    return str(s).replace("&", "&amp;").replace("[", "&bl;").replace("]", "&br;")


def spacer(h=8):
    return MDBoxLayout(size_hint_y=None, height=dp(h))


def column(**kw):
    kw.setdefault("orientation", "vertical")
    kw.setdefault("adaptive_height", True)
    kw.setdefault("spacing", dp(8))
    return MDBoxLayout(**kw)


def scroll_column(padding=12):
    sv = MDScrollView()
    col = column(padding=dp(padding))
    sv.add_widget(col)
    return sv, col


# Accent colours used for icon badges / tiles (RGBA, 0-1).
PALETTE = [
    (0.31, 0.27, 0.90, 1), (0.05, 0.62, 0.60, 1), (0.96, 0.55, 0.10, 1), (0.88, 0.24, 0.45, 1),
    (0.55, 0.36, 0.96, 1), (0.13, 0.52, 0.93, 1), (0.18, 0.67, 0.36, 1), (0.85, 0.30, 0.25, 1),
]


class Gradient(MDBoxLayout):
    """Box with a two-colour gradient background and rounded corners (plain Kivy graphics; flat colour if the texture fails)."""

    def __init__(self, c1, c2, radius=18, horizontal=False, **kw):
        super().__init__(**kw)
        tex = None
        try:
            a = [int(x * 255) for x in c1]
            b = [int(x * 255) for x in c2]
            if horizontal:
                tex = Texture.create(size=(2, 1), colorfmt="rgba")
                buf = bytes(a + b)
            else:
                tex = Texture.create(size=(1, 2), colorfmt="rgba")
                buf = bytes(b + a)  # first row is the bottom
            tex.blit_buffer(buf, colorfmt="rgba", bufferfmt="ubyte")
            tex.mag_filter = "linear"
            tex.min_filter = "linear"
        except Exception:  # pragma: no cover - rendering fallback
            tex = None
        with self.canvas.before:
            Color(1, 1, 1, 1) if tex is not None else Color(*c1)
            self._bg = RoundedRectangle(pos=self.pos, size=self.size, radius=[dp(radius)], texture=tex)
        self.bind(pos=self._sync, size=self._sync)

    def _sync(self, *_):
        self._bg.pos = self.pos
        self._bg.size = self.size


def centered_icon(icon, size, color):
    """Icon of a fixed size, centred in its parent (independent of MDIcon's default size_hint)."""
    box = AnchorLayout(anchor_x="center", anchor_y="center")
    box.add_widget(MDIcon(icon=icon_name(icon), size_hint=(None, None), size=(dp(size), dp(size)), halign="center", valign="middle",
                          font_size=dp(size), theme_text_color="Custom", text_color=color))
    return box


def icon_badge(icon, color=None, size=44):
    """Round tinted badge with a coloured icon (used in lists and home tiles)."""
    color = color or app().theme_cls.primary_color
    badge = MDCard(size_hint=(None, None), size=(dp(size), dp(size)), radius=[dp(size / 2.0)], elevation=0,
                   md_bg_color=(color[0], color[1], color[2], 0.15))
    badge.add_widget(centered_icon(icon, size * 0.5, color))
    return badge


def row_card(title, lines=(), on_tap=None, icon=None, tag=None):
    card = MDCard(orientation="horizontal", adaptive_height=True, padding=dp(14), spacing=dp(14), radius=[dp(18)], elevation=3,
                  ripple_behavior=bool(on_tap), md_bg_color=app().theme_cls.bg_light)
    if icon:
        badge = icon_badge(icon)
        badge.pos_hint = {"center_y": .5}
        card.add_widget(badge)
    body = column()
    body.add_widget(label(title, "Subtitle1", bold=True))
    for ln in lines:
        if ln not in (None, ""):
            body.add_widget(label(ln, "Body2", secondary=True))
    card.add_widget(body)
    if tag:
        card.add_widget(label(tag, "Caption", bold=True, size_hint_x=None, width=dp(78), halign="right"))
    if on_tap:
        card.bind(on_release=lambda *_: on_tap())
    return card


def button(text, on_press, primary=True, **kw):
    cls = MDFillRoundFlatButton if primary else MDRaisedButton
    b = cls(text=text, **kw)
    b.bind(on_release=lambda *_: on_press())
    return b


def dialog(title, text=None, content=None, buttons=(("OK", None),)):
    """buttons: sequence of (label, callback|None); dialog closes after any press."""
    holder = {}
    btns = []
    for lab, cb in buttons:
        def press(*_, cb=cb):
            holder["d"].dismiss()
            if cb:
                cb()
        btns.append(MDFlatButton(text=lab, on_release=press))
    kw = {"title": title, "buttons": btns}
    if content is not None:
        kw["type"] = "custom"
        kw["content_cls"] = content
    else:
        kw["text"] = text or ""
    d = MDDialog(**kw)
    holder["d"] = d
    d.open()
    return d


def confirm(title, text, on_yes, yes="Yes"):
    return dialog(title, text, buttons=(("Cancel", None), (yes, on_yes)))


def choose(title, options, on_pick):
    """options: list of (value, label). Shows a scrollable list dialog."""
    sv = MDScrollView(size_hint_y=None, height=dp(320))
    col = column()
    holder = {}
    for value, lab in options:
        def tap(v=value, l=lab):
            holder["d"].dismiss()
            on_pick(v, l)
        col.add_widget(row_card(lab, on_tap=tap))
    if not options:
        col.add_widget(label("No options available", secondary=True))
    sv.add_widget(col)
    holder["d"] = MDDialog(title=title, type="custom", content_cls=sv, buttons=[MDFlatButton(text="Cancel", on_release=lambda *_: holder["d"].dismiss())])
    holder["d"].open()


class Field:
    """One form field. Produces a widget and returns a typed value."""

    def __init__(self, spec, value=None, lookup=None):
        self.spec = spec
        self.name = spec["name"]
        self.t = spec.get("t", "string")
        self.req = bool(spec.get("req"))
        self.lookup = lookup  # callable(ref) -> list[(id,label)]  (blocking; runs in worker)
        self.value = value
        self.label_text = spec.get("label", self.name) + (" *" if self.req else "")
        self.widget = self._build(value)

    def _build(self, value):
        t = self.t
        if t == "bool":
            box = MDBoxLayout(size_hint_y=None, height=dp(48))
            box.add_widget(label(self.label_text, "Body1", size_hint_x=.8))
            self.sw = MDSwitch(active=bool(int(value or 0)))
            box.add_widget(self.sw)
            return box
        if t in ("enum", "fk"):
            box = column()
            self.btn = MDRaisedButton(text=self._choice_text(value), size_hint_x=1)
            self.btn.bind(on_release=lambda *_: self._open_choice())
            box.add_widget(label(self.label_text, "Caption", secondary=True))
            box.add_widget(self.btn)
            self.choice = value
            return box
        hints = {"date": "YYYY-MM-DD", "time": "HH:MM", "datetime": "YYYY-MM-DD HH:MM"}
        text = "" if value is None else str(value)
        if t == "time":
            text = text[:5]
        if t == "datetime":
            text = text[:16]
        tf = MDTextField(text=text, hint_text=self.label_text, helper_text=hints.get(t, ""), helper_text_mode="persistent" if t in hints else "on_focus",
                         mode="rectangle", multiline=(t == "text"), password=bool(self.spec.get("password")),
                         input_filter="float" if t == "decimal" else ("int" if t == "int" else None), size_hint_y=None)
        self.tf = tf
        if t in ("time", "date"):
            row = MDBoxLayout(adaptive_height=True, spacing=dp(6))
            row.add_widget(tf)
            pick = MDIconButton(icon=icon_name("clock-outline" if t == "time" else "calendar"), pos_hint={"center_y": .5})
            pick.bind(on_release=lambda *_: self._open_picker())
            row.add_widget(pick)
            return row
        return tf

    def set_text(self, text):
        self.tf.text = str(text)

    def _open_picker(self):
        """Time / date picker (falls back to typing if the picker cannot be opened)."""
        try:
            try:
                from kivymd.uix.pickers import MDDatePicker, MDTimePicker
            except ImportError:  # older KivyMD layout
                from kivymd.uix.picker import MDDatePicker, MDTimePicker
            kind = datetime.time if self.t == "time" else datetime.date
            picker = MDTimePicker() if self.t == "time" else MDDatePicker()
            cur = self.tf.text.strip()
            try:
                if self.t == "time":
                    h, m = cur[:5].split(":")
                    picker.set_time(datetime.time(int(h), int(m)))
                else:
                    picker.year, picker.month, picker.day = [int(x) for x in cur[:10].split("-")]
            except Exception:
                pass

            def saved(*args):
                v = next((a for a in args if isinstance(a, kind) and not isinstance(a, datetime.datetime)), None) or getattr(picker, "time", None)
                if isinstance(v, kind):
                    self.tf.text = v.strftime("%H:%M" if self.t == "time" else "%Y-%m-%d")
            try:
                picker.bind(on_save=saved)
            except Exception:
                picker.bind(time=saved)
            picker.open()
        except Exception:
            say("Picker not available - type the value (" + ("HH:MM" if self.t == "time" else "YYYY-MM-DD") + ")")

    def _choice_text(self, value):
        if value in (None, ""):
            return "Select…"
        return str(self.spec.get("_label") or value)

    def _open_choice(self):
        if self.t == "enum":
            opts = [(v, v) for v in self.spec["values"]]
            if not self.req:
                opts.insert(0, ("", "— none —"))
            choose(self.label_text, opts, self._picked)
        else:
            def fetch():
                return self.lookup(self.spec["ref"])

            def show(rows):
                opts = [("", "— none —")] if not self.req else []
                choose(self.label_text, opts + rows, self._picked)
            run_bg(fetch, show)

    def _picked(self, value, lab):
        self.choice = value
        self.btn.text = lab if value != "" else "Select…"

    def get(self):
        t = self.t
        if t == "bool":
            return bool(self.sw.active)
        if t in ("enum", "fk"):
            v = self.choice
            if v in (None, ""):
                return None
            return int(v) if t == "fk" else v
        raw = self.tf.text.strip()
        if raw == "":
            return None
        try:
            if t == "int":
                return int(float(raw))
            if t == "decimal":
                return float(raw)
        except ValueError:
            raise ValueError(self.spec.get("label", self.name) + " must be a number")
        if t == "time" and len(raw) == 5:
            return raw + ":00"
        if t == "datetime" and len(raw) == 16:
            return raw + ":00"
        return raw
