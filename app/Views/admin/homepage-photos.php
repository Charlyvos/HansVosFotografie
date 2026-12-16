<?php
/** Vier portfoliofoto's van de homepage. Variabelen: positions (HomePhotoAdmin::positions), flash. */
$states = [
    'none' => 'Leeg: er staat op deze plek geen foto op de homepage.',
    'active' => 'Staat op de homepage.',
    'archived' => 'Gearchiveerd: deze foto staat nu niet op de homepage en de plek wordt overgeslagen. Kies een andere foto of zet de foto terug in de mediabibliotheek.',
    'missing' => 'Deze foto bestaat niet meer: de plek wordt overgeslagen. Kies een andere foto.',
    'unusable' => 'Deze foto heeft geen bruikbare afbeeldingsformaten: de plek wordt overgeslagen. Kies een andere foto.',
];
?>
<section class="panel panel--wide">
    <h1>Homepage-foto's</h1>
    <p>Kies hier de vier portfoliofoto's die op de homepage staan. De volgorde hieronder is de volgorde op de homepage. De keuze staat los van de portfoliocategorieën en geldt voor alle talen. Foto's komen uit de mediabibliotheek; er wordt niets geüpload of gewijzigd. Dezelfde foto kan niet twee keer worden gekozen.</p>
<?php if ($flash !== ''): ?>
    <p class="message message--ok" role="status"><?= e($flash) ?></p>
<?php endif; ?>
    <ol class="media-grid">
<?php foreach ($positions as $item): ?>
        <li class="media-card">
            <h2>Positie <?= (int)$item['position'] ?></h2>
<?php if ($item['thumb'] !== null): ?>
            <img class="media-card__thumb" src="<?= e($item['thumb']) ?>" alt="" loading="lazy">
<?php else: ?>
            <span class="media-card__thumb media-card__thumb--none">Geen foto</span>
<?php endif; ?>
<?php if ($item['name'] !== ''): ?>
            <span class="media-card__name"><?= e($item['name']) ?></span>
<?php endif; ?>
            <p class="media-card__meta"><?= e($states[$item['state']]) ?></p>
            <p>
                <a class="btn btn--small" href="/beheer/homepage/<?= (int)$item['position'] ?>/"><?= $item['mediaId'] === null ? 'Foto kiezen' : 'Foto vervangen' ?><span class="sr-only"> voor positie <?= (int)$item['position'] ?></span></a>
<?php if ($item['mediaId'] !== null): ?>
                <form method="post" action="/beheer/homepage/<?= (int)$item['position'] ?>/" class="inline-form">
                    <?= \App\Core\Csrf::field() ?>
                    <input type="hidden" name="action" value="clear">
                    <button class="btn btn--small btn--ghost" type="submit">Wissen<span class="sr-only"> van positie <?= (int)$item['position'] ?></span></button>
                </form>
<?php endif; ?>
            </p>
        </li>
<?php endforeach; ?>
    </ol>
    <p class="hint">Een lege of gearchiveerde positie wordt op de homepage overgeslagen; er verschijnt nooit een kapotte afbeelding en er wordt niets automatisch aangevuld.</p>
</section>
