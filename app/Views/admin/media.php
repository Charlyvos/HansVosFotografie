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

<?= \App\Core\View::render('admin/pager', ['page' => $page, 'pages' => $pages, 'link' => static fn(int $target): string => \App\Admin\MediaAdmin::url($filters, $target)], null) ?>
<?php endif; ?>
</div>
</section>
