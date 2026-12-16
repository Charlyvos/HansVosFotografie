<?php
declare(strict_types=1);

/**
 * Velden die rich text (opgemaakte tekst) MOGEN bevatten, zie App\Core\Rich en docs/RICH_TEXT.md.
 *
 * Een veld wordt pas als HTML weergegeven als aan twee voorwaarden is voldaan:
 *   1. de sleutel staat hieronder, en
 *   2. de opgeslagen waarde is expliciet als rich text opgeslagen (page_content.field_type = 'richtext').
 * Oude, platte teksten blijven daardoor gewone tekst en worden precies zoals voorheen geescaped weergegeven.
 *
 * Sinds ronde 2 staan hier de twee langere teksten van de contactpagina; het paginabeheer slaat ze server-side opgeschoond op
 * (Rich::prepare) en de contactpagina toont ze met rich() (zie docs/RICH_TEXT.md).
 * Sleutels zijn de veldsleutels uit config/page_types.php, bijvoorbeeld 'about.intro_2'.
 * Formaat: een map sleutel => inhoudsprofiel voor de editor, 'L' (beperkt: vet, cursief, links) of 'V' (uitgebreid: ook
 * koppen en lijsten), bijvoorbeeld ['about.intro_1' => 'L', 'about.style_text' => 'V']. Een gewone lijst met sleutels mag ook
 * en krijgt profiel L.
 */
return [
    // Ronde 2: alleen de twee langere teksten van de contactpagina. Profiel L: vet, cursief en links.
    'fields' => [
        'contact_page.intro' => 'L',
        'contact_page.area_text' => 'L',
    ],
];
