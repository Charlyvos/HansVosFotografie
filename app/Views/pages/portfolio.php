<?php
/**
 * Portfolio: een pagina met een tabblad per categorie en per tabblad een masonry-raster.
 * Masonry met CSS-kolommen: foto's behouden hun eigen beeldverhouding en staan direct onder elkaar in kolommen.
 * Verwachte variabelen: tabs (met photos), slugMap.
 * Zonder JavaScript staan alle categorieen onder elkaar; met JavaScript is er een tabblad tegelijk zichtbaar.
 */
?>
<?= partial('page-hero', [
    'title' => t('nav.portfolio'),
    'intro' => t('portfolio.intro'),
    'slot' => 'hero-portfolio',
    'slotLabel' => t('portfolio.hero_ph'),
]) ?>

<section class="section section--light portfolio" data-portfolio data-slugs="<?= e((string)json_encode($slugMap, JSON_UNESCAPED_UNICODE)) ?>">
    <div class="container">
        <div class="tabs" role="tablist" aria-label="<?= e(t('portfolio.categories')) ?>" data-tablist>
<?php foreach ($tabs as $i => $tab): ?>
            <a class="tabs__tab" role="tab" id="tab-<?= e($tab['slug']) ?>" href="#<?= e($tab['slug']) ?>" aria-controls="<?= e($tab['slug']) ?>" aria-selected="<?= $i === 0 ? 'true' : 'false' ?>" data-tab="<?= e($tab['slug']) ?>"><?= e($tab['title']) ?></a>
<?php endforeach; ?>
        </div>

        <div class="portfolio__panels">
<?php foreach ($tabs as $tab): ?>
            <section class="portfolio__panel" id="<?= e($tab['slug']) ?>" role="tabpanel" aria-labelledby="tab-<?= e($tab['slug']) ?>" data-panel="<?= e($tab['slug']) ?>">
                <h2 class="portfolio__panel-title"><?= e($tab['title']) ?></h2>
<?php if ($tab['photos'] === []): ?>
                <p class="portfolio__empty"><?= e(t('portfolio.empty')) ?></p>
<?php else: ?>
                <ul class="masonry">
<?php foreach ($tab['photos'] as $photo): ?>
                    <li class="masonry__item">
                        <?= partial('photo', [
                            'image' => $photo['image'],
                            'slot' => $photo['slot'],
                            'label' => $photo['label'],
                            'alt' => $photo['alt'],
                            'ratio' => $photo['ratio'] ?? '3 / 2',
                            'sizes' => '(min-width: 62em) 30vw, (min-width: 36em) 48vw, 100vw',
                        ]) ?>
                    </li>
<?php endforeach; ?>
                </ul>
<?php endif; ?>
            </section>
<?php endforeach; ?>
        </div>
    </div>
</section>
