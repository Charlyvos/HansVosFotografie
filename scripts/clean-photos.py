from pathlib import Path
from PIL import Image, ImageOps
import re
import shutil
import csv

SOURCE = Path("uploads")
DEST = Path("photos-clean")

DEST.mkdir(exist_ok=True)

groups = {}

def normalize(filename):
    name = Path(filename).stem
    name = re.sub(r"-\d+x\d+$", "", name)
    name = re.sub(r"-scaled$", "", name)
    return name

for path in SOURCE.rglob("*"):
    if path.suffix.lower() not in [".jpg", ".jpeg", ".png"]:
        continue

    try:
        with Image.open(path) as im:
            width, height = im.size
            if width < 1000 or height < 600:
                continue
    except Exception:
        continue

    key = (path.parent, normalize(path.name))
    groups.setdefault(key, []).append((path, width * height, width, height))

report = []

for (folder, name), files in groups.items():
    files.sort(key=lambda x: x[1], reverse=True)
    source, pixels, width, height = files[0]

    relative_folder = folder.relative_to(SOURCE)
    target_folder = DEST / relative_folder
    target_folder.mkdir(parents=True, exist_ok=True)

    target = target_folder / source.name
    shutil.copy2(source, target)

    report.append([
        str(target),
        width,
        height,
        len(files),
        str(source)
    ])

with open(DEST / "overzicht.csv", "w", newline="", encoding="utf-8-sig") as f:
    writer = csv.writer(f)
    writer.writerow([
        "bestand", "breedte", "hoogte",
        "aantal_varianten", "origineel"
    ])
    writer.writerows(report)

print(f"Klaar: {len(report)} foto's gekopieerd.")
print(f"Resultaat: {DEST}")
