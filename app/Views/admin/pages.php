<?php
/** Paginaoverzicht. Variabelen: rows (zie PageAdmin::overview), languages. */
$names = ['nl' => 'Nederlands', 'en' => 'Engels'];
?>
<section class="panel panel--wide">
    <h1>Pagina's</h1>
    <p>Alle vaste pagina's van de website. Kies een pagina om de Nederlandse en Engelse inhoud te bewerken. De 404-pagina is een systeempagina en staat hier niet in.</p>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th scope="col">Pagina</th>
                    <th scope="col">Paginatype</th>
<?php foreach ($languages as $code): ?>
                    <th scope="col"><?= e($names[$code] ?? strtoupper($code)) ?></th>
<?php endforeach; ?>
                    <th scope="col">Status</th>
                    <th scope="col"><span class="sr-only">Actie</span></th>
                </tr>
            </thead>
            <tbody>
<?php foreach ($rows as $row): ?>
                <tr>
                    <th scope="row">
<?php if ($row['editable']): ?>
                        <a href="/beheer/paginas/<?= e($row['key']) ?>/"><?= e($row['name']) ?></a>
<?php else: ?>
                        <?= e($row['name']) ?>
<?php endif; ?>
<?php if ($row['locked']): ?>
                        <span class="badge">Systeempagina</span>
<?php endif; ?>
                    </th>
                    <td><?= e($row['typeLabel']) ?></td>
<?php foreach ($languages as $code): ?>
<?php $lang = $row['langs'][$code] ?? null; ?>
                    <td>
<?php if ($lang === null): ?>
                        <span class="status status--none">Geen paginatype</span>
<?php elseif (!$row['inDatabase']): ?>
                        <span class="status status--warn">Niet in de database</span>
<?php elseif ($lang['complete']): ?>
                        <span class="status status--ok">Aanwezig</span>
                        <span class="status__detail"><?= (int)$lang['filled'] ?> van <?= (int)$lang['total'] ?></span>
<?php else: ?>
                        <span class="status status--warn">Onvolledig</span>
                        <span class="status__detail"><?= (int)$lang['filled'] ?> van <?= (int)$lang['total'] ?></span>
<?php endif; ?>
                    </td>
<?php endforeach; ?>
                    <td>
<?php if ($row['published'] === null): ?>
                        <span class="status status--none">Onbekend</span>
<?php elseif ($row['published']): ?>
                        <span class="status status--ok">Gepubliceerd</span>
<?php else: ?>
                        <span class="status status--warn">Verborgen</span>
<?php endif; ?>
                    </td>
                    <td>
<?php if ($row['editable']): ?>
                        <a class="btn btn--small" href="/beheer/paginas/<?= e($row['key']) ?>/">Bewerken<span class="sr-only">: <?= e($row['name']) ?></span></a>
<?php elseif (!$row['inDatabase']): ?>
                        <span class="hint">Draai <code>php scripts/seed-content.php</code></span>
<?php else: ?>
                        <span class="hint">Niet bewerkbaar</span>
<?php endif; ?>
                    </td>
                </tr>
<?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <p class="hint">Een taal is compleet als alle velden van de pagina een waarde hebben in de database. De status komt uit de database; de publieke website gebruikt die nog niet om pagina's te verbergen.</p>
</section>
