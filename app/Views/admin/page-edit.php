<?php
/**
 * Pagina-editor voor een pagina in een taal.
 * Variabelen: editor (zie PageAdmin::editor), old, errors, formError, flash, tabs, langName, publicUrl.
 * Bij een fout bevat old de ingevoerde waarden; anders leeg (dan geldt de waarde uit de database).
 */
$key = $editor['key'];
$lang = $editor['lang'];
$action = '/beheer/paginas/' . $key . '/' . $lang . '/';

$value = static fn (string $name, string $default): string => array_key_exists($name, $old) ? (string)$old[$name] : $default;
$domId = static fn (string $name): string => 'f-' . (string)preg_replace('/[^A-Za-z0-9_-]+/', '-', $name);
$error = static function (string $name) use ($errors, $domId): string {
    if (!isset($errors[$name])) {
        return '';
    }
    return '<p class="field-error" id="' . e($domId($name)) . '-error">' . e($errors[$name]) . '</p>';
};
$describe = static fn (string $name): string => isset($errors[$name])
    ? ' aria-invalid="true" aria-describedby="' . e($domId($name)) . '-error"'
    : '';
?>
<section class="panel panel--wide">
    <p class="crumbs"><a href="/beheer/paginas/">Pagina's</a> / <?= e($editor['label']) ?></p>
    <h1><?= e($editor['label']) ?></h1>
    <p class="meta">
        <?= e($editor['typeLabel']) ?>
<?php if ($editor['locked']): ?>
        <span class="badge">Systeempagina</span> kan niet offline worden gehaald
<?php endif; ?>
<?php if ($publicUrl !== ''): ?>
        &middot; <a href="<?= e($publicUrl) ?>" target="_blank" rel="noopener">Bekijk de pagina op de website</a>
<?php endif; ?>
    </p>

    <nav class="lang-tabs" aria-label="Taal">
<?php foreach ($tabs as $tab): ?>
        <a href="/beheer/paginas/<?= e($key) ?>/<?= e($tab['code']) ?>/"<?= $tab['current'] ? ' aria-current="page"' : '' ?>><?= e($tab['label']) ?></a>
<?php endforeach; ?>
    </nav>
    <p class="hint">U bewerkt nu de <strong><?= e(strtolower($langName)) ?></strong> inhoud. Elke taal wordt apart opgeslagen: sla eerst op voordat u van taal wisselt.</p>

<?php if ($flash !== ''): ?>
    <p class="message message--ok" role="status"><?= e($flash) ?></p>
<?php endif; ?>
<?php if ($formError !== ''): ?>
    <p class="message message--error" role="alert"><?= e($formError) ?></p>
<?php endif; ?>

    <form method="post" action="<?= e($action) ?>" class="editor" novalidate>
        <?= \App\Core\Csrf::field() ?>

        <fieldset>
            <legend>Paginagegevens</legend>
            <label for="title">Paginatitel (ook in het menu)</label>
            <input id="title" name="title" type="text" maxlength="<?= (int)\App\Admin\PageAdmin::TITLE_MAX ?>" value="<?= e($value('title', $editor['meta']['title'])) ?>" required<?= $describe('title') ?>>
            <?= $error('title') ?>

            <label for="seo_title">SEO-titel (optioneel)</label>
            <input id="seo_title" name="seo_title" type="text" maxlength="<?= (int)\App\Admin\PageAdmin::SEO_TITLE_MAX ?>" value="<?= e($value('seo_title', $editor['meta']['seo_title'])) ?>"<?= $describe('seo_title') ?>>
            <p class="hint">De titel in het browsertabblad en in zoekresultaten. Leeg laten gebruikt de standaardtitel.</p>
            <?= $error('seo_title') ?>

            <label for="seo_description">Beschrijving voor zoekmachines (optioneel)</label>
            <textarea id="seo_description" name="seo_description" rows="3" maxlength="<?= (int)\App\Admin\PageAdmin::SEO_DESCRIPTION_MAX ?>"<?= $describe('seo_description') ?>><?= e($value('seo_description', $editor['meta']['seo_description'])) ?></textarea>
            <p class="hint">Liefst niet langer dan ongeveer 160 tekens. Leeg laten gebruikt de standaardbeschrijving.</p>
            <?= $error('seo_description') ?>
        </fieldset>

<?php foreach ($editor['sections'] as $section): ?>
        <fieldset>
            <legend><?= e($section['label']) ?></legend>
<?php foreach ($section['fields'] as $field): ?>
<?php $name = 'field:' . $field['key']; $id = $domId($name); ?>
            <label for="<?= e($id) ?>"><?= e($field['label']) ?></label>
<?php if ($field['type'] === 'longtext'): ?>
            <textarea id="<?= e($id) ?>" name="f[<?= e($field['key']) ?>]" rows="5" maxlength="<?= (int)\App\Admin\PageAdmin::LONGTEXT_MAX ?>" required<?= $describe($name) ?>><?= e($value($name, $field['value'])) ?></textarea>
<?php else: ?>
            <input id="<?= e($id) ?>" name="f[<?= e($field['key']) ?>]" type="text" maxlength="<?= (int)\App\Admin\PageAdmin::TEXT_MAX ?>" value="<?= e($value($name, $field['value'])) ?>" required<?= $describe($name) ?>>
<?php endif; ?>
            <?= $error($name) ?>
<?php endforeach; ?>
        </fieldset>
<?php endforeach; ?>

<?php foreach ($editor['items'] as $group => $items): ?>
<?php if ($items === []) { continue; } ?>
        <fieldset>
            <legend>Diensten</legend>
            <p class="hint">Elke dienst heeft een titel en een tekst. Het anker (het deel na het #-teken in de link) staat vast, zodat bestaande links blijven werken.</p>
<?php foreach ($items as $n => $item): ?>
<?php
    $titleName = 'item:' . $group . ':' . $item['key'] . ':title';
    $bodyName = 'item:' . $group . ':' . $item['key'] . ':body';
    $titleId = $domId($titleName);
    $bodyId = $domId($bodyName);
?>
            <div class="item">
                <h2 class="item__title"><?= (int)$n + 1 ?>. <?= e($item['title']) ?></h2>
                <p class="hint">Anker: <code>#<?= e($item['slug']) ?></code></p>
                <label for="<?= e($titleId) ?>">Titel</label>
                <input id="<?= e($titleId) ?>" name="i[<?= e($group) ?>][<?= e($item['key']) ?>][title]" type="text" maxlength="<?= (int)\App\Admin\PageAdmin::TEXT_MAX ?>" value="<?= e($value($titleName, $item['title'])) ?>" required<?= $describe($titleName) ?>>
                <?= $error($titleName) ?>
                <label for="<?= e($bodyId) ?>">Tekst</label>
                <textarea id="<?= e($bodyId) ?>" name="i[<?= e($group) ?>][<?= e($item['key']) ?>][body]" rows="3" maxlength="<?= (int)\App\Admin\PageAdmin::LONGTEXT_MAX ?>" required<?= $describe($bodyName) ?>><?= e($value($bodyName, $item['body'])) ?></textarea>
                <?= $error($bodyName) ?>
            </div>
<?php endforeach; ?>
        </fieldset>
<?php endforeach; ?>

        <div class="actions">
            <button class="btn" type="submit">Opslaan (<?= e($langName) ?>)</button>
            <a class="link-button" href="/beheer/paginas/">Annuleren</a>
        </div>
    </form>
</section>
