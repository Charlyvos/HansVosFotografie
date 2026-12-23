<?php
/** Volgorde van de foto's binnen een categorie. Variabelen: category (CategoryAdmin::find), photos, flash. */
$title = $category['titles']['nl'] ?? '';
?>
<section class="panel panel--wide">
    <p class="crumbs"><a href="/beheer/portfolio/">Portfolio</a> / Volgorde</p>
    <h1>Volgorde: <?= e($title) ?></h1>
<?php if ($flash !== ''): ?>
    <p class="message message--ok" role="status"><?= e($flash) ?></p>
<?php endif; ?>
<?php if (!$category['visible']): ?>
    <p class="message message--error">Deze categorie is verborgen op de website.</p>
<?php endif; ?>
<?php if ($photos === []): ?>
    <p class="hint">Er staan geen actieve foto's in deze categorie.</p>
<?php else: ?>
    <p class="hint">Dit is de volgorde op de portfoliopagina. Sleep een foto of gebruik de pijlen. Met JavaScript klikt u daarna op Volgorde opslaan. Gearchiveerde foto's staan hier niet en houden hun plek.</p>
    <form method="post" action="/beheer/portfolio/volgorde/<?= (int)$category['id'] ?>/" id="order-form" data-sort-form>
        <?= \App\Core\Csrf::field() ?>
        <input type="hidden" name="volgorde" value="<?= e(implode(',', array_column($photos, 'id'))) ?>">
        <p><button class="btn btn--small" type="submit" data-sort-save>Volgorde opslaan</button></p>
        <ol class="media-grid" data-sort-list>
<?php foreach ($photos as $photo): ?>
            <li class="media-card" data-sort-item data-id="<?= (int)$photo['id'] ?>">
<?php if ($photo['thumb'] !== null): ?>
                <img class="media-card__thumb" src="<?= e($photo['thumb']['src']) ?>" alt="" loading="lazy" decoding="async" draggable="false">
<?php else: ?>
                <span class="media-card__thumb media-card__thumb--none">Geen afbeelding</span>
<?php endif; ?>
                <span class="media-card__name"><?= e($photo['name']) ?></span>
                <span class="sort-buttons">
                    <button class="btn btn--small btn--ghost" type="submit" name="omhoog" value="<?= (int)$photo['id'] ?>" data-move="-1" aria-label="Eerder: <?= e($photo['name']) ?>">↑</button>
                    <button class="btn btn--small btn--ghost" type="submit" name="omlaag" value="<?= (int)$photo['id'] ?>" data-move="1" aria-label="Later: <?= e($photo['name']) ?>">↓</button>
                </span>
            </li>
<?php endforeach; ?>
        </ol>
        <p><button class="btn btn--small" type="submit" data-sort-save>Volgorde opslaan</button></p>
    </form>
<?php endif; ?>
</section>
