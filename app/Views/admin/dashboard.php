<?php
/** Dashboard : cijfers, aandachtspunten en recente wijzigingen. Variabelen: user, stats, issues, recent (zie App\Admin\Dashboard). */
?>
<section class="panel panel--wide">
    <h1>Welkom, <?= e($user['name']) ?></h1>
    <p>U bent ingelogd in het beheer.</p>
    <p><a class="btn" href="/beheer/paginas/">Pagina's beheren</a> <a class="btn" href="/beheer/diensten/">Diensten beheren</a> <a class="btn" href="/beheer/media/">Media beheren</a></p>
    <p><a class="btn" href="/beheer/homepage/">Homepage-foto's</a> <a class="btn" href="/beheer/categorieen/">Categorieën</a> <a class="btn" href="/beheer/lijsten/">Boeken, publicaties, prijzen en exposities</a></p>
    <p class="hint">Foto's uploaden doe je bij Media. De navigatie volgt later. Contactgegevens en socialmedia-links staan bij Pagina's, Contact.</p>

    <h2>Aandachtspunten</h2>
<?php if ($issues === []): ?>
    <p>Geen aandachtspunten.</p>
<?php else: ?>
    <ul class="plain-list dash-issues">
<?php foreach ($issues as $issue): ?>
        <li><a href="<?= e($issue['href']) ?>"><?= e($issue['label']) ?>: <?= (int)$issue['count'] ?></a>
<?php foreach ($issue['links'] as $link): ?>
            <a class="dash-issues__item" href="<?= e($link['href']) ?>"><?= e($link['label']) ?></a>
<?php endforeach; ?>
        </li>
<?php endforeach; ?>
    </ul>
<?php endif; ?>

    <h2>Overzicht</h2>
    <ul class="dash-stats">
<?php foreach ($stats as $stat): ?>
        <li><a href="<?= e($stat['href']) ?>"><strong><?= (int)$stat['value'] ?></strong> <?= e($stat['label']) ?></a></li>
<?php endforeach; ?>
    </ul>

    <h2>Recente wijzigingen</h2>
<?php if ($recent === []): ?>
    <p>Nog geen wijzigingen vastgelegd.</p>
<?php else: ?>
    <ul class="plain-list">
<?php foreach ($recent as $row): ?>
        <li><?= e($row['when']) ?> · <a href="<?= e($row['href']) ?>"><?= e($row['label']) ?></a><?= $row['who'] !== '' ? ' · ' . e($row['who']) : '' ?></li>
<?php endforeach; ?>
    </ul>
<?php endif; ?>
</section>
