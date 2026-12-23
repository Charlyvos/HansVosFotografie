<?php
/**
 * Foto of placeholder. Variabelen:
 *   image  uit de database: src, srcset, width, height (optioneel)
 *   slot   naam van een afbeeldingsplek: een in het CMS gekozen foto (zie app/Core/PageImages.php), anders een testfoto
 *          (public/assets/img/slots/{slot}.jpg, zie app/Core/Slots.php), anders een placeholder
 *   label  tekst op de placeholder
 *   alt    alternatieve tekst ('' = decoratief)
 *   decorative  true voor achtergronden: nooit een alt-tekst. Anders geldt bij een lege alt die uit de mediabibliotheek
 *   class  extra CSS-klassen (formaat, bijvoorbeeld photo--tile)
 *   sizes  sizes-attribuut bij srcset (standaard 100vw)
 *   ratio  beeldverhouding als CSS-waarde (bijvoorbeeld '3 / 2'); de foto wordt dan nooit bijgesneden
 *   eager  true voor foto's boven de vouw
 */
$image = $image ?? null;
$slot = $slot ?? '';
$class = $class ?? '';
$alt = $alt ?? '';
$eager = $eager ?? false;
$label = $label ?? '';
$sizes = $sizes ?? '100vw';
$ratio = isset($ratio) && preg_match('#^\d+ / \d+$#', (string)$ratio) === 1 ? (string)$ratio : '';
// Volgorde: foto uit de aanroep, dan een in het CMS gekozen afbeelding voor deze plek en taal, dan de testfoto/placeholder.
$found = $image
    ?? ($slot !== '' ? \App\Core\PageImages::find($slot, \App\Core\Lang::current()) : null)
    ?? \App\Core\Slots::find($slot);
if ($alt === '' && empty($decorative) && !empty($found['alt'])) {
    $alt = (string)$found['alt'];
}
$tone = abs(crc32($slot !== '' ? $slot : $label)) % 4;
?>
<div class="photo <?= e($class) ?>"<?= $ratio !== '' ? ' style="aspect-ratio: ' . e($ratio) . '"' : '' ?>>
<?php if ($found !== null): ?>
    <img src="<?= e($found['src']) ?>"<?= !empty($found['srcset']) ? ' srcset="' . e($found['srcset']) . '" sizes="' . e($sizes) . '"' : '' ?><?= !empty($found['width']) ? ' width="' . (int)$found['width'] . '"' : '' ?><?= !empty($found['height']) ? ' height="' . (int)$found['height'] . '"' : '' ?> alt="<?= e($alt) ?>"<?= $eager ? ' fetchpriority="high"' : ' loading="lazy" decoding="async"' ?>>
<?php else: ?>
    <div class="photo__ph photo__ph--t<?= $tone ?>"<?= $alt === '' ? ' aria-hidden="true"' : ' role="img" aria-label="' . e($alt) . '"' ?>>
        <span class="photo__ph-tag"><?= e(t('placeholder_tag')) ?></span>
        <span class="photo__ph-label"><?= e($label) ?></span>
    </div>
<?php endif; ?>
</div>
