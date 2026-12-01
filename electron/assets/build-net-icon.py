"""Ikona okna a zástupcu „Hades — Sieť" (electron/net.js) -> hades-net.ico.

Tmavá sklenená dlaždica s tenkým studeným okrajom a znakom siete. Pravidlo
redukcie značky (docs/BRAND-HADES.md, mind.blade.php pri #brand-core) platí aj
tu: do 32 px sa kreslí jeden uzol (amethystový prstenec so zlatým jadrom), od
48 px celá sieť z public/brand/hades-sigil-512.png.

Spustenie z koreňa projektu:  python electron/assets/build-net-icon.py
"""

from pathlib import Path

from PIL import Image, ImageDraw, ImageFilter

ROOT = Path(__file__).resolve().parents[2]
SIGIL = ROOT / "public" / "brand" / "hades-sigil-512.png"
OUT = Path(__file__).with_name("hades-net.ico")

SIZES = [16, 24, 32, 48, 64, 128, 256]
AMETHYST = (196, 162, 245, 255)
GOLD = (216, 184, 120, 255)


def tile(size: int) -> Image.Image:
    s = size * 4  # supersampling
    img = Image.new("RGBA", (s, s), (0, 0, 0, 0))
    radius = int(s * 0.22)
    pad = max(1, int(s * 0.03))

    # glow za dlaždicou
    glow = Image.new("RGBA", (s, s), (0, 0, 0, 0))
    ImageDraw.Draw(glow).rounded_rectangle(
        (pad, pad, s - pad - 1, s - pad - 1), radius, outline=(110, 190, 255, 120), width=max(2, s // 40)
    )
    img.alpha_composite(glow.filter(ImageFilter.GaussianBlur(s / 40)))

    # tmavé sklo (vertikálny prechod)
    body = Image.new("RGBA", (s, s), (0, 0, 0, 0))
    grad = Image.new("RGBA", (1, s))
    for y in range(s):
        t = y / (s - 1)
        grad.putpixel((0, y), (int(14 - 6 * t), int(22 - 8 * t), int(38 - 14 * t), 238))
    grad = grad.resize((s, s))
    mask = Image.new("L", (s, s), 0)
    ImageDraw.Draw(mask).rounded_rectangle((pad, pad, s - pad - 1, s - pad - 1), radius, fill=255)
    body.paste(grad, (0, 0), mask)
    img.alpha_composite(body)

    # tenký okraj
    ImageDraw.Draw(img).rounded_rectangle(
        (pad, pad, s - pad - 1, s - pad - 1), radius, outline=(140, 200, 255, 110), width=max(1, s // 64)
    )

    if size <= 32:
        d = ImageDraw.Draw(img)
        c = s / 2
        r = s * 0.27
        w = max(2, int(s * 0.085))
        d.ellipse((c - r, c - r, c + r, c + r), outline=AMETHYST, width=w)
        rc = s * 0.11
        d.ellipse((c - rc, c - rc, c + rc, c + rc), fill=GOLD)
    else:
        sig = Image.open(SIGIL).convert("RGBA")
        inner = int(s * 0.74)
        sig = sig.resize((inner, inner), Image.LANCZOS)
        img.alpha_composite(sig, ((s - inner) // 2, (s - inner) // 2))

    return img.resize((size, size), Image.LANCZOS)


def main() -> None:
    frames = [tile(n) for n in SIZES]
    frames[-1].save(OUT, format="ICO", sizes=[(n, n) for n in SIZES], append_images=frames[:-1])
    print(f"{OUT.relative_to(ROOT)}: {', '.join(map(str, SIZES))} px")


if __name__ == "__main__":
    main()
