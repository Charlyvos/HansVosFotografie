<?php
/** Portfolio-items. Variabelen: rows, total, page, pages, filters, categories, perPage, flash. */
$first = $total === 0 ? 0 : ($page - 1) * $perPage + 1;
$last = min($total, $page * $perPage);
$link = static fn(int $target): string => \App\Admin\MediaAdmin::url($filters, $target, '/beheer/portfolio/');
?>
<section class="panel panel--wide">
    <h1>Portfolio</h1>
    <p>De foto's in de zichtbare categorieën. Archiveren haalt een foto van de portfoliopagina; de foto, de categorieën en de homepagekeuze blijven bewaard.</p>
<?php if ($flash !== ''): ?>
    <p class="message message--ok" role="status"><?= e($flash) ?></p>
<?php endif; ?>

<?php if (!empty($orderCategories)): ?>
    <p>Volgorde aanpassen:
<?php foreach ($orderCategories as $category): ?>
        <a class="btn btn--small btn--ghost" href="/beheer/portfolio/volgorde/<?= (int)$category['id'] ?>/"><?= e($category['titles']['nl'] ?? '') ?><?= $category['visible'] ? '' : ' (verborgen)' ?></a>
<?php endforeach; ?>
    </p>
<?php endif; ?>

<?= \App\Core\View::render('admin/filters', ['action' => '/beheer/portfolio/', 'filters' => $filters, 'categories' => $categories, 'statuses' => ['actief' => 'Actief', 'gearchiveerd' => 'Gearchiveerd', 'alle' => 'Alle']], null) ?>

<div data-media-results>
<?php if ($total === 0): ?>
    <p class="hint" role="status">Geen portfolio-items gevonden met deze filters.</p>
<?php else: ?>
    <p class="hint" role="status">Item <?= (int)$first ?> tot en met <?= (int)$last ?> van <?= (int)$total ?>.</p>
    <ul class="media-grid">
<?php foreach ($rows as $row): ?>
        <li class="media-card<?= $row['portfolioArchived'] ? ' is-archived' : '' ?>">
            <a class="media-card__link" href="/beheer/media/<?= (int)$row['id'] ?>/">
<?php if ($row['thumb'] !== null): ?>
                <img class="media-card__thumb" src="<?= e($row['thumb']['src']) ?>" alt="" loading="lazy" decoding="async">
<?php else: ?>
                <span class="media-card__thumb media-card__thumb--none">Geen afbeelding</span>
<?php endif; ?>
                <span class="media-card__name"><?= e($row['name']) ?></span>
            </a>
            <p class="media-card__meta"><?= e(implode(', ', array_column($row['categories'], 'title'))) ?></p>
            <p class="media-card__badges">
                <span class="badge<?= $row['portfolioArchived'] ? ' badge--warn' : '' ?>"><?= $row['portfolioArchived'] ? 'Gearchiveerd' : 'Actief' ?></span>
<?php if ($row['archived']): ?>
                <span class="badge badge--warn">Ook verborgen in mediabibliotheek</span>
<?php endif; ?>
            </p>
            <form method="post" action="/beheer/portfolio/<?= (int)$row['id'] ?>/actie/" class="inline-form">
                <?= \App\Core\Csrf::field() ?>
                <input type="hidden" name="action" value="<?= $row['portfolioArchived'] ? 'restore' : 'archive' ?>">
                <input type="hidden" name="zoek" value="<?= e($filters['q']) ?>">
                <input type="hidden" name="categorie" value="<?= $filters['category'] > 0 ? (int)$filters['category'] : '' ?>">
                <input type="hidden" name="status" value="<?= e($filters['status']) ?>">
                <input type="hidden" name="pagina" value="<?= (int)$page ?>">
                <button class="btn btn--small<?= $row['portfolioArchived'] ? '' : ' btn--ghost' ?>" type="submit"><?= $row['portfolioArchived'] ? 'Weer activeren' : 'Archiveren' ?><span class="sr-only">: <?= e($row['name']) ?></span></button>
            </form>
        </li>
<?php endforeach; ?>
    </ul>
<?= \App\Core\View::render('admin/pager', ['page' => $page, 'pages' => $pages, 'link' => $link], null) ?>
<?php endif; ?>
</div>
</section>
