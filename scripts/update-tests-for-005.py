#!/usr/bin/env python3
"""Werkt de drie bestaande tests bij die een vaste lijst van migraties bevatten (001 t/m 004), omdat er nu een
migratie 005 bij is. Dit zijn de enige wijzigingen aan bestaande tests in mijlpaal 3a.

Gebruik vanuit de projectmap:  python3 scripts/update-tests-for-005.py
Elke vervanging moet precies een keer gevonden worden, anders stopt het script zonder iets te schrijven.
Draai het een keer; een tweede keer meldt dat het al is toegepast.
"""
import pathlib
import sys

ROOT = pathlib.Path(__file__).resolve().parent.parent

EDITS = {
    "tests/smoke.php": [
        (
            "check('Migraties 001 tot en met 004 worden uitgevoerd', $migrator->migrate() === ['001_initial', '002_cms_foundation', '003_page_content', '004_services_management']);",
            "check('Migraties 001 tot en met 005 worden uitgevoerd', $migrator->migrate() === ['001_initial', '002_cms_foundation', '003_page_content', '004_services_management', '005_media_library']);",
        ),
    ],
    "tests/pages.php": [
        (
            "check('Het paginabeheer heeft zelf geen migratie nodig (de bestaande migraties 001 tot en met 004)', array_map('basename', glob(base_path('database/migrations/*.sql')) ?: []) === ['001_initial.sql', '002_cms_foundation.sql', '003_page_content.sql', '004_services_management.sql']);",
            "check('Het paginabeheer heeft zelf geen migratie nodig (de bestaande migraties 001 tot en met 005)', array_map('basename', glob(base_path('database/migrations/*.sql')) ?: []) === ['001_initial.sql', '002_cms_foundation.sql', '003_page_content.sql', '004_services_management.sql', '005_media_library.sql']);",
        ),
    ],
    "tests/services.php": [
        (
            "check('Migratie 004 is het enige dat nog moet draaien op een bestaande database', array_keys($migrator->pending()) === ['004_services_management']);",
            "check('Migratie 004 en 005 moeten nog draaien op een bestaande database van voor 2c', array_keys($migrator->pending()) === ['004_services_management', '005_media_library']);",
        ),
        (
            "check('Migratie 004 wordt uitgevoerd', $migrator->migrate() === ['004_services_management']);",
            "check('Migratie 004 en 005 worden uitgevoerd', $migrator->migrate() === ['004_services_management', '005_media_library']);",
        ),
    ],
}


def main() -> int:
    new_contents = {}
    for rel, edits in EDITS.items():
        path = ROOT / rel
        if not path.is_file():
            print(f"FOUT: {rel} niet gevonden. Draai dit vanuit de projectmap.")
            return 1
        text = path.read_text(encoding="utf-8")
        for old, new in edits:
            if old not in text and new in text:
                print(f"Al toegepast in {rel}; niets gewijzigd.")
                return 0
            count = text.count(old)
            if count != 1:
                print(f"FOUT: in {rel} komt een te vervangen regel {count} keer voor (verwacht 1). Niets geschreven.")
                print("  " + old[:100])
                return 1
            text = text.replace(old, new)
        new_contents[path] = text
    for path, text in new_contents.items():
        path.write_text(text, encoding="utf-8")
        print(f"Bijgewerkt: {path.relative_to(ROOT)}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
