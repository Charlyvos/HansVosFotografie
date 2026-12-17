<?php
/**
 * Foto kiezen voor een dienst (geldt voor alle talen).
 * Variabelen: serviceTitle, image (ServiceAdmin::image), editorUrl, selfUrl,
 * rows, total, page, pages, filters, categories (zie MediaAdmin::listing). Alleen actieve foto's worden aangeboden.
 */
?>
<section class="panel panel--wide">
    <p class="crumbs"><a href="/beheer/diensten/">Diensten</a> / <a href="<?= e($editorUrl) ?>"><?= e($serviceTitle) ?></a> / Foto kiezen</p>
    <h1>Foto kiezen: <?= e($serviceTitle) ?></h1>
    <p>De foto geldt voor deze dienst in alle talen. Klik bij een foto op Deze foto kiezen. Alleen actieve foto's uit de mediabibliotheek staan hier. Er wordt niets geüpload, gekopieerd of gewijzigd.</p>
<?php if (($image['state'] ?? 'none') === 'active'): ?>
    <p class="hint">Nu gekozen: <strong><?= e($image['name']) ?></strong>.</p>
<?php elseif (($image['state'] ?? 'none') === 'none'): ?>
    <p class="hint">Er is nog geen foto gekoppeld; de standaardafbeelding of placeholder wordt getoond.</p>
<?php endif; ?>

<?= \App\Core\View::render('admin/picker', [
    'selfUrl' => $selfUrl, 'rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages, 'filters' => $filters,
    'categories' => $categories, 'perPage' => $perPage, 'currentId' => $image['mediaId'] ?? null, 'taken' => [],
], null) ?>

    <p><a class="link-button" href="<?= e($editorUrl) ?>">Terug naar de dienst</a></p>
</section>
