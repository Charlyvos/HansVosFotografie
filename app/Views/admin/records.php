<?php
/** Boeken, publicaties, prijzen en exposities. Variabelen: groups, items (per soort), languages, flash. */
?>
<section class="panel panel--wide">
    <h1>Boeken, publicaties, prijzen en exposities</h1>
    <p>Deze lijsten staan op de pagina <a href="/beheer/paginas/about/nl/">Over Hans</a>. De volgorde hieronder is de volgorde op de website. Een leeg Engels veld betekent dat de Nederlandse tekst wordt getoond.</p>
<?php if ($flash !== ''): ?>
    <p class="message message--ok" role="status"><?= e($flash) ?></p>
<?php endif; ?>
<?php foreach ($groups as $group => $info): ?>
<?php $list = $items[$group] ?? []; $last = count($list); ?>
    <h2><?= e($info[0]) ?></h2>
    <p><a class="btn btn--small" href="/beheer/lijsten/<?= e($info[1]) ?>/nieuw/">Toevoegen: <?= e(strtolower($info[2])) ?></a></p>
<?php if ($list === []): ?>
    <p class="hint">Nog geen items. Op de website staat dan een melding dat het overzicht volgt.</p>
<?php else: ?>
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th scope="col">Volgorde</th><th scope="col">Jaar</th><th scope="col">Titel</th><th scope="col">Plaats, uitgever of toelichting</th><th scope="col"><span class="sr-only">Acties</span></th></tr></thead>
            <tbody>
<?php foreach ($list as $item): ?>
                <tr>
                    <td>
                        <span class="order"><?= (int)$item['position'] ?></span>
<?php foreach (['up' => 'Omhoog', 'down' => 'Omlaag'] as $dir => $label): ?>
                        <form method="post" action="/beheer/lijsten/<?= (int)$item['id'] ?>/actie/" class="inline-form">
                            <?= \App\Core\Csrf::field() ?>
                            <input type="hidden" name="action" value="<?= e($dir) ?>">
                            <button class="btn btn--small btn--ghost" type="submit"<?= ($dir === 'up' && $item['position'] === 1) || ($dir === 'down' && $item['position'] === $last) ? ' disabled' : '' ?>><?= e($label) ?><span class="sr-only">: <?= e($item['titles']['nl']) ?></span></button>
                        </form>
<?php endforeach; ?>
                    </td>
                    <td><?= e($item['year']) ?></td>
                    <th scope="row"><a href="/beheer/lijsten/<?= (int)$item['id'] ?>/"><?= e($item['titles']['nl'] !== '' ? $item['titles']['nl'] : '(geen titel)') ?></a></th>
                    <td><?= e($item['details']['nl']) ?></td>
                    <td>
                        <a class="btn btn--small" href="/beheer/lijsten/<?= (int)$item['id'] ?>/">Bewerken<span class="sr-only">: <?= e($item['titles']['nl']) ?></span></a>
                        <a class="btn btn--small btn--ghost" href="/beheer/lijsten/<?= (int)$item['id'] ?>/verwijderen/">Verwijderen<span class="sr-only">: <?= e($item['titles']['nl']) ?></span></a>
                    </td>
                </tr>
<?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>
<?php endforeach; ?>
</section>
