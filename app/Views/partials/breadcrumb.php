<?php
/** Kruimelpad. Variabelen: items (lijst met label en url; de laatste heeft geen url). */
?>
<nav class="breadcrumb" aria-label="<?= e(t('portfolio.breadcrumb')) ?>">
    <ol>
<?php foreach ($items as $item): ?>
<?php if (!empty($item['url'])): ?>
        <li><a href="<?= e($item['url']) ?>"><?= e($item['label']) ?></a></li>
<?php else: ?>
        <li><span aria-current="page"><?= e($item['label']) ?></span></li>
<?php endif; ?>
<?php endforeach; ?>
    </ol>
</nav>
