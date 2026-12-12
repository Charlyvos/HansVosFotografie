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
 * In milestone 1 is de lijst leeg: er is nog geen editor en geen enkel veld is rich text.
 * Sleutels zijn de veldsleutels uit config/page_types.php, bijvoorbeeld 'about.intro_2'.
 */
return [
    'fields' => [],
];
