<?php
/**
 * Categoriepagina met fotoraster en paginering.
 * Verwachte variabelen: category, photos, pagination, filter, others, portfolioUrl, breadcrumb.
 */
?>
<?= partial('page-hero', [
    'title' => $category['title'],
    'breadcrumb' => $breadcrumb,
    'slot' => 'hero-cat-' . $category['key'],
    'slotLabel' => $category['title'],
]) ?>

<section class="section section--light" aria-label="<?= e($category['title']) ?>">
    <div class="container">
        <nav class="filter-nav" aria-label="<?= e(t('portfolio.filter')) ?>">
            <ul>
<?php foreach ($filter as $item): ?>
                <li><a href="<?= e($item['url']) ?>"<?= $item['current'] ? ' aria-current="page"' : '' ?>><?= e($item['label']) ?></a></li>
<?php endforeach; ?>
            </ul>
        </nav>

        <ul class="photo-grid">
<?php foreach ($photos as $photo): ?>
            <li>
                <?= partial('photo', ['slot' => $photo['slot'], 'label' => $photo['label'], 'alt' => $photo['alt'], 'class' => 'photo--grid']) ?>
            </li>
<?php endforeach; ?>
        </ul>

<?php if ($pagination['total'] > 1): ?>
        <?= partial('pagination', [
            'current' => $pagination['page'],
            'total' => $pagination['total'],
            'baseUrl' => $pagination['baseUrl'],
            'param' => $pagination['param'],
        ]) ?>
<?php endif; ?>
    </div>
</section>

<section class="section section--dark">
    <div class="container split">
        <div class="split__text" data-reveal>
            <?= partial('eyebrow', ['text' => t('portfolio.eyebrow')]) ?>
            <h2 class="section__title"><?= e(t('portfolio.more_title')) ?></h2>
            <?= partial('button', ['href' => $portfolioUrl, 'label' => t('portfolio.back'), 'variant' => 'outline-light', 'icon' => 'arrow-left']) ?>
        </div>
        <ul class="tile-grid tile-grid--three">
<?php foreach ($others as $i => $other): ?>
            <li data-reveal style="--d: <?= number_format($i * 0.08, 2, '.', '') ?>s">
                <a class="tile" href="<?= e($other['url']) ?>">
                    <?= partial('photo', ['slot' => $other['slot'], 'label' => $other['title'], 'alt' => '', 'class' => 'photo--tile']) ?>
                    <span class="tile__caption"><?= e($other['title']) ?></span>
                </a>
            </li>
<?php endforeach; ?>
        </ul>
    </div>
</section>
