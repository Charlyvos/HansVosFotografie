<?php
/** Taalwisselaar (NL / EN). Variabelen: switch. */
?>
<ul class="lang-switch">
<?php foreach ($switch as $item): ?>
    <li><a href="<?= e($item['url']) ?>" lang="<?= e($item['code']) ?>" hreflang="<?= e($item['code']) ?>" title="<?= e($item['label']) ?>"<?= $item['current'] ? ' aria-current="true"' : '' ?>><?= e(strtoupper($item['code'])) ?></a></li>
<?php endforeach; ?>
</ul>
