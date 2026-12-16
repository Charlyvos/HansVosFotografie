<?php
/** Categorie toevoegen of bewerken. Variabelen: category (null = nieuw), languages, old, errors, formError. */
$names = ['nl' => 'Nederlands', 'en' => 'Engels'];
$isNew = $category === null;
$action = $isNew ? '/beheer/categorieen/nieuw/' : '/beheer/categorieen/' . (int)$category['id'] . '/';
?>
<section class="panel">
    <p class="crumbs"><a href="/beheer/categorieen/">Categorieën</a> / <?= $isNew ? 'Nieuw' : 'Bewerken' ?></p>
    <h1><?= $isNew ? 'Categorie toevoegen' : 'Categorie bewerken' ?></h1>
<?php if ($formError !== ''): ?>
    <p class="message message--error" role="alert"><?= e($formError) ?></p>
<?php endif; ?>
    <form method="post" action="<?= e($action) ?>" class="editor" novalidate>
        <?= \App\Core\Csrf::field() ?>
<?php foreach ($languages as $code): ?>
<?php $name = 'title:' . $code; $current = $category['titles'][$code] ?? ''; ?>
        <label for="title-<?= e($code) ?>">Naam (<?= e(strtolower($names[$code] ?? $code)) ?>)</label>
        <input id="title-<?= e($code) ?>" name="title[<?= e($code) ?>]" type="text" maxlength="<?= (int)\App\Admin\CategoryAdmin::TITLE_MAX ?>" value="<?= e(array_key_exists($name, $old) ? $old[$name] : $current) ?>" required<?= isset($errors[$name]) ? ' aria-invalid="true" aria-describedby="title-' . e($code) . '-error"' : '' ?>>
<?php if (isset($errors[$name])): ?>
        <p class="field-error" id="title-<?= e($code) ?>-error"><?= e($errors[$name]) ?></p>
<?php endif; ?>
<?php endforeach; ?>
        <p class="hint"><?= $isNew ? 'Het adres van het tabblad wordt afgeleid van de naam en verandert daarna niet meer.' : 'Het adres van het tabblad verandert niet bij een andere naam.' ?></p>
        <div class="actions">
            <button class="btn" type="submit">Opslaan</button>
            <a class="link-button" href="/beheer/categorieen/">Annuleren</a>
        </div>
    </form>
</section>
