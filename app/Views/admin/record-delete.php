<?php /** Item verwijderen bevestigen. Variabelen: item, groupLabel. */ ?>
<section class="panel">
    <p class="crumbs"><a href="/beheer/lijsten/">Boeken, publicaties, prijzen en exposities</a> / Verwijderen</p>
    <h1>Item verwijderen?</h1>
    <p>U staat op het punt dit item (<?= e(strtolower($groupLabel)) ?>) te verwijderen: <strong><?= e($item['titles']['nl']) ?></strong><?= $item['year'] !== '' ? ' (' . e($item['year']) . ')' : '' ?>. Het verdwijnt van de pagina Over Hans. Andere items blijven staan. Dit kan niet ongedaan worden gemaakt.</p>
    <form method="post" action="/beheer/lijsten/<?= (int)$item['id'] ?>/verwijderen/" class="inline-form">
        <?= \App\Core\Csrf::field() ?>
        <button class="btn" type="submit">Ja, verwijderen</button>
    </form>
    <a class="link-button" href="/beheer/lijsten/">Annuleren</a>
</section>
