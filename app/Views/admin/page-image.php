<?php
/**
 * Afbeelding kiezen voor een afbeeldingsplek van een pagina.
 * Variabelen: pageLabel, langName, slot, position (PageImageAdmin::position), editorUrl, selfUrl,
 * rows, total, page, pages, filters, categories (zie MediaAdmin::listing). Alleen actieve foto's worden aangeboden.
 */
$perPage = \App\Admin\MediaAdmin::PER_PAGE;
$first = $total === 0 ? 0 : ($page - 1) * $perPage + 1;
$last = min($total, $page * $perPage);
$link = static function (int $target) use ($selfUrl, $filters): string {
    $query = [];
    if ($filters['q'] !== '') {
        $query['zoek'] = $filters['q'];
    }
    if ($filters['category'] > 0) {
        $query['categorie'] = (string)$filters['category'];
    }
    if ($target > 1) {
        $query['pagina'] = (string)$target;
    }
    return $selfUrl . ($query === [] ? '' : '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986));
};
$currentId = $position['mediaId'] ?? null;
?>
<section class="panel panel--wide">
    <p class="crumbs"><a href="/beheer/paginas/">Pagina's</a> / <a href="<?= e($editorUrl) ?>"><?= e($pageLabel) ?> (<?= e($langName) ?>)</a> / Afbeelding kiezen</p>
    <h1>Afbeelding kiezen: <?= e($position['label'] ?? $slot) ?></h1>
    <p>Pagina <strong><?= e($pageLabel) ?></strong>, taal <strong><?= e(strtolower($langName)) ?></strong>. Klik bij een foto op Deze foto kiezen. Alleen actieve foto's uit de mediabibliotheek staan hier. Er wordt niets geüpload, gekopieerd of gewijzigd.</p>
<?php if (($position['state'] ?? 'none') === 'active'): ?>
    <p class="hint">Nu gekozen: <strong><?= e($position['name']) ?></strong>.</p>
<?php elseif (($position['state'] ?? 'none') === 'none'): ?>
    <p class="hint">Er is nog geen CMS-afbeelding gekoppeld; de standaardafbeelding wordt getoond.</p>
<?php endif; ?>

    <form method="get" action="<?= e($selfUrl) ?>" class="filters">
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
        <div class="filters__actions">
            <button class="btn btn--small" type="submit">Filteren</button>
            <a class="link-button" href="<?= e($selfUrl) ?>">Wissen</a>
        </div>
    </form>

<?php if ($total === 0): ?>
    <p class="hint">Geen actieve foto's gevonden met deze filters.</p>
<?php else: ?>
    <p class="hint">Foto <?= (int)$first ?> tot en met <?= (int)$last ?> van <?= (int)$total ?>.</p>
    <ul class="media-grid">
<?php foreach ($rows as $row): ?>
        <li class="media-card">
<?php if ($row['thumb'] !== null): ?>
            <img class="media-card__thumb" src="<?= e($row['thumb']['src']) ?>" alt="" loading="lazy">
<?php else: ?>
            <span class="media-card__thumb media-card__thumb--none">Geen afbeelding</span>
<?php endif; ?>
            <span class="media-card__name"><?= e($row['name']) ?></span>
            <p class="media-card__meta"><?= e(\App\Admin\MediaAdmin::dimensions($row['width'], $row['height'])) ?></p>
<?php if ($currentId === $row['id']): ?>
            <p class="media-card__badges"><span class="badge">Nu gekozen</span></p>
<?php else: ?>
            <form method="post" action="<?= e($selfUrl) ?>" class="inline-form">
                <?= \App\Core\Csrf::field() ?>
                <input type="hidden" name="action" value="set">
                <input type="hidden" name="media_id" value="<?= (int)$row['id'] ?>">
                <button class="btn btn--small" type="submit">Deze foto kiezen<span class="sr-only">: <?= e($row['name']) ?></span></button>
            </form>
<?php endif; ?>
        </li>
<?php endforeach; ?>
    </ul>

<?php if ($pages > 1): ?>
    <nav class="pager" aria-label="Paginering">
<?php if ($page > 1): ?>
        <a class="btn btn--small btn--ghost" href="<?= e($link($page - 1)) ?>" rel="prev">Vorige</a>
<?php endif; ?>
        <span class="pager__info">Pagina <?= (int)$page ?> van <?= (int)$pages ?></span>
<?php if ($page < $pages): ?>
        <a class="btn btn--small btn--ghost" href="<?= e($link($page + 1)) ?>" rel="next">Volgende</a>
<?php endif; ?>
    </nav>
<?php endif; ?>
<?php endif; ?>

    <p><a class="link-button" href="<?= e($editorUrl) ?>">Terug naar de pagina</a></p>
</section>
