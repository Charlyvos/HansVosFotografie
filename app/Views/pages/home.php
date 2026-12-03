<?php
/**
 * Homepage. Volgorde en kleur: hero (donker), over Hans (licht), diensten (donker),
 * portfolioselectie (licht), contact (donker).
 * Verwachte variabelen: services, selection, selectionLayout, portfolioUrl, aboutUrl, servicesUrl, contactUrl, formToken.
 */
$facts = [
    ['icon' => 'camera', 'key' => 'since'],
    ['icon' => 'trophy', 'key' => 'awards'],
    ['icon' => 'frame', 'key' => 'exhibitions'],
    ['icon' => 'cap', 'key' => 'workshops'],
];
?>
<section class="hero" aria-labelledby="hero-title">
    <div class="hero__media">
        <?= partial('photo', ['slot' => 'hero', 'label' => t('home.hero.ph'), 'alt' => '', 'eager' => true, 'sizes' => '100vw']) ?>
    </div>
    <div class="container hero__inner">
        <h1 class="hero__title" id="hero-title">
            <span><?= e(t('home.hero.line1')) ?></span>
            <span><?= e(t('home.hero.line2')) ?></span>
        </h1>
        <p class="hero__text"><?= e(t('home.hero.text')) ?></p>
        <?= partial('button', ['href' => $portfolioUrl, 'label' => t('home.hero.cta'), 'variant' => 'outline-light']) ?>
    </div>
    <a class="scroll-cue" href="#over-hans"><span class="scroll-cue__line" aria-hidden="true"></span><span><?= e(t('home.hero.scroll')) ?></span><?= icon('arrow-down') ?></a>
</section>

<section class="section section--light" id="over-hans">
    <div class="container about">
        <div class="about__photo" data-reveal>
            <?= partial('photo', ['slot' => 'portrait', 'label' => t('home.about.ph'), 'alt' => '', 'class' => 'photo--landscape']) ?>
        </div>
        <div class="about__text" data-reveal style="--d: .08s">
            <?= partial('eyebrow', ['text' => t('home.about.eyebrow')]) ?>
            <h2 class="section__title"><?= e(t('home.about.title')) ?></h2>
            <p class="section__text"><?= e(t('home.about.text')) ?></p>
            <?= partial('button', ['href' => $aboutUrl, 'label' => t('home.about.cta'), 'variant' => 'outline-dark']) ?>
        </div>
        <ul class="facts" data-reveal style="--d: .16s">
<?php foreach ($facts as $fact): ?>
            <li><?= icon($fact['icon']) ?><span><?= e(t('home.about.facts.' . $fact['key'])) ?></span></li>
<?php endforeach; ?>
        </ul>
    </div>
</section>

<section class="section section--dark" id="diensten">
    <div class="container">
        <div class="section-head" data-reveal>
            <div class="section-head__text">
                <?= partial('eyebrow', ['text' => t('home.services.eyebrow')]) ?>
                <h2 class="section__title"><?= e(t('home.services.title')) ?></h2>
                <p class="section__text"><?= e(t('home.services.text')) ?></p>
            </div>
            <?= partial('button', ['href' => $servicesUrl, 'label' => t('home.services.cta'), 'variant' => 'outline-light']) ?>
        </div>
        <ul class="service-cards">
<?php foreach ($services as $i => $service): ?>
            <li data-reveal style="--d: <?= number_format($i * 0.08, 2, '.', '') ?>s">
                <a class="service-card" href="<?= e($service['url']) ?>">
                    <span class="service-card__no" aria-hidden="true"><?= sprintf('%02d', $i + 1) ?></span>
                    <?= partial('photo', ['slot' => $service['slot'], 'label' => $service['title'], 'alt' => '', 'sizes' => '(min-width: 62em) 22vw, (min-width: 36em) 45vw, 100vw']) ?>
                    <h3 class="service-card__title"><?= e($service['title']) ?></h3>
                    <p class="service-card__text"><?= e($service['text']) ?></p>
                    <span class="service-card__more"><span><?= e(t('home.services.more')) ?></span><?= icon('arrow-right') ?></span>
                </a>
            </li>
<?php endforeach; ?>
        </ul>
    </div>
</section>

<section class="section section--light" id="selectie">
    <div class="container">
        <div class="section-head section-head--compact" data-reveal>
            <div class="section-head__text">
                <?= partial('eyebrow', ['text' => t('home.showcase.eyebrow')]) ?>
                <h2 class="section__title"><?= e(t('home.showcase.title')) ?></h2>
            </div>
            <?= partial('button', ['href' => $portfolioUrl, 'label' => t('home.showcase.cta'), 'variant' => 'outline-dark']) ?>
        </div>
        <ul class="bento bento--selection">
<?php foreach ($selection as $n => $photo): ?>
<?php $cell = $selectionLayout[$n]; ?>
            <li class="bento__item is-<?= e($cell['shape']) ?><?= $cell['feature'] ? ' is-feature' : '' ?><?= $cell['mobileWide'] ? ' is-wide' : '' ?>" style="--c: <?= (int)$cell['c'] ?>; --r: <?= (int)$cell['r'] ?>; --w: <?= (int)$cell['w'] ?>; --h: <?= (int)$cell['h'] ?>">
                <?= partial('photo', [
                    'image' => $photo['image'],
                    'slot' => $photo['slot'],
                    'label' => $photo['label'],
                    'alt' => $photo['alt'],
                    'sizes' => '(min-width: 62em) ' . (int)round($cell['w'] * 100 / 12) . 'vw, 100vw',
                ]) ?>
            </li>
<?php endforeach; ?>
        </ul>
    </div>
</section>

<section class="section section--dark contact" id="contact">
    <div class="contact__media" aria-hidden="true">
        <?= partial('photo', ['slot' => 'contact-bg', 'label' => t('home.contact.ph'), 'alt' => '']) ?>
    </div>
    <div class="container split split--form">
        <div class="split__text" data-reveal>
            <?= partial('eyebrow', ['text' => t('home.contact.eyebrow')]) ?>
            <h2 class="section__title"><?= e(t('home.contact.title')) ?></h2>
            <p class="section__text"><?= e(t('home.contact.text')) ?></p>
        </div>
        <div data-reveal style="--d: .08s">
            <?= partial('contact-form', ['action' => $contactUrl, 'token' => $formToken, 'variant' => 'dark', 'showSubject' => false, 'idPrefix' => 'hf']) ?>
        </div>
    </div>
</section>
