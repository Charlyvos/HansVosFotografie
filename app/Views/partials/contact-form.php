<?php
/**
 * Contactformulier. Variabelen: action, token, variant ('dark' of 'light'), showSubject, idPrefix,
 * values, errors (optioneel).
 */
$variant = $variant ?? 'dark';
$showSubject = $showSubject ?? false;
$id = $idPrefix ?? 'cf';
$values = $values ?? [];
$errors = $errors ?? [];
$value = static fn (string $key): string => (string)($values[$key] ?? '');
$describe = static fn (string $key): string => isset($errors[$key]) ? ' aria-invalid="true" aria-describedby="' . $id . '-' . $key . '-error"' : '';
?>
<form class="form form--<?= e($variant) ?>" method="post" action="<?= e($action) ?>">
<?php if (!empty($errors['form'])): ?>
    <p class="form__error form__error--general" role="alert"><?= e($errors['form']) ?></p>
<?php endif; ?>
    <div class="form__row">
        <div class="form__field">
            <label class="sr-only" for="<?= e($id) ?>-name"><?= e(t('contact_form.name')) ?></label>
            <input id="<?= e($id) ?>-name" name="name" type="text" autocomplete="name" maxlength="100" value="<?= e($value('name')) ?>" placeholder="<?= e(t('contact_form.name')) ?> *" required<?= $describe('name') ?>>
<?php if (!empty($errors['name'])): ?>
            <p class="form__error" id="<?= e($id) ?>-name-error"><?= e($errors['name']) ?></p>
<?php endif; ?>
        </div>
        <div class="form__field">
            <label class="sr-only" for="<?= e($id) ?>-email"><?= e(t('contact_form.email')) ?></label>
            <input id="<?= e($id) ?>-email" name="email" type="email" autocomplete="email" maxlength="190" value="<?= e($value('email')) ?>" placeholder="<?= e(t('contact_form.email')) ?> *" required<?= $describe('email') ?>>
<?php if (!empty($errors['email'])): ?>
            <p class="form__error" id="<?= e($id) ?>-email-error"><?= e($errors['email']) ?></p>
<?php endif; ?>
        </div>
    </div>
<?php if ($showSubject): ?>
    <div class="form__field">
        <label class="sr-only" for="<?= e($id) ?>-subject"><?= e(t('contact_form.subject')) ?></label>
        <select id="<?= e($id) ?>-subject" name="subject">
            <option value=""><?= e(t('contact_form.subject_placeholder')) ?></option>
<?php foreach (['general', 'assignment', 'print', 'workshop'] as $subject): ?>
            <option value="<?= e($subject) ?>"<?= $value('subject') === $subject ? ' selected' : '' ?>><?= e(t('contact_form.subjects.' . $subject)) ?></option>
<?php endforeach; ?>
        </select>
    </div>
<?php endif; ?>
    <div class="form__field">
        <label class="sr-only" for="<?= e($id) ?>-message"><?= e(t('contact_form.message')) ?></label>
        <textarea id="<?= e($id) ?>-message" name="message" rows="6" maxlength="5000" placeholder="<?= e(t('contact_form.message')) ?> *" required<?= $describe('message') ?>><?= e($value('message')) ?></textarea>
<?php if (!empty($errors['message'])): ?>
        <p class="form__error" id="<?= e($id) ?>-message-error"><?= e($errors['message']) ?></p>
<?php endif; ?>
    </div>
    <div class="form__hp" aria-hidden="true">
        <label>Website <input type="text" name="website" tabindex="-1" autocomplete="off"></label>
    </div>
    <input type="hidden" name="ft" value="<?= e($token) ?>">
    <button class="btn btn--block <?= $variant === 'light' ? 'btn--solid-dark' : 'btn--solid-light' ?>" type="submit"><span><?= e(t('contact_form.send')) ?></span><?= icon('arrow-right') ?></button>
</form>
