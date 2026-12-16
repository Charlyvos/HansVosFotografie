<?php
/** Item toevoegen of bewerken. Variabelen: group, groupInfo, item (null = nieuw), languages, old, errors, formError. */
$names = ['nl' => 'Nederlands', 'en' => 'Engels'];
$isNew = $item === null;
$action = $isNew ? '/beheer/lijsten/' . $groupInfo[1] . '/nieuw/' : '/beheer/lijsten/' . (int)$item['id'] . '/';
$value = static fn (string $name, string $default): string => array_key_exists($name, $old) ? (string)$old[$name] : $default;
$error = static function (string $name) use ($errors): string {
    return isset($errors[$name]) ? '<p class="field-error" id="' . e(str_replace(':', '-', $name)) . '-error">' . e($errors[$name]) . '</p>' : '';
};
$describe = static fn (string $name): string => isset($errors[$name]) ? ' aria-invalid="true" aria-describedby="' . e(str_replace(':', '-', $name)) . '-error"' : '';
?>
<section class="panel">
    <p class="crumbs"><a href="/beheer/lijsten/">Boeken, publicaties, prijzen en exposities</a> / <?= e($groupInfo[0]) ?></p>
    <h1><?= $isNew ? 'Toevoegen: ' . e(strtolower($groupInfo[2])) : 'Item bewerken' ?></h1>
<?php if ($formError !== ''): ?>
    <p class="message message--error" role="alert"><?= e($formError) ?></p>
<?php endif; ?>
    <form method="post" action="<?= e($action) ?>" class="editor" novalidate>
        <?= \App\Core\Csrf::field() ?>
        <label for="year">Jaar (bijvoorbeeld 2019 of 2018-2020, mag leeg)</label>
        <input id="year" name="year" type="text" maxlength="<?= (int)\App\Admin\RecordAdmin::YEAR_MAX ?>" value="<?= e($value('year', $item['year'] ?? '')) ?>"<?= $describe('year') ?>>
        <?= $error('year') ?>
<?php foreach ($languages as $code): ?>
        <fieldset>
            <legend><?= e($names[$code] ?? strtoupper($code)) ?></legend>
            <label for="title-<?= e($code) ?>">Titel<?= $code === 'nl' ? '' : ' (leeg = Nederlandse titel)' ?></label>
            <input id="title-<?= e($code) ?>" name="title[<?= e($code) ?>]" type="text" maxlength="<?= (int)\App\Admin\RecordAdmin::TITLE_MAX ?>" value="<?= e($value('title:' . $code, $item['titles'][$code] ?? '')) ?>"<?= $code === 'nl' ? ' required' : '' ?><?= $describe('title:' . $code) ?>>
            <?= $error('title:' . $code) ?>
            <label for="detail-<?= e($code) ?>">Plaats, uitgever of toelichting<?= $code === 'nl' ? ' (mag leeg)' : ' (leeg = Nederlandse tekst)' ?></label>
            <input id="detail-<?= e($code) ?>" name="detail[<?= e($code) ?>]" type="text" maxlength="<?= (int)\App\Admin\RecordAdmin::DETAIL_MAX ?>" value="<?= e($value('detail:' . $code, $item['details'][$code] ?? '')) ?>"<?= $describe('detail:' . $code) ?>>
            <?= $error('detail:' . $code) ?>
        </fieldset>
<?php endforeach; ?>
        <div class="actions">
            <button class="btn" type="submit">Opslaan</button>
            <a class="link-button" href="/beheer/lijsten/">Annuleren</a>
        </div>
    </form>
</section>
