<?php
/**
 * Pagina-editor voor een pagina in een taal.
 * Variabelen: editor (zie PageAdmin::editor), old, errors, formError, flash, tabs, langName, publicUrl,
 * images (zie PageImageAdmin::forEditor; afbeeldingsposities van deze pagina in deze taal),
 * social (alleen bij Contact: SocialAdmin::current, de huidige socialmedia-links; anders null).
 * Een longtext-veld dat in config/rich_text.php staat (App\Core\Rich::profile) krijgt data-rich (profiel L of V); admin-rich.js maakt er
 * dan een editor van. Zonder JavaScript blijft de textarea staan, met een waarschuwing dat het ruwe HTML is.
 * Bij een fout bevat old de ingevoerde waarden; anders leeg (dan geldt de waarde uit de database).
 */
$key = $editor['key'];
$images = $images ?? [];
$social = $social ?? null;
$details = $details ?? null;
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

<?php if ($key === 'home'): ?>
    <p class="hint">De vier portfoliofoto's op de homepage kiest u onder <a href="/beheer/homepage/">Homepage-foto's</a>.</p>
<?php endif; ?>

<?php if ($images !== []): ?>
    <section class="image-slots" aria-labelledby="image-slots-title">
        <h2 class="image-slots__title" id="image-slots-title">Afbeeldingen (<?= e(strtolower($langName)) ?>)</h2>
        <p class="hint">Kies per afbeeldingsplek een foto uit de mediabibliotheek. Zonder keuze blijft de standaardafbeelding van de website staan. Elke taal heeft een eigen keuze. Een afbeelding kiezen of wissen gaat meteen en staat los van de tekst hieronder: sla eerst uw tekstwijzigingen op.</p>
        <ul class="image-slots__list">
<?php foreach ($images as $image): ?>
<?php $pick = $action . 'afbeelding/' . $image['slot'] . '/'; ?>
            <li class="image-slot">
<?php if ($image['thumb'] !== null && $image['state'] === 'active'): ?>
                <img class="image-slot__thumb" src="<?= e($image['thumb']) ?>" alt="" loading="lazy">
<?php elseif ($image['default'] !== null): ?>
                <img class="image-slot__thumb image-slot__thumb--default" src="<?= e($image['default']) ?>" alt="" loading="lazy">
<?php else: ?>
                <span class="image-slot__thumb image-slot__thumb--none">Geen afbeelding</span>
<?php endif; ?>
                <div class="image-slot__body">
                    <h3 class="image-slot__label"><?= e($image['label']) ?></h3>
<?php if ($image['state'] === 'active'): ?>
                    <p class="image-slot__status">Gekozen foto: <strong><?= e($image['name']) ?></strong></p>
<?php elseif ($image['state'] === 'archived'): ?>
                    <p class="image-slot__status image-slot__status--warn">De gekoppelde foto <strong><?= e($image['name']) ?></strong> is gearchiveerd. De website toont nu de standaardafbeelding. Kies een andere foto of zet de foto terug in de media.</p>
<?php elseif ($image['state'] === 'missing'): ?>
                    <p class="image-slot__status image-slot__status--warn">De gekoppelde foto bestaat niet meer. De website toont nu de standaardafbeelding.</p>
<?php else: ?>
                    <p class="image-slot__status">Geen CMS-afbeelding gekoppeld.<?= $image['default'] !== null ? ' De standaardafbeelding wordt getoond (hierboven).' : ' Er is ook geen standaardafbeelding aanwezig; de website toont een placeholder.' ?></p>
<?php endif; ?>
                    <div class="image-slot__actions">
                        <a class="btn btn--small" href="<?= e($pick) ?>"><?= $image['state'] === 'none' ? 'Foto kiezen' : 'Andere foto kiezen' ?><span class="sr-only">: <?= e($image['label']) ?></span></a>
<?php if ($image['state'] !== 'none'): ?>
                        <form method="post" action="<?= e($pick) ?>" class="inline-form">
                            <?= \App\Core\Csrf::field() ?>
                            <input type="hidden" name="action" value="clear">
                            <button class="btn btn--small btn--ghost" type="submit">Koppeling wissen<span class="sr-only">: <?= e($image['label']) ?></span></button>
                        </form>
<?php endif; ?>
                    </div>
                </div>
            </li>
<?php endforeach; ?>
        </ul>
    </section>
<?php endif; ?>

<?php if (($details ?? null) !== null): ?>
    <section class="image-slots" aria-labelledby="contact-title">
        <h2 class="image-slots__title" id="contact-title">Contactgegevens</h2>
        <p class="hint">Deze gegevens gelden voor alle talen en staan op de contactpagina. Een leeg veld betekent: dit gegeven staat niet op de website. Alleen platte tekst; elke regel van het adres op een eigen regel. Opslaan gaat los van het tekstformulier hieronder (sla tekstwijzigingen eerst op).</p>
        <form method="post" action="<?= e($action) ?>gegevens/" class="editor" novalidate>
            <?= \App\Core\Csrf::field() ?>
            <label for="<?= e($domId('contact:email')) ?>">E-mailadres</label>
            <input id="<?= e($domId('contact:email')) ?>" name="contact[email]" type="email" maxlength="<?= (int)\App\Core\ContactDetails::EMAIL_MAX ?>" value="<?= e($value('contact:email', $details['email'] ?? '')) ?>"<?= $describe('contact:email') ?>>
            <?= $error('contact:email') ?>
            <label for="<?= e($domId('contact:phone')) ?>">Telefoonnummer</label>
            <input id="<?= e($domId('contact:phone')) ?>" name="contact[phone]" type="tel" maxlength="<?= (int)\App\Core\ContactDetails::PHONE_MAX ?>" value="<?= e($value('contact:phone', $details['phone'] ?? '')) ?>"<?= $describe('contact:phone') ?>>
            <?= $error('contact:phone') ?>
            <label for="<?= e($domId('contact:address')) ?>">Adres- of vestigingsgegevens (een regel per regel)</label>
            <textarea id="<?= e($domId('contact:address')) ?>" name="contact[address]" rows="4"<?= $describe('contact:address') ?>><?= e($value('contact:address', $details['address'] ?? '')) ?></textarea>
            <?= $error('contact:address') ?>
            <div class="actions">
                <button class="btn btn--small" type="submit">Contactgegevens opslaan</button>
            </div>
        </form>
    </section>
<?php endif; ?>

<?php if ($social !== null): ?>
    <section class="image-slots" aria-labelledby="social-title">
        <h2 class="image-slots__title" id="social-title">Socialmedia-links</h2>
        <p class="hint">Deze links gelden voor alle talen en staan op de contactpagina en in de footer. Vul het volledige webadres in, beginnend met https://. Een leeg veld betekent: geen icoon op de website. Opslaan gaat los van het tekstformulier hieronder (sla tekstwijzigingen eerst op).</p>
        <form method="post" action="<?= e($action) ?>sociale-media/" class="editor" novalidate>
            <?= \App\Core\Csrf::field() ?>
<?php foreach (\App\Core\Social::PLATFORMS as $platform => $platformName): ?>
<?php $name = 'social:' . $platform; ?>
            <label for="<?= e($domId($name)) ?>"><?= e($platformName) ?></label>
            <input id="<?= e($domId($name)) ?>" name="social[<?= e($platform) ?>]" type="url" inputmode="url" maxlength="<?= (int)\App\Core\Social::MAX ?>" placeholder="https://" value="<?= e($value($name, $social[$platform] ?? '')) ?>"<?= $describe($name) ?>>
            <?= $error($name) ?>
<?php endforeach; ?>
            <div class="actions">
                <button class="btn btn--small" type="submit">Links opslaan</button>
            </div>
        </form>
    </section>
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
<?php $profile = $field['type'] === 'longtext' ? \App\Core\Rich::profile($field['key']) : null; ?>
<?php if ($profile !== null): ?>
            <textarea id="<?= e($id) ?>" name="f[<?= e($field['key']) ?>]" rows="8" data-rich="<?= e($profile) ?>" data-rich-max="<?= (int)\App\Core\Rich::MAX_TEXT ?>" required<?= $describe($name) ?>><?= e($value($name, $field['value'])) ?></textarea>
            <p class="hint rich-nojs" id="<?= e($id) ?>-nojs">Dit veld bevat opgemaakte tekst. Zonder JavaScript ziet u hier de ruwe HTML-code. Schakel JavaScript in om met de knoppen te kunnen opmaken, en pas de code anders niet aan.</p>
<?php elseif ($field['type'] === 'longtext'): ?>
            <textarea id="<?= e($id) ?>" name="f[<?= e($field['key']) ?>]" rows="5" maxlength="<?= (int)\App\Admin\PageAdmin::LONGTEXT_MAX ?>" required<?= $describe($name) ?>><?= e($value($name, $field['value'])) ?></textarea>
<?php else: ?>
            <input id="<?= e($id) ?>" name="f[<?= e($field['key']) ?>]" type="text" maxlength="<?= (int)\App\Admin\PageAdmin::TEXT_MAX ?>" value="<?= e($value($name, $field['value'])) ?>" required<?= $describe($name) ?>>
<?php endif; ?>
            <?= $error($name) ?>
<?php endforeach; ?>
        </fieldset>
<?php endforeach; ?>

<?php if (!empty($editor['manage'])): ?>
        <fieldset>
            <legend>Diensten</legend>
            <p>De diensten zelf (titels, teksten, volgorde, publicatie en homepage) beheert u in een eigen onderdeel: <a href="<?= e($editor['manage']['url']) ?>"><?= e($editor['manage']['label']) ?></a>. Wat u hier wijzigt gaat alleen over de teksten op de pagina zelf.</p>
        </fieldset>
<?php endif; ?>

        <div class="actions">
            <button class="btn" type="submit">Opslaan (<?= e($langName) ?>)</button>
            <a class="link-button" href="/beheer/paginas/">Annuleren</a>
        </div>
    </form>
</section>
