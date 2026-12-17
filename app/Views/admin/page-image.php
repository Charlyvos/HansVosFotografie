<?php
/**
 * Afbeelding kiezen voor een afbeeldingsplek van een pagina.
 * Variabelen: pageLabel, langName, slot, position (PageImageAdmin::position), editorUrl, selfUrl,
 * rows, total, page, pages, filters, categories (zie MediaAdmin::listing). Alleen actieve foto's worden aangeboden.
 */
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

<?= \App\Core\View::render('admin/picker', [
    'selfUrl' => $selfUrl, 'rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages, 'filters' => $filters,
    'categories' => $categories, 'perPage' => $perPage, 'currentId' => $position['mediaId'] ?? null, 'taken' => [],
], null) ?>

    <p><a class="link-button" href="<?= e($editorUrl) ?>">Terug naar de pagina</a></p>
</section>
