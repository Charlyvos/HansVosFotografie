<?php
/** Diensten. Verwachte variabelen: services, portfolioUrl, printsUrl, contactUrl. */
?>
<?= partial('page-hero', [
    'title' => t('nav.services'),
    'intro' => t('services.hero_sub'),
    'slot' => 'hero-services',
    'slotLabel' => t('services.hero_ph'),
]) ?>

<section class="section section--light">
    <div class="container">
        <div class="intro" data-reveal>
            <h2 class="section__title"><?= e(t('services.intro_title')) ?></h2>
            <p class="section__text"><?= e(t('services.intro')) ?><?= todo() ?></p>
        </div>
        <div class="service-grid">
<?php foreach ($services as $i => $service): ?>
            <article class="service" id="<?= e($service['slug']) ?>" data-reveal style="--d: <?= number_format(($i % 3) * 0.08, 2, '.', '') ?>s">
<?php foreach ($service['aliases'] ?? [] as $alias): ?><span class="anchor-alias" id="<?= e($alias) ?>"></span><?php endforeach; ?>
                <?= partial('photo', ['image' => $service['image'] ?? null, 'slot' => $service['slot'], 'label' => $service['title'], 'alt' => '', 'class' => 'photo--service', 'sizes' => '(min-width: 62em) 30vw, (min-width: 48em) 45vw, 100vw']) ?>
                <h3 class="service__title"><?= e($service['title']) ?></h3>
                <p class="service__text"><?= e($service['text']) ?></p>
            </article>
<?php endforeach; ?>
        </div>
    </div>
</section>

<section class="section section--dark">
    <div class="container cta" data-reveal>
        <div>
            <?= partial('eyebrow', ['text' => t('nav.contact')]) ?>
            <h2 class="section__title"><?= e(t('services.cta_title')) ?></h2>
            <p class="section__text"><?= e(t('services.cta_text')) ?></p>
            <p class="section__text cta__links">
                <a class="text-link" href="<?= e($portfolioUrl) ?>"><span><?= e(t('services.portfolio_link')) ?></span><?= icon('arrow-right') ?></a>
                <a class="text-link" href="<?= e($printsUrl) ?>"><span><?= e(t('services.prints_link')) ?></span><?= icon('arrow-right') ?></a>
            </p>
        </div>
        <?= partial('button', ['href' => $contactUrl . '?' . t('contact_form.subject_param') . '=assignment', 'label' => t('services.cta_button'), 'variant' => 'outline-light']) ?>
    </div>
</section>
