<?php
/**
 * De gedeelde fotokiezer (paginaafbeelding, dienstfoto, homepagefoto).
 * Variabelen: selfUrl, rows, total, page, pages, filters, categories, perPage, currentId, taken (foto-id => positie).
 */
$first = $total === 0 ? 0 : ($page - 1) * $perPage + 1;
$last = min($total, $page * $perPage);
$link = static fn(int $target): string => \App\Admin\MediaAdmin::url(['status' => 'actief'] + $filters, $target, $selfUrl);
?>
<?= \App\Core\View::render('admin/filters', ['action' => $selfUrl, 'filters' => $filters, 'categories' => $categories, 'statuses' => null], null) ?>

<div data-media-results>
<?php if ($total === 0): ?>
    <p class="hint" role="status">Geen actieve foto's gevonden met deze filters.</p>
<?php else: ?>
    <p class="hint" role="status">Foto <?= (int)$first ?> tot en met <?= (int)$last ?> van <?= (int)$total ?>.</p>
    <ul class="media-grid">
<?php foreach ($rows as $row): ?>
        <li class="media-card">
<?php if ($row['thumb'] !== null): ?>
            <img class="media-card__thumb" src="<?= e($row['thumb']['src']) ?>" alt="" loading="lazy" decoding="async">
<?php else: ?>
            <span class="media-card__thumb media-card__thumb--none">Geen afbeelding</span>
<?php endif; ?>
            <span class="media-card__name"><?= e($row['name']) ?></span>
            <p class="media-card__meta"><?= e(\App\Admin\MediaAdmin::dimensions($row['width'], $row['height'])) ?></p>
<?php if ($currentId === $row['id']): ?>
            <p class="media-card__badges"><span class="badge">Nu gekozen</span></p>
<?php elseif (isset($taken[$row['id']])): ?>
            <p class="media-card__badges"><span class="badge badge--warn">Staat al op positie <?= (int)$taken[$row['id']] ?></span></p>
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
<?= \App\Core\View::render('admin/pager', ['page' => $page, 'pages' => $pages, 'link' => $link], null) ?>
<?php endif; ?>
</div>
