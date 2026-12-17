<?php
/**
 * Foto kiezen voor een positie van de homepage.
 * Variabelen: position, current (HomePhotoAdmin::position), overviewUrl, selfUrl, rows, total, page, pages, filters,
 * categories (zie MediaAdmin::listing), taken (foto-id => positie waarop hij al staat).
 */
?>
<section class="panel panel--wide">
    <p class="crumbs"><a href="<?= e($overviewUrl) ?>">Homepage-foto's</a> / Positie <?= (int)$position ?></p>
    <h1>Foto kiezen voor positie <?= (int)$position ?></h1>
    <p>De foto geldt voor alle talen. Klik bij een foto op Deze foto kiezen. Alleen actieve foto's uit de mediabibliotheek staan hier. Er wordt niets geüpload, gekopieerd of gewijzigd.</p>
<?php if (($current['state'] ?? 'none') === 'active'): ?>
    <p class="hint">Nu gekozen: <strong><?= e($current['name']) ?></strong>.</p>
<?php elseif (($current['state'] ?? 'none') === 'none'): ?>
    <p class="hint">Deze positie is nog leeg.</p>
<?php endif; ?>

<?= \App\Core\View::render('admin/picker', [
    'selfUrl' => $selfUrl, 'rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages, 'filters' => $filters,
    'categories' => $categories, 'perPage' => $perPage, 'currentId' => $current['mediaId'] ?? null, 'taken' => $taken,
], null) ?>

    <p><a class="link-button" href="<?= e($overviewUrl) ?>">Terug naar de homepage-foto's</a></p>
</section>
