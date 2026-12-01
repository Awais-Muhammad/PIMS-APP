"""Generates the launcher icon and splash image with Pillow (original artwork, no third-party assets)."""
import os
import sys

from PIL import Image, ImageDraw

OUT = sys.argv[1] if len(sys.argv) > 1 else os.path.join(os.path.dirname(os.path.dirname(os.path.abspath(__file__))), "mobile_app", "assets")
os.makedirs(OUT, exist_ok=True)
S = 4  # supersampling


def cap(draw, cx, cy, w, fg, accent):
    h = w * 0.42
    draw.polygon([(cx, cy - h), (cx + w / 2, cy), (cx, cy + h), (cx - w / 2, cy)], fill=fg)             # board
    draw.polygon([(cx - w * 0.28, cy + h * 0.45), (cx, cy + h * 1.05), (cx + w * 0.28, cy + h * 0.45), (cx + w * 0.28, cy + h * 1.0), (cx, cy + h * 1.55), (cx - w * 0.28, cy + h * 1.0)], fill=fg)  # cap body
    draw.line([(cx + w * 0.42, cy + h * 0.12), (cx + w * 0.42, cy + h * 1.05)], fill=accent, width=int(w * 0.035))  # tassel cord
    draw.ellipse([cx + w * 0.42 - w * 0.04, cy + h * 1.0, cx + w * 0.42 + w * 0.04, cy + h * 1.16], fill=accent)


def icon(size=512):
    im = Image.new("RGBA", (size * S, size * S), (0, 0, 0, 0))
    d = ImageDraw.Draw(im)
    d.rounded_rectangle([0, 0, size * S - 1, size * S - 1], radius=size * S // 5, fill=(26, 51, 118, 255))
    d.ellipse([size * S * 0.08, size * S * 0.08, size * S * 0.92, size * S * 0.92], fill=(36, 70, 160, 255))
    cap(d, size * S / 2, size * S * 0.43, size * S * 0.62, (255, 255, 255, 255), (255, 193, 7, 255))
    return im.resize((size, size), Image.LANCZOS)


def splash(w=1080, h=1920):
    im = Image.new("RGBA", (w, h), (26, 51, 118, 255))
    d = ImageDraw.Draw(im)
    cap(d, w / 2, h * 0.42, w * 0.38, (255, 255, 255, 255), (255, 193, 7, 255))
    return im


icon().save(os.path.join(OUT, "icon.png"))
icon(432).save(os.path.join(OUT, "icon_foreground.png"))
splash().convert("RGB").save(os.path.join(OUT, "presplash.png"))
print("assets written to", OUT)
