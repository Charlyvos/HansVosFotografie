<?php
/** Placeholder voor pagina's die nog niet zijn uitgewerkt. Verwachte variabelen: heading, routeKey, lang, alternates, canonical, debug. */
?>
<?= partial('page-hero', ['title' => $heading]) ?>

<section class="section section--light">
    <div class="container">
        <div class="prose">
        <p><?= e(t('placeholder')) ?></p>
<?php if (!empty($debug)): ?>
        <aside class="debug">
            <h2>Lokale debuginformatie</h2>
            <dl>
                <dt>Route</dt><dd><?= e($routeKey) ?></dd>
                <dt>Taal</dt><dd><?= e($lang) ?></dd>
                <dt>Canonical</dt><dd><?= e($canonical) ?></dd>
<?php foreach ($alternates as $code => $href): ?>
                <dt>hreflang <?= e((string)$code) ?></dt><dd><?= e($href) ?></dd>
<?php endforeach; ?>
            </dl>
        </aside>
<?php endif; ?>
        </div>
    </div>
</section>
