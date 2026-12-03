<?php
/**
 * Knop als link. Variabelen: href, label, variant (outline-light, outline-dark, solid-dark, solid-light),
 * icon (optioneel, standaard arrow-right, '' voor geen).
 */
$variant = $variant ?? 'outline-light';
$icon = $icon ?? 'arrow-right';
?>
<a class="btn btn--<?= e($variant) ?>" href="<?= e($href) ?>"><span><?= e($label) ?></span><?= $icon !== '' ? icon($icon) : '' ?></a>
