from pathlib import Path
from PIL import Image, ImageOps, ImageDraw
import re
import csv
import hashlib

SOURCE = Path("uploads/2024/10")
OUTPUT = Path("photo-overview/2024-10")

THUMB_W = 240
THUMB_H = 160
LABEL_H = 48
COLS = 5
ROWS = 8
PER_PAGE = COLS * ROWS

OUTPUT.mkdir(parents=True, exist_ok=True)

def image_group(path):
    name = path.stem
    name = re.sub(r"-\d+x\d+$", "", name)
    name = re.sub(r"-scaled$", "", name)
    return name

def dimensions(path):
    try:
        with Image.open(path) as im:
            return im.size
    except Exception:
        return (0, 0)

# Verzamel afbeeldingen en groepeer WordPress-varianten
groups = {}

for path in SOURCE.rglob("*"):
    if path.suffix.lower() not in {".jpg", ".jpeg", ".png"}:
        continue

    size = dimensions(path)
    if not size[0] or not size[1]:
        continue

    key = image_group(path)
    groups.setdefault(key, []).append((path, size))

# Kies per groep de versie met de meeste pixels
photos = []

for key, variants in groups.items():
    variants.sort(
        key=lambda item: item[1][0] * item[1][1],
        reverse=True
    )
    path, size = variants[0]
    photos.append((path, size, len(variants)))

photos.sort(key=lambda item: item[0].name.lower())

# CSV met gekozen bestanden en alle beschikbare varianten
with open(OUTPUT / "fotos.csv", "w", newline="", encoding="utf-8-sig") as f:
    writer = csv.writer(f)
    writer.writerow([
        "bestandsnaam", "pad", "breedte", "hoogte",
        "aantal_varianten", "categorie"
    ])
    for path, size, count in photos:
        writer.writerow([
            path.name, str(path), size[0], size[1], count, ""
        ])

# Contact sheets
for page_number in range((len(photos) + PER_PAGE - 1) // PER_PAGE):
    page_photos = photos[
        page_number * PER_PAGE:(page_number + 1) * PER_PAGE
    ]

    sheet = Image.new(
        "RGB",
        (COLS * THUMB_W, ROWS * (THUMB_H + LABEL_H)),
        "white"
    )
    draw = ImageDraw.Draw(sheet)

    for index, (path, size, count) in enumerate(page_photos):
        x = (index % COLS) * THUMB_W
        y = (index // COLS) * (THUMB_H + LABEL_H)

        try:
            with Image.open(path) as original:
                im = ImageOps.exif_transpose(original).convert("RGB")
                im.thumbnail((THUMB_W - 12, THUMB_H - 12))
                px = x + (THUMB_W - im.width) // 2
                py = y + (THUMB_H - im.height) // 2
                sheet.paste(im, (px, py))

            label = path.name
            if len(label) > 34:
                label = label[:31] + "..."

            draw.text((x + 5, y + THUMB_H + 3), label, fill="black")
            draw.text(
                (x + 5, y + THUMB_H + 21),
                f"{size[0]} x {size[1]} px",
                fill="#666666"
            )
        except Exception as error:
            draw.text((x + 5, y + 5), f"Fout: {path.name}", fill="red")

    output_file = OUTPUT / f"contact-sheet-{page_number + 1:02}.jpg"
    sheet.save(output_file, quality=88)

print(f"Klaar: {len(photos)} foto's in {len(groups)} groepen.")
print(f"Overzichten staan in: {OUTPUT}")
print(f"CSV-bestand: {OUTPUT / 'fotos.csv'}")
