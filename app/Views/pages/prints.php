<?php
/** Fotoprints. Verwachte variabelen: portfolioUrl, contactUrl. */
$materials = [
    ['key' => 'color', 'todo' => false],
    ['key' => 'bw', 'todo' => true],
    ['key' => 'packaging', 'todo' => false],
    ['key' => 'abroad', 'todo' => false],
];
?>
<?= partial('page-hero', [
    'title' => t('nav.prints'),
    'intro' => t('prints.hero_sub'),
    'slot' => 'hero-prints',
    'slotLabel' => t('prints.hero_ph'),
]) ?>

<section class="section section--light">
    <div class="container split">
        <div class="split__text" data-reveal>
            <h2 class="section__title"><?= e(t('prints.intro_title')) ?></h2>
            <p class="section__text"><?= e(t('prints.intro')) ?></p>
            <div class="button-row">
                <?= partial('button', ['href' => $contactUrl . '?' . t('contact_form.subject_param') . '=print', 'label' => t('prints.order_button'), 'variant' => 'solid-dark']) ?>
                <?= partial('button', ['href' => $portfolioUrl, 'label' => t('prints.portfolio_button'), 'variant' => 'outline-dark']) ?>
            </div>
        </div>
        <div class="print-info" data-reveal style="--d: .08s">
            <h3 class="columns__title"><?= e(t('prints.materials_title')) ?></h3>
            <ul class="checklist">
<?php foreach ($materials as $item): ?>
                <li><?= icon('check') ?><span><?= e(t('prints.materials.' . $item['key'])) ?><?= $item['todo'] ? todo() : '' ?></span></li>
<?php endforeach; ?>
            </ul>
            <h3 class="columns__title"><?= e(t('prints.sizes_title')) ?></h3>
            <p class="section__text"><?= e(t('prints.sizes_text')) ?><?= todo() ?></p>
        </div>
    </div>
</section>

<section class="section section--dark">
    <div class="container">
        <h2 class="columns__title" data-reveal><?= e(t('prints.examples_title')) ?></h2>
        <ul class="example-grid">
<?php for ($n = 1; $n <= 2; $n++): ?>
            <li data-reveal style="--d: <?= number_format(($n - 1) * 0.08, 2, '.', '') ?>s">
                <?= partial('photo', ['slot' => 'print-example-' . $n, 'label' => t('prints.example_ph') . ' ' . $n, 'alt' => '', 'class' => 'photo--wide', 'sizes' => '(min-width: 48em) 45vw, 100vw']) ?>
            </li>
<?php endfor; ?>
        </ul>
    </div>
</section>
