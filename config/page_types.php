<?php
declare(strict_types=1);

/**
 * Welke inhoud per pagina bewerkbaar is: pagina, secties, velden.
 *
 * - De sleutel van een veld is dezelfde als de vertaalsleutel in lang/nl.php en lang/en.php. De templates
 *   blijven dus ongewijzigd: Lang::get() kijkt eerst in de database (App\Core\Content) en valt terug op lang/*.php.
 * - Veldtype: 'text' (een regel) of 'longtext' (alinea's gescheiden door een lege regel, geen HTML).
 *   Later komen er types bij (bijvoorbeeld 'image'); dat vraagt geen databasewijziging.
 * - Een nieuw veld toevoegen: een regel hier toevoegen, bestaande vertaalsleutel gebruiken, seed-script draaien.
 * - 'nav.<pagina>' (paginatitel) en 'meta.<pagina>' (beschrijving) staan in page_translations, niet hier.
 * - 'locked' => true: systeempagina's (Home en Contact) die later niet offline of van adres kunnen veranderen.
 * - De 404-pagina is een systeempagina en staat hier bewust niet in.
 * - 'images' => [slot => label]: afbeeldingsposities die in het CMS een foto uit de mediabibliotheek kunnen krijgen
 *   (per taal). Het slot is dezelfde naam als in de templates (partial 'photo'). Zonder koppeling blijft de
 *   standaardafbeelding (public/assets/img/slots/) staan. Alleen hier genoemde slots zijn beheerbaar.
 */
return [
    'home' => [
        'type' => 'home', 'label' => 'Homepage', 'sort' => 10, 'locked' => true,
        'images' => [
            'hero' => 'Hero (achtergrond bovenaan)',
            'portrait' => 'Foto bij Over Hans',
            'contact-bg' => 'Achtergrond contactblok',
        ],
        'sections' => [
            'hero' => ['label' => 'Hero', 'fields' => [
                'home.hero.line1' => ['text', 'Titel, regel 1'],
                'home.hero.line2' => ['text', 'Titel, regel 2'],
                'home.hero.text' => ['longtext', 'Tekst onder de titel'],
                'home.hero.cta' => ['text', 'Knoptekst'],
                'home.hero.scroll' => ['text', 'Tekst bij de scrollpijl'],
            ]],
            'about' => ['label' => 'Over Hans', 'fields' => [
                'home.about.eyebrow' => ['text', 'Klein kopje'],
                'home.about.title' => ['text', 'Titel'],
                'home.about.text' => ['longtext', 'Tekst'],
                'home.about.cta' => ['text', 'Knoptekst'],
                'home.about.facts.since' => ['text', 'Feit 1'],
                'home.about.facts.awards' => ['text', 'Feit 2'],
                'home.about.facts.exhibitions' => ['text', 'Feit 3'],
                'home.about.facts.workshops' => ['text', 'Feit 4'],
            ]],
            'services' => ['label' => 'Diensten', 'fields' => [
                'home.services.eyebrow' => ['text', 'Klein kopje'],
                'home.services.title' => ['text', 'Titel'],
                'home.services.text' => ['longtext', 'Tekst'],
                'home.services.cta' => ['text', 'Knoptekst'],
            ]],
            'showcase' => ['label' => 'Portfolioselectie', 'fields' => [
                'home.showcase.eyebrow' => ['text', 'Klein kopje'],
                'home.showcase.title' => ['text', 'Titel'],
                'home.showcase.cta' => ['text', 'Knoptekst'],
            ]],
            'contact' => ['label' => 'Contact', 'fields' => [
                'home.contact.eyebrow' => ['text', 'Klein kopje'],
                'home.contact.title' => ['text', 'Titel'],
                'home.contact.text' => ['longtext', 'Tekst'],
            ]],
        ],
    ],

    'portfolio' => [
        'type' => 'portfolio', 'label' => 'Portfolio', 'sort' => 20, 'locked' => false,
        'images' => [
            'hero-portfolio' => 'Achtergrond paginakop',
        ],
        'sections' => [
            'header' => ['label' => 'Paginakop', 'fields' => [
                'portfolio.intro' => ['text', 'Introductie'],
            ]],
            'categories' => ['label' => 'Categorieën', 'fields' => [
                'portfolio.empty' => ['text', 'Tekst bij een lege categorie'],
            ]],
        ],
    ],

    'about' => [
        'type' => 'about', 'label' => 'Over Hans', 'sort' => 30, 'locked' => false,
        'images' => [
            'hero-about' => 'Achtergrond paginakop',
            'about-photo' => 'Foto van Hans',
        ],
        'sections' => [
            'header' => ['label' => 'Paginakop', 'fields' => [
                'about.hero_sub' => ['text', 'Introductie'],
            ]],
            'intro' => ['label' => 'Introductie', 'fields' => [
                'about.intro_1' => ['longtext', 'Eerste alinea'],
                'about.intro_2' => ['longtext', 'Tweede alinea'],
                'about.cta_portfolio' => ['text', 'Knop portfolio'],
                'about.cta_contact' => ['text', 'Knop contact'],
            ]],
            'facts' => ['label' => 'Achtergrond', 'fields' => [
                'about.facts_title' => ['text', 'Titel van de lijst'],
                'about.facts.born' => ['text', 'Feit 1'],
                'about.facts.since' => ['text', 'Feit 2'],
                'about.facts.education' => ['text', 'Feit 3'],
                'about.facts.freelance' => ['text', 'Feit 4'],
            ]],
            'style' => ['label' => 'Stijl', 'fields' => [
                'about.style_title' => ['text', 'Titel'],
                'about.style_text' => ['longtext', 'Tekst'],
            ]],
            'drone' => ['label' => 'Vanuit de lucht', 'fields' => [
                'about.drone_title' => ['text', 'Titel'],
                'about.drone_text' => ['longtext', 'Tekst'],
            ]],
            'area' => ['label' => 'Werkgebied', 'fields' => [
                'about.area_title' => ['text', 'Titel'],
                'about.area_text' => ['longtext', 'Tekst'],
            ]],
            'records' => ['label' => 'Boeken, publicaties, prijzen en exposities', 'fields' => [
                'about.publications_title' => ['text', 'Titel'],
                'about.pub.books' => ['text', 'Kop Boeken'],
                'about.pub.publications' => ['text', 'Kop Publicaties'],
                'about.pub.awards' => ['text', 'Kop Prijzen'],
                'about.pub.exhibitions' => ['text', 'Kop Exposities'],
                'about.pub_pending' => ['text', 'Tekst bij een lege lijst'],
            ]],
            'cta' => ['label' => 'Afsluiting', 'fields' => [
                'about.cta_title' => ['text', 'Titel'],
                'about.cta_text' => ['longtext', 'Tekst'],
            ]],
        ],
    ],

    'services' => [
        'type' => 'services', 'label' => 'Diensten', 'sort' => 40, 'locked' => false,
        'images' => [
            'hero-services' => 'Achtergrond paginakop',
        ],
        'sections' => [
            'header' => ['label' => 'Paginakop', 'fields' => [
                'services.hero_sub' => ['text', 'Introductie'],
            ]],
            'intro' => ['label' => 'Introductie', 'fields' => [
                'services.intro_title' => ['text', 'Titel'],
                'services.intro' => ['longtext', 'Tekst'],
            ]],
            'cta' => ['label' => 'Afsluiting', 'fields' => [
                'services.cta_title' => ['text', 'Titel'],
                'services.cta_text' => ['longtext', 'Tekst'],
                'services.cta_button' => ['text', 'Knoptekst'],
                'services.portfolio_link' => ['text', 'Link naar het portfolio'],
                'services.prints_link' => ['text', 'Link naar fotoprints'],
            ]],
        ],
        // Herhaalde onderdelen: de zes diensten (titel, tekst en anker per taal) staan in page_items.
        'items' => ['services' => ['label' => 'Diensten']],
    ],

    'prints' => [
        'type' => 'prints', 'label' => 'Fotoprints', 'sort' => 50, 'locked' => false,
        'images' => [
            'hero-prints' => 'Achtergrond paginakop',
            'print-example-1' => 'Voorbeeld van een afdruk 1',
            'print-example-2' => 'Voorbeeld van een afdruk 2',
        ],
        'sections' => [
            'header' => ['label' => 'Paginakop', 'fields' => [
                'prints.hero_sub' => ['text', 'Introductie'],
            ]],
            'intro' => ['label' => 'Introductie', 'fields' => [
                'prints.intro_title' => ['text', 'Titel'],
                'prints.intro' => ['longtext', 'Tekst'],
                'prints.order_button' => ['text', 'Knop afdruk aanvragen'],
                'prints.portfolio_button' => ['text', 'Knop portfolio'],
            ]],
            'materials' => ['label' => 'Materialen en levering', 'fields' => [
                'prints.materials_title' => ['text', 'Titel'],
                'prints.materials.color' => ['text', 'Kleur'],
                'prints.materials.bw' => ['text', 'Zwart-wit'],
                'prints.materials.packaging' => ['text', 'Verpakking'],
                'prints.materials.abroad' => ['text', 'Buitenland'],
            ]],
            'sizes' => ['label' => 'Formaten en prijzen', 'fields' => [
                'prints.sizes_title' => ['text', 'Titel'],
                'prints.sizes_text' => ['longtext', 'Tekst'],
            ]],
            'examples' => ['label' => 'Voorbeelden', 'fields' => [
                'prints.examples_title' => ['text', 'Titel'],
            ]],
        ],
    ],

    'workshops' => [
        'type' => 'workshops', 'label' => 'Workshops', 'sort' => 60, 'locked' => false,
        'images' => [
            'hero-workshops' => 'Achtergrond paginakop',
            'workshop-camera' => 'Foto workshop camera',
            'workshop-darkroom' => 'Foto workshop donkere kamer',
        ],
        'sections' => [
            'header' => ['label' => 'Paginakop', 'fields' => [
                'workshops.hero_sub' => ['text', 'Introductie'],
            ]],
            'intro' => ['label' => 'Introductie', 'fields' => [
                'workshops.intro_title' => ['text', 'Titel'],
                'workshops.intro' => ['longtext', 'Tekst'],
            ]],
            'camera' => ['label' => 'Workshop camera', 'fields' => [
                'workshops.items.camera.title' => ['text', 'Titel'],
                'workshops.items.camera.text' => ['longtext', 'Tekst'],
            ]],
            'darkroom' => ['label' => 'Workshop donkere kamer', 'fields' => [
                'workshops.items.darkroom.title' => ['text', 'Titel'],
                'workshops.items.darkroom.text' => ['longtext', 'Tekst'],
            ]],
            'practical' => ['label' => 'Praktisch', 'fields' => [
                'workshops.facts_title' => ['text', 'Titel'],
                'workshops.facts.appointment' => ['text', 'Punt 1'],
                'workshops.facts.location' => ['text', 'Punt 2'],
                'workshops.facts.people' => ['text', 'Punt 3'],
                'workshops.facts.duration' => ['text', 'Punt 4'],
                'workshops.facts.price' => ['text', 'Punt 5'],
            ]],
            'cta' => ['label' => 'Afsluiting', 'fields' => [
                'workshops.cta_title' => ['text', 'Titel'],
                'workshops.cta_text' => ['longtext', 'Tekst'],
                'workshops.cta_button' => ['text', 'Knoptekst'],
            ]],
        ],
    ],

    'contact' => [
        'type' => 'contact', 'label' => 'Contact', 'sort' => 70, 'locked' => true,
        'images' => [
            'hero-contact' => 'Achtergrond paginakop',
        ],
        'sections' => [
            'header' => ['label' => 'Paginakop', 'fields' => [
                'contact_page.hero_sub' => ['text', 'Introductie'],
            ]],
            'intro' => ['label' => 'Introductie', 'fields' => [
                'contact_page.intro' => ['longtext', 'Tekst'],
            ]],
            'details' => ['label' => 'Gegevens en werkgebied', 'fields' => [
                'contact_page.details_title' => ['text', 'Titel gegevens'],
                'contact_page.area_title' => ['text', 'Titel werkgebied'],
                'contact_page.area_text' => ['longtext', 'Tekst werkgebied'],
                'contact_page.social_title' => ['text', 'Titel sociale media'],
            ]],
            'form' => ['label' => 'Formulier', 'fields' => [
                'contact_page.form_title' => ['text', 'Titel'],
            ]],
        ],
    ],
];
