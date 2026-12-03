<?php
/** Over Hans. Verwachte variabelen: publications, portfolioUrl, contactUrl. */
$facts = [
    ['icon' => 'frame', 'key' => 'born'],
    ['icon' => 'camera', 'key' => 'since'],
    ['icon' => 'cap', 'key' => 'education'],
    ['icon' => 'trophy', 'key' => 'freelance'],
];
?>
<?= partial('page-hero', [
    'title' => t('nav.about'),
    'intro' => t('about.hero_sub'),
    'slot' => 'hero-about',
    'slotLabel' => t('about.hero_ph'),
]) ?>

<section class="section section--light">
    <div class="container about">
        <div class="about__photo" data-reveal>
            <?= partial('photo', ['slot' => 'about-photo', 'label' => t('about.photo_ph'), 'alt' => '', 'class' => 'photo--portrait']) ?>
        </div>
        <div class="about__text" data-reveal style="--d: .08s">
            <p class="lead"><?= e(t('about.intro_1')) ?></p>
            <p class="section__text"><?= e(t('about.intro_2')) ?></p>
            <div class="button-row">
                <?= partial('button', ['href' => $portfolioUrl, 'label' => t('about.cta_portfolio'), 'variant' => 'solid-dark']) ?>
                <?= partial('button', ['href' => $contactUrl, 'label' => t('about.cta_contact'), 'variant' => 'outline-dark']) ?>
            </div>
        </div>
        <ul class="facts" data-reveal style="--d: .16s" aria-label="<?= e(t('about.facts_title')) ?>">
<?php foreach ($facts as $fact): ?>
            <li><?= icon($fact['icon']) ?><span><?= e(t('about.facts.' . $fact['key'])) ?></span></li>
<?php endforeach; ?>
        </ul>
    </div>
</section>

<section class="section section--dark">
    <div class="container columns">
        <div class="columns__item" data-reveal>
            <h2 class="columns__title"><?= e(t('about.style_title')) ?></h2>
            <p class="section__text"><?= e(t('about.style_text')) ?></p>
        </div>
        <div class="columns__item" data-reveal style="--d: .08s">
            <h2 class="columns__title"><?= e(t('about.drone_title')) ?></h2>
            <p class="section__text"><?= e(t('about.drone_text')) ?></p>
        </div>
        <div class="columns__item" data-reveal style="--d: .16s">
            <h2 class="columns__title"><?= e(t('about.area_title')) ?></h2>
            <p class="section__text"><?= e(t('about.area_text')) ?></p>
        </div>
    </div>
</section>

<section class="section section--light">
    <div class="container">
        <h2 class="section__title records-title" data-reveal><?= e(t('about.publications_title')) ?></h2>
        <div class="records">
<?php foreach (['books', 'publications', 'awards', 'exhibitions'] as $i => $group): ?>
            <section class="record-group" data-reveal style="--d: <?= number_format(($i % 2) * 0.08, 2, '.', '') ?>s">
                <h3 class="record-group__title"><?= e(t('about.pub.' . $group)) ?></h3>
<?php if (($publications[$group] ?? []) === []): ?>
                <p class="record-group__empty"><?= e(t('about.pub_pending')) ?><?= todo() ?></p>
<?php else: ?>
                <ul class="record-list">
<?php foreach ($publications[$group] as $item): ?>
                    <li>
                        <span class="record-list__year"><?= e($item['year']) ?></span>
                        <span class="record-list__text"><?= e($item['title']) ?><?= $item['detail'] !== '' ? '<span class="record-list__detail">' . e($item['detail']) . '</span>' : '' ?></span>
                    </li>
<?php endforeach; ?>
                </ul>
<?php endif; ?>
            </section>
<?php endforeach; ?>
        </div>
    </div>
</section>

<section class="section section--dark">
    <div class="container cta" data-reveal>
        <div>
            <?= partial('eyebrow', ['text' => t('nav.contact')]) ?>
            <h2 class="section__title"><?= e(t('about.cta_title')) ?></h2>
            <p class="section__text"><?= e(t('about.cta_text')) ?></p>
        </div>
        <?= partial('button', ['href' => $contactUrl, 'label' => t('about.cta_contact'), 'variant' => 'outline-light']) ?>
    </div>
</section>
