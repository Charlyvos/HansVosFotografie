<?php
/** Contact. Verwachte variabelen: form (values, errors, sent), formToken, details, social, contactUrl, debug. */
$hasDetails = $details['email'] !== '' || $details['phone'] !== '' || $details['address'] !== [];
?>
<?= partial('page-hero', [
    'title' => t('nav.contact'),
    'intro' => t('contact_page.hero_sub'),
    'slot' => 'hero-contact',
    'slotLabel' => t('contact_page.hero_ph'),
]) ?>

<section class="section section--light">
    <div class="container contact-page">
        <div class="contact-page__info" data-reveal>
            <p class="lead"><?= e(t('contact_page.intro')) ?></p>

<?php if ($hasDetails || !empty($debug)): ?>
            <h2 class="columns__title"><?= e(t('contact_page.details_title')) ?></h2>
<?php if ($hasDetails): ?>
            <ul class="contact-details">
<?php if ($details['email'] !== ''): ?>
                <li><span class="contact-details__label"><?= e(t('contact_page.email')) ?></span><a href="mailto:<?= e($details['email']) ?>"><?= e($details['email']) ?></a></li>
<?php endif; ?>
<?php if ($details['phone'] !== ''): ?>
                <li><span class="contact-details__label"><?= e(t('contact_page.phone')) ?></span><a href="tel:<?= e((string)preg_replace('/[^+\d]/', '', $details['phone'])) ?>"><?= e($details['phone']) ?></a></li>
<?php endif; ?>
<?php if ($details['address'] !== []): ?>
                <li><span class="contact-details__label"><?= e(t('contact_page.address')) ?></span><span><?= implode('<br>', array_map('e', $details['address'])) ?></span></li>
<?php endif; ?>
            </ul>
<?php else: ?>
            <p class="section__text"><?= e(t('contact_page.details_pending')) ?><?= todo() ?></p>
<?php endif; ?>
<?php endif; ?>

            <h2 class="columns__title"><?= e(t('contact_page.area_title')) ?></h2>
            <p class="section__text"><?= e(t('contact_page.area_text')) ?></p>

<?php if ($social !== []): ?>
            <h2 class="columns__title"><?= e(t('contact_page.social_title')) ?></h2>
            <ul class="social social--dark">
<?php foreach ($social as $item): ?>
                <li><a href="<?= e($item['url']) ?>" rel="noopener" aria-label="<?= e($item['name']) ?>"><?= icon($item['key']) ?></a></li>
<?php endforeach; ?>
            </ul>
<?php endif; ?>
        </div>

        <div class="contact-page__form" data-reveal style="--d: .08s" id="bericht">
<?php if (!empty($form['sent'])): ?>
            <div class="notice notice--success" role="status">
                <h2 class="notice__title"><?= e(t('contact_form.sent_title')) ?></h2>
                <p><?= e(t('contact_form.sent_text')) ?></p>
            </div>
<?php else: ?>
            <h2 class="columns__title"><?= e(t('contact_page.form_title')) ?></h2>
            <?= partial('contact-form', [
                'action' => $contactUrl . '#bericht',
                'token' => $formToken,
                'variant' => 'light',
                'showSubject' => true,
                'idPrefix' => 'cp',
                'values' => $form['values'] ?? [],
                'errors' => $form['errors'] ?? [],
            ]) ?>
<?php endif; ?>
        </div>
    </div>
</section>
