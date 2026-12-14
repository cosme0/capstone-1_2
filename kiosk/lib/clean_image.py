"""Clean a camera photo before OCR: grey, better contrast, bigger, sharper.

Usage: python clean_image.py <in image> <out image>
"""
import sys

from PIL import Image, ImageFilter, ImageOps


def clean(src, dst):
    img = Image.open(src).convert("L")
    # Cut off the darkest and lightest 1% so paper shadows do not win.
    img = ImageOps.autocontrast(img, cutoff=1)

    # Small photos read badly. Make the long side about 1600 px.
    w, h = img.size
    long_side = max(w, h)
    if long_side < 1600:
        scale = min(3.0, 1600 / long_side)
        img = img.resize((int(w * scale), int(h * scale)), Image.LANCZOS)

    # Remove camera noise, then sharpen the letters.
    img = img.filter(ImageFilter.MedianFilter(3))
    img = img.filter(ImageFilter.UnsharpMask(radius=2, percent=150, threshold=3))
    img.save(dst, "PNG")


if __name__ == "__main__":
    if len(sys.argv) != 3:
        print("usage: clean_image.py <in> <out>")
        raise SystemExit(2)
    clean(sys.argv[1], sys.argv[2])
