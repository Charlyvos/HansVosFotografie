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
 * In milestone 1 en 2.1 is de lijst leeg: er is geen enkel veld rich text. Velden activeren hoort bij een volgende milestone,
 * samen met de server-side verwerking in het paginabeheer (zie docs/RICH_TEXT.md).
 * Sleutels zijn de veldsleutels uit config/page_types.php, bijvoorbeeld 'about.intro_2'.
 * Formaat: een map sleutel => inhoudsprofiel voor de editor, 'L' (beperkt: vet, cursief, links) of 'V' (uitgebreid: ook
 * koppen en lijsten), bijvoorbeeld ['about.intro_1' => 'L', 'about.style_text' => 'V']. Een gewone lijst met sleutels mag ook
 * en krijgt profiel L.
 */
return [
    'fields' => [],
];
