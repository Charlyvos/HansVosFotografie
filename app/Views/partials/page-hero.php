<?php
/**
 * Paginakop voor binnenpagina's (de header ligt er transparant overheen).
 * Variabelen: title, eyebrow (optioneel), intro (optioneel), slot en slotLabel (optioneel: achtergrondfoto of placeholder).
 */
$eyebrow = $eyebrow ?? '';
$intro = $intro ?? '';
$slot = $slot ?? '';
$slotLabel = $slotLabel ?? '';
?>
<section class="page-hero<?= $slot !== '' ? ' page-hero--photo' : '' ?>">
<?php if ($slot !== ''): ?>
    <div class="page-hero__media" aria-hidden="true">
        <?= partial('photo', ['slot' => $slot, 'decorative' => true, 'label' => $slotLabel, 'alt' => '', 'eager' => true]) ?>
    </div>
<?php endif; ?>
    <div class="container page-hero__inner">
<?php if ($eyebrow !== ''): ?>
        <?= partial('eyebrow', ['text' => $eyebrow]) ?>
<?php endif; ?>
        <h1 class="page-hero__title"><?= e($title) ?></h1>
<?php if ($intro !== ''): ?>
        <p class="page-hero__intro"><?= e($intro) ?></p>
<?php endif; ?>
    </div>
</section>
