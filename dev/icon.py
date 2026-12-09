#!/usr/bin/env python3
# dev/icon.py - draws Costrel's icons (a costrel: a pilgrim flask with two ears for a strap), in
# the style of Shive's: a black line icon (inverted by the CSS on dark themes) and a coloured one.
# Needs Pillow. Writes src/.../images/costrel-line.png and costrel.png (64x64, RGBA, the plugin's) and
# icons/costrel-line.png and costrel-color.png (512x512, the README's logo, like Shive's icons/).
#   python3 dev/icon.py
import os
from PIL import Image, ImageDraw

S = 512                      # drawn large, scaled down (anti-aliasing)
W = 30                       # line width at 512
OUT = os.path.join(os.path.dirname(__file__), '..', 'src/usr/local/emhttp/plugins/costrel/images')
BIG = os.path.join(os.path.dirname(__file__), '..', 'icons')


def flask(d, line, body=None, band=None, cork=None, metal=None):
    cx, cy, r = 256, 300, 168                       # round body
    if body:
        d.ellipse((cx - r, cy - r, cx + r, cy + r), fill=body)
    if band:                                        # a band round the body (the label)
        d.ellipse((cx - 92, cy - 92, cx + 92, cy + 92), fill=band)
    d.ellipse((cx - r, cy - r, cx + r, cy + r), outline=line, width=W)
    d.ellipse((cx - 92, cy - 92, cx + 92, cy + 92), outline=line, width=W - 6)
    # neck and stopper
    if metal:
        d.rectangle((210, 78, 302, 140), fill=metal)
    d.line((210, 140, 210, 78), fill=line, width=W)
    d.line((302, 140, 302, 78), fill=line, width=W)
    d.line((195, 78, 317, 78), fill=line, width=W)
    if cork:
        d.rounded_rectangle((222, 22, 290, 70), radius=10, fill=cork)
    d.rounded_rectangle((222, 22, 290, 70), radius=10, outline=line, width=W - 6)
    # the two ears on the shoulders, for the strap
    for x0 in (94, 338):
        if metal:
            d.ellipse((x0, 120, x0 + 80, 200), fill=metal)
        d.ellipse((x0, 120, x0 + 80, 200), outline=line, width=W - 4)
        d.ellipse((x0 + 26, 146, x0 + 54, 174), fill=(0, 0, 0, 0))
    # a snowflake on the label: "cold"
    for a, b in (((256, 250), (256, 350)), ((213, 275), (299, 325)), ((213, 325), (299, 275))):
        d.line((a, b), fill=line, width=W - 10)


def save(img, name, big):
    img.resize((64, 64), Image.LANCZOS).save(os.path.join(OUT, name), optimize=True)
    img.save(os.path.join(BIG, big), optimize=True)


os.makedirs(OUT, exist_ok=True)
os.makedirs(BIG, exist_ok=True)
img = Image.new('RGBA', (S, S), (0, 0, 0, 0))
flask(ImageDraw.Draw(img), (0, 0, 0, 255))
save(img, 'costrel-line.png', 'costrel-line.png')
img = Image.new('RGBA', (S, S), (0, 0, 0, 0))
flask(ImageDraw.Draw(img), (60, 42, 30, 255), body=(178, 120, 74, 255), band=(222, 236, 248, 255),
      cork=(196, 154, 104, 255), metal=(150, 156, 164, 255))
save(img, 'costrel.png', 'costrel-color.png')
print('written:', ', '.join(sorted(os.listdir(OUT))), '/', ', '.join(sorted(os.listdir(BIG))))
