<?php
/**
 * Mediaoverzicht. Variabelen: rows (zie MediaAdmin::listing), total, page, pages, filters, categories, flash, perPage (optioneel).
 * Met JavaScript (admin-media.js) wordt direct gezocht en gefilterd; zonder JavaScript werkt het GET-formulier met de knop Filteren.
 */
$perPage = $perPage ?? \App\Admin\MediaAdmin::PER_PAGE;
$first = $total === 0 ? 0 : ($page - 1) * $perPage + 1;
$last = min($total, $page * $perPage);
$statuses = ['actief' => 'Actief', 'gearchiveerd' => 'Gearchiveerd', 'alle' => 'Alle'];
?>
<section class="panel panel--wide">
    <h1>Media</h1>
    <p>De foto's van de website. Archiveren verbergt een foto op de website; er wordt niets verwijderd en alle koppelingen blijven bewaard.</p>
<?php if ($flash !== ''): ?>
    <p class="message message--ok" role="status"><?= e($flash) ?></p>
<?php endif; ?>

<?= \App\Core\View::render('admin/upload-panel', ['categories' => $categories], null) ?>

<?= \App\Core\View::render('admin/filters', ['action' => '/beheer/media/', 'filters' => $filters, 'categories' => $categories, 'statuses' => $statuses, 'textFilter' => true], null) ?>

<div class="bulk-tools" data-bulk-tools hidden>
    <button class="btn btn--small btn--ghost" type="button" data-bulk-all>Alles op deze pagina selecteren</button>
</div>

<div data-media-results>
<?php if ($total === 0): ?>
    <p class="hint" role="status">Geen foto's gevonden met deze filters.</p>
<?php else: ?>
    <p class="hint" role="status">Foto <?= (int)$first ?> tot en met <?= (int)$last ?> van <?= (int)$total ?>.</p>
    <ul class="media-grid">
<?php foreach ($rows as $row): ?>
        <li class="media-card<?= $row['archived'] ? ' is-archived' : '' ?>">
            <a class="media-card__link" href="/beheer/media/<?= (int)$row['id'] ?>/">
<?php if ($row['thumb'] !== null): ?>
                <img class="media-card__thumb" src="<?= e($row['thumb']['src']) ?>" alt="" loading="lazy" decoding="async">
<?php else: ?>
                <span class="media-card__thumb media-card__thumb--none">Geen afbeelding</span>
<?php endif; ?>
                <span class="media-card__name"><?= e($row['name']) ?></span>
            </a>
            <label class="media-card__select" data-bulk-item hidden><input type="checkbox" form="bulk-form" name="foto[]" value="<?= (int)$row['id'] ?>"> Selecteren<span class="sr-only">: <?= e($row['name']) ?></span></label>
            <p class="media-card__meta"><?= e(\App\Admin\MediaAdmin::dimensions($row['width'], $row['height'])) ?><?= $row['originalBytes'] !== null ? ' · origineel ' . e(\App\Admin\MediaAdmin::bytes($row['originalBytes'])) : '' ?></p>
            <p class="media-card__meta">Categorieën: <?php if ($row['categories'] === []): ?>–<?php else: ?><?php foreach ($row['categories'] as $n => $category): ?><?= $n > 0 ? ', ' : '' ?><?= e($category['title']) ?><?php endforeach; ?><?php endif; ?></p>
            <p class="media-card__badges">
<?php if ($row['archived']): ?>
                <span class="badge badge--warn">Gearchiveerd</span>
<?php else: ?>
                <span class="badge">Actief</span>
<?php endif; ?>
<?php if (isset($homeIds[$row['id']])): ?>
                <span class="badge">Homepage (<?= (int)$homeIds[$row['id']] ?>)</span>
<?php endif; ?>
            </p>
        </li>
<?php endforeach; ?>
    </ul>

<?= \App\Core\View::render('admin/pager', ['page' => $page, 'pages' => $pages, 'link' => static fn(int $target): string => \App\Admin\MediaAdmin::url($filters, $target)], null) ?>
<?php endif; ?>
</div>

    <form method="post" action="/beheer/media/bulk-categorie/" id="bulk-form" class="bulk-bar" data-bulk-bar hidden>
        <?= \App\Core\Csrf::field() ?>
        <input type="hidden" name="bevestigd" value="0">
        <input type="hidden" name="terug" value="">
        <div class="bulk-bar__row">
            <strong data-bulk-count aria-live="polite"></strong>
            <button class="link-button" type="button" data-bulk-clear>Selectie wissen</button>
<?php if ($assignable === []): ?>
            <a href="/beheer/categorieen/nieuw/">Maak eerst een categorie</a>
<?php else: ?>
            <label for="doelcategorie">Toevoegen aan categorie</label>
            <select id="doelcategorie" name="doelcategorie">
                <option value="">Kies een categorie</option>
<?php foreach ($assignable as $option): ?>
                <option value="<?= (int)$option['id'] ?>"><?= e($option['title']) ?></option>
<?php endforeach; ?>
            </select>
            <button class="btn btn--small" type="button" data-bulk-assign>Toewijzen</button>
<?php endif; ?>
        </div>
        <div class="bulk-bar__row" data-bulk-confirm hidden>
            <span data-bulk-question role="status"></span>
            <button class="btn btn--small" type="submit">Ja, toewijzen</button>
            <button class="btn btn--small btn--ghost" type="button" data-bulk-cancel>Annuleren</button>
        </div>
    </form>
</section>
