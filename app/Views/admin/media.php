<?php
/**
 * Mediaoverzicht. Variabelen: rows (zie MediaAdmin::listing), total, page, pages, filters, categories, flash, perPage (optioneel).
 * Met JavaScript (admin-media.js) zoekt het zoekveld vanzelf na een korte pauze; zonder JavaScript werkt het GET-formulier met de knop Filteren.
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

    <form method="get" action="/beheer/media/" class="filters" data-live-search>
        <div class="filters__field">
            <label for="zoek">Zoeken op bestandsnaam</label>
            <input id="zoek" name="zoek" type="search" maxlength="<?= (int)\App\Admin\MediaAdmin::SEARCH_MAX ?>" value="<?= e($filters['q']) ?>">
        </div>
        <div class="filters__field">
            <label for="categorie">Categorie</label>
            <select id="categorie" name="categorie">
                <option value="">Alle categorieën</option>
<?php foreach ($categories as $category): ?>
                <option value="<?= (int)$category['id'] ?>"<?= $filters['category'] === $category['id'] ? ' selected' : '' ?>><?= e($category['title']) ?></option>
<?php endforeach; ?>
            </select>
        </div>
        <div class="filters__field">
            <label for="status">Status</label>
            <select id="status" name="status">
<?php foreach ($statuses as $value => $label): ?>
                <option value="<?= e($value) ?>"<?= $filters['status'] === $value ? ' selected' : '' ?>><?= e($label) ?></option>
<?php endforeach; ?>
            </select>
        </div>
        <div class="filters__actions">
            <button class="btn btn--small" type="submit">Filteren</button>
            <a class="link-button" href="/beheer/media/">Wissen</a>
        </div>
    </form>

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

<?php if ($pages > 1): ?>
    <nav class="pager" aria-label="Paginering">
<?php if ($page > 1): ?>
        <a class="btn btn--small btn--ghost" href="<?= e(\App\Admin\MediaAdmin::url($filters, $page - 1)) ?>" rel="prev">Vorige</a>
<?php else: ?>
        <span class="pager__off">Vorige</span>
<?php endif; ?>
        <span class="pager__info">Pagina <?= (int)$page ?> van <?= (int)$pages ?></span>
<?php if ($page < $pages): ?>
        <a class="btn btn--small btn--ghost" href="<?= e(\App\Admin\MediaAdmin::url($filters, $page + 1)) ?>" rel="next">Volgende</a>
<?php else: ?>
        <span class="pager__off">Volgende</span>
<?php endif; ?>
    </nav>
<?php endif; ?>
<?php endif; ?>
</div>
</section>
