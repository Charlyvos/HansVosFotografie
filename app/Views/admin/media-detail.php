<?php
/**
 * Detail van een foto. Variabelen: photo (zie MediaAdmin::find), usage (zie MediaAdmin::usage), flash.
 */
$missing = 'Niet vastgelegd';
$names = ['nl' => 'Nederlands', 'en' => 'Engels'];
$archived = $photo['archived'];
$action = $archived ? 'restore' : 'archive';
?>
<section class="panel panel--wide">
    <p class="crumbs"><a href="/beheer/media/">Media</a> / <?= e($photo['name']) ?></p>
    <h1><?= e($photo['name']) ?></h1>
<?php if ($flash !== ''): ?>
    <p class="message message--ok" role="status"><?= e($flash) ?></p>
<?php endif; ?>
<?php if ($archived): ?>
    <p class="message message--error" role="status">Deze foto is gearchiveerd en staat niet op de website. Alle gegevens en koppelingen zijn bewaard.</p>
<?php endif; ?>

    <div class="media-detail">
        <div class="media-detail__image">
<?php if ($photo['image'] !== null): ?>
            <img src="<?= e($photo['image']['src']) ?>" alt="<?= e($photo['name']) ?>">
<?php else: ?>
            <p class="media-detail__none">Geen afbeelding beschikbaar.</p>
<?php endif; ?>
        </div>

        <div class="media-detail__info">
            <h2>Gegevens</h2>
            <dl class="meta-list">
                <dt>Bestandsnaam</dt><dd><?= $photo['originalName'] !== null ? e($photo['originalName']) : e($missing) ?></dd>
                <dt>Bestandssleutel</dt><dd><code><?= e($photo['key']) ?></code></dd>
                <dt>Afmetingen webversie</dt><dd><?= e(\App\Admin\MediaAdmin::dimensions($photo['width'], $photo['height'])) ?></dd>
                <dt>Afmetingen origineel</dt><dd><?= $photo['originalWidth'] !== null && $photo['originalHeight'] !== null ? e(\App\Admin\MediaAdmin::dimensions($photo['originalWidth'], $photo['originalHeight'])) : e($missing) ?></dd>
                <dt>Bestandsgrootte origineel</dt><dd><?= $photo['originalBytes'] !== null ? e(\App\Admin\MediaAdmin::bytes($photo['originalBytes'])) : e($missing) ?></dd>
                <dt>SHA-256</dt><dd><?= $photo['sha256'] !== null ? '<code class="hash">' . e($photo['sha256']) . '</code>' : e($missing) ?></dd>
                <dt>Opnamejaar</dt><dd><?= $photo['year'] !== null ? (int)$photo['year'] : '–' ?></dd>
                <dt>Toegevoegd</dt><dd><?= $photo['createdAt'] !== '' ? e($photo['createdAt']) : '–' ?></dd>
                <dt>Status</dt><dd><?= $archived ? 'Gearchiveerd' : 'Actief' ?></dd>
<?php foreach ($photo['texts'] as $code => $text): ?>
<?php if ($text['location'] !== ''): ?>
                <dt>Locatie (<?= e($names[$code] ?? strtoupper($code)) ?>)</dt><dd><?= e($text['location']) ?></dd>
<?php endif; ?>
<?php endforeach; ?>
            </dl>

            <h2 id="teksten">Titel en alt-tekst</h2>
<?php foreach (($errors ?? []) as $error): ?>
            <p class="message message--error" role="alert"><?= e($error) ?></p>
<?php endforeach; ?>
            <p class="hint">De titel staat bij de foto in de lightbox. De alt-tekst beschrijft wat er te zien is, voor schermlezers en zoekmachines. Een leeg Engels veld toont de Nederlandse tekst.</p>
            <form method="post" action="/beheer/media/<?= (int)$photo['id'] ?>/teksten/" class="editor">
                <?= \App\Core\Csrf::field() ?>
<?php foreach ($photo['texts'] as $code => $text): ?>
<?php $title = $old[$code]['title'] ?? $text['title']; $alt = $old[$code]['alt'] ?? $text['alt']; ?>
                <fieldset>
                    <legend><?= e($names[$code] ?? strtoupper($code)) ?></legend>
                    <label for="title-<?= e($code) ?>">Titel</label>
                    <input id="title-<?= e($code) ?>" name="title[<?= e($code) ?>]" type="text" maxlength="<?= \App\Admin\MediaAdmin::PHOTO_TITLE_MAX ?>" value="<?= e($title) ?>">
<?php if ($title === ''): ?>
                    <p class="field-warn">Titel ontbreekt.</p>
<?php endif; ?>
                    <label for="alt-<?= e($code) ?>">Alt-tekst</label>
                    <input id="alt-<?= e($code) ?>" name="alt[<?= e($code) ?>]" type="text" maxlength="<?= \App\Admin\MediaAdmin::PHOTO_ALT_MAX ?>" value="<?= e($alt) ?>">
<?php if ($alt === ''): ?>
                    <p class="field-warn">Alt-tekst ontbreekt.</p>
<?php elseif (\App\Admin\MediaAdmin::isFilenameText($alt, (string)$photo['originalName'], $photo['key'])): ?>
                    <p class="field-warn">Deze alt-tekst komt uit de bestandsnaam. Beschrijf wat er op de foto staat.</p>
<?php endif; ?>
                </fieldset>
<?php endforeach; ?>
                <div class="actions"><button class="btn btn--small" type="submit">Teksten opslaan</button></div>
            </form>

            <h2>Gebruik op de website</h2>
            <h3>Categorieën</h3>
<?php if ($usage['categories'] === []): ?>
            <p>Deze foto staat in geen enkele categorie.</p>
<?php else: ?>
            <ul class="plain-list">
<?php foreach ($usage['categories'] as $category): ?>
                <li><?= e($category['title']) ?><?= $category['visible'] ? '' : ' (categorie is verborgen op de website)' ?></li>
<?php endforeach; ?>
            </ul>
<?php endif; ?>

            <h3>Homepage</h3>
<?php if ($usage['homepage'] === 'position'): ?>
            <p>Gekozen als homepagefoto op positie <?= (int)$usage['homepagePosition'] ?>. <a href="/beheer/homepage/">Homepage-foto's beheren</a></p>
<?php elseif ($usage['homepage'] === 'archived_position'): ?>
            <p>Gekozen als homepagefoto op positie <?= (int)$usage['homepagePosition'] ?>, maar gearchiveerd: de foto staat niet op de homepage en de positie wordt overgeslagen. Na terugzetten staat hij daar weer. <a href="/beheer/homepage/">Homepage-foto's beheren</a></p>
<?php else: ?>
            <p>Niet op de homepage. <a href="/beheer/homepage/">Homepage-foto's beheren</a></p>
<?php endif; ?>

            <p class="hint">Andere koppelingen (projecten of SEO-afbeeldingen) worden in de huidige applicatie niet gebruikt en worden daarom niet getoond.</p>

            <h2>Bestanden</h2>
<?php if ($photo['files'] === []): ?>
            <p>Geen afbeeldingsvarianten vastgelegd.</p>
<?php else: ?>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr><th scope="col">Breedte</th><th scope="col">Bestand</th><th scope="col">Grootte</th><th scope="col">Op schijf</th></tr>
                    </thead>
                    <tbody>
<?php foreach ($photo['files'] as $file): ?>
                        <tr>
                            <td><?= (int)$file['w'] ?> px</td>
                            <td><code><?= e($file['file']) ?></code></td>
                            <td><?= e(\App\Admin\MediaAdmin::bytes($file['bytes'])) ?></td>
                            <td><?= $file['exists'] ? 'Aanwezig' : 'Ontbreekt' ?></td>
                        </tr>
<?php endforeach; ?>
                    </tbody>
                </table>
            </div>
<?php endif; ?>

            <h2>Categorieën van deze foto</h2>
<?php if ($assignable === []): ?>
            <p>Er zijn nog geen categorieën. <a href="/beheer/categorieen/nieuw/">Categorie toevoegen</a></p>
<?php else: ?>
            <p class="hint">Vink de categorieën aan waarin deze foto staat. Er wordt niets verwijderd; alleen de koppeling verandert. Foto's in een verborgen categorie staan daar niet op de website.</p>
            <form method="post" action="/beheer/media/<?= (int)$photo['id'] ?>/categorieen/" class="editor">
                <?= \App\Core\Csrf::field() ?>
                <fieldset>
                    <legend>Categorieën</legend>
<?php foreach ($assignable as $option): ?>
                    <label class="check" for="cat-<?= (int)$option['id'] ?>">
                        <input id="cat-<?= (int)$option['id'] ?>" type="checkbox" name="categorie[]" value="<?= (int)$option['id'] ?>"<?= in_array($option['id'], $linked, true) ? ' checked' : '' ?>>
                        <?= e($option['title']) ?>
                    </label>
<?php endforeach; ?>
                </fieldset>
                <div class="actions"><button class="btn btn--small" type="submit">Categorieën opslaan</button></div>
            </form>
<?php endif; ?>

<?php if (($portfolio ?? null) !== null && ($portfolio['visible'] || $portfolio['archived'])): ?>
            <h2>Portfolio</h2>
            <p><?= $portfolio['archived'] ? 'Het portfolio-item is gearchiveerd: de foto staat niet op de portfoliopagina.' : 'Deze foto staat als actief item in het portfolio.' ?></p>
            <form method="post" action="/beheer/portfolio/<?= (int)$photo['id'] ?>/actie/">
                <?= \App\Core\Csrf::field() ?>
                <input type="hidden" name="action" value="<?= $portfolio['archived'] ? 'restore' : 'archive' ?>">
                <input type="hidden" name="terug" value="media">
                <button class="btn" type="submit"><?= $portfolio['archived'] ? 'Weer in portfolio tonen' : 'Uit portfolio archiveren' ?></button>
            </form>
<?php endif; ?>

            <h2>Archiveren</h2>
<?php if ($archived): ?>
            <p>Terugzetten maakt de foto weer zichtbaar. Er verandert verder niets.</p>
<?php else: ?>
            <p>Archiveren verbergt de foto op de website (portfolio en homepage). Bestanden, categorieën en homepagekeuze blijven ongewijzigd en de foto kan altijd worden teruggezet.</p>
<?php endif; ?>
            <form method="post" action="/beheer/media/<?= (int)$photo['id'] ?>/actie/" class="inline-form">
                <?= \App\Core\Csrf::field() ?>
                <input type="hidden" name="action" value="<?= e($action) ?>">
                <button class="btn" type="submit"><?= $archived ? 'Terugzetten' : 'Archiveren' ?></button>
            </form>
            <a class="link-button" href="/beheer/media/">Terug naar het overzicht</a>
        </div>
    </div>
</section>
