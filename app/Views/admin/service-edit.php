<?php
/**
 * Dienst toevoegen of bewerken.
 * Variabelen: service (null bij een nieuwe dienst), languages, names, old, errors, formError, flash.
 * Bij een fout bevat old de ingevoerde waarden; anders leeg (dan geldt de waarde uit de database).
 */
$isNew = $service === null;
$action = $isNew ? '/beheer/diensten/nieuw/' : '/beheer/diensten/' . (int)$service['id'] . '/';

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
$checked = static fn (string $name, bool $default): string => (array_key_exists($name, $old) ? $old[$name] === '1' : $default) ? ' checked' : '';
?>
<section class="panel panel--wide">
    <p class="crumbs"><a href="/beheer/diensten/">Diensten</a> / <?= $isNew ? 'Nieuwe dienst' : e($service['langs']['nl']['title'] !== '' ? $service['langs']['nl']['title'] : $service['key']) ?></p>
    <h1><?= $isNew ? 'Nieuwe dienst' : 'Dienst bewerken' ?></h1>
<?php if (!$isNew && $service['archived']): ?>
    <p class="message message--error" role="status">Deze dienst is gearchiveerd en staat niet op de website. U kunt hem terugzetten in het <a href="/beheer/diensten/">overzicht</a>.</p>
<?php endif; ?>
<?php if ($flash !== ''): ?>
    <p class="message message--ok" role="status"><?= e($flash) ?></p>
<?php endif; ?>
<?php if ($formError !== ''): ?>
    <p class="message message--error" role="alert"><?= e($formError) ?></p>
<?php endif; ?>

    <form method="post" action="<?= e($action) ?>" class="editor" novalidate>
        <?= \App\Core\Csrf::field() ?>

<?php foreach ($languages as $code): ?>
<?php
    $t = $isNew ? ['slug' => '', 'title' => '', 'body' => ''] : $service['langs'][$code];
    $titleName = 'title:' . $code;
    $bodyName = 'body:' . $code;
    $regenName = 'regen:' . $code;
    $aliases = $isNew ? [] : ($service['aliases'][$code] ?? []);
?>
        <fieldset>
            <legend><?= e($names[$code] ?? strtoupper($code)) ?></legend>
            <label for="<?= e($domId($titleName)) ?>">Titel</label>
            <input id="<?= e($domId($titleName)) ?>" name="title[<?= e($code) ?>]" type="text" maxlength="<?= (int)\App\Admin\PageAdmin::TEXT_MAX ?>" value="<?= e($value($titleName, $t['title'])) ?>"<?= $code === 'nl' ? ' required' : '' ?><?= $describe($titleName) ?>>
            <?= $error($titleName) ?>

            <label for="<?= e($domId($bodyName)) ?>">Beschrijving</label>
            <textarea id="<?= e($domId($bodyName)) ?>" name="body[<?= e($code) ?>]" rows="4" maxlength="<?= (int)\App\Admin\PageAdmin::LONGTEXT_MAX ?>"<?= $describe($bodyName) ?>><?= e($value($bodyName, $t['body'])) ?></textarea>
            <?= $error($bodyName) ?>

<?php if ($isNew): ?>
            <p class="hint">Het anker (het deel na het #-teken in de link) wordt automatisch afgeleid van de titel en blijft daarna gelijk.</p>
<?php elseif ($t['slug'] === ''): ?>
            <p class="hint">Er is nog geen anker. Het wordt afgeleid van de titel zodra u die invult en opslaat.</p>
<?php else: ?>
            <p class="hint">Anker: <code>#<?= e($t['slug']) ?></code>. Het anker verandert niet vanzelf als u de titel wijzigt, zodat bestaande links blijven werken.</p>
<?php if ($aliases !== []): ?>
            <p class="hint">Oude ankers die nog werken: <?php foreach ($aliases as $n => $alias): ?><?= $n > 0 ? ', ' : '' ?><code>#<?= e($alias) ?></code><?php endforeach; ?></p>
<?php endif; ?>
            <label class="check" for="<?= e($domId($regenName)) ?>">
                <input id="<?= e($domId($regenName)) ?>" name="regen[<?= e($code) ?>]" type="checkbox" value="1"<?= $checked($regenName, false) ?>>
                Anker aanpassen aan de titel zoals die nu is ingevuld
            </label>
            <p class="hint">Alleen aanvinken als u de titel echt anders wilt laten heten in de link. Het huidige anker blijft dan als verwijzing werken; links vanaf andere websites en uit uw eigen teksten blijven dus kloppen.</p>
<?php endif; ?>
        </fieldset>
<?php endforeach; ?>

        <fieldset>
            <legend>Zichtbaarheid</legend>
            <label class="check" for="published">
                <input id="published" name="published" type="checkbox" value="1"<?= $checked('published', $isNew ? false : $service['published']) ?><?= $describe('published') ?>>
                Gepubliceerd op de website
            </label>
            <?= $error('published') ?>
            <p class="hint">Publiceren kan pas als de titel en de beschrijving in alle talen zijn ingevuld. Zonder vinkje is de dienst een concept en staat hij niet op de website.</p>

            <label class="check" for="featured">
                <input id="featured" name="featured" type="checkbox" value="1"<?= $checked('featured', $isNew ? false : $service['featured']) ?>>
                Uitgelicht op de homepage
            </label>
            <p class="hint">De volgorde bepaalt u in het <a href="/beheer/diensten/">overzicht</a>. Een uitgelichte dienst verschijnt alleen als hij ook gepubliceerd is.</p>
        </fieldset>

        <fieldset>
            <legend>Afbeelding</legend>
            <p class="hint">Een afbeelding koppelen kan zodra de mediabibliotheek beschikbaar is. Tot die tijd toont de website de bestaande beeldplek.</p>
        </fieldset>

        <div class="actions">
            <button class="btn" type="submit"><?= $isNew ? 'Dienst toevoegen' : 'Opslaan' ?></button>
            <a class="link-button" href="/beheer/diensten/">Annuleren</a>
        </div>
    </form>
</section>
