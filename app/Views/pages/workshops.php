<?php
/** Workshops. Verwachte variabelen: contactUrl. */
$workshops = ['camera', 'darkroom'];
$facts = ['appointment', 'location', 'people', 'duration', 'price'];
?>
<?= partial('page-hero', [
    'title' => t('nav.workshops'),
    'intro' => t('workshops.hero_sub'),
    'slot' => 'hero-workshops',
    'slotLabel' => t('workshops.hero_ph'),
]) ?>

<section class="section section--light">
    <div class="container">
        <div class="intro" data-reveal>
            <h2 class="section__title"><?= e(t('workshops.intro_title')) ?></h2>
            <p class="section__text"><?= e(t('workshops.intro')) ?></p>
        </div>
        <div class="workshop-grid">
<?php foreach ($workshops as $i => $key): ?>
            <article class="workshop" data-reveal style="--d: <?= number_format($i * 0.08, 2, '.', '') ?>s">
                <?= partial('photo', ['slot' => 'workshop-' . $key, 'label' => t('workshops.items.' . $key . '.ph'), 'alt' => '', 'class' => 'photo--wide', 'sizes' => '(min-width: 48em) 45vw, 100vw']) ?>
                <h3 class="service__title"><?= e(t('workshops.items.' . $key . '.title')) ?></h3>
                <p class="service__text"><?= e(t('workshops.items.' . $key . '.text')) ?></p>
            </article>
<?php endforeach; ?>
        </div>
        <div class="practical" data-reveal>
            <h3 class="columns__title"><?= e(t('workshops.facts_title')) ?></h3>
            <ul class="checklist checklist--columns">
<?php foreach ($facts as $key): ?>
                <li><?= icon('check') ?><span><?= e(t('workshops.facts.' . $key)) ?></span></li>
<?php endforeach; ?>
            </ul>
        </div>
    </div>
</section>

<section class="section section--dark">
    <div class="container cta" data-reveal>
        <div>
            <?= partial('eyebrow', ['text' => t('nav.workshops')]) ?>
            <h2 class="section__title"><?= e(t('workshops.cta_title')) ?></h2>
            <p class="section__text"><?= e(t('workshops.cta_text')) ?></p>
        </div>
        <?= partial('button', ['href' => $contactUrl . '?' . t('contact_form.subject_param') . '=workshop', 'label' => t('workshops.cta_button'), 'variant' => 'outline-light']) ?>
    </div>
</section>
