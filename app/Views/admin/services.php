<?php
/** Dienstenoverzicht. Variabelen: rows (zie ServiceAdmin::overview), languages, flash, ready. */
$names = ['nl' => 'Nederlands', 'en' => 'Engels'];
$statusLabels = ['published' => 'Gepubliceerd', 'draft' => 'Concept', 'archived' => 'Gearchiveerd'];
$statusClass = ['published' => 'status--ok', 'draft' => 'status--none', 'archived' => 'status--warn'];
$last = count($rows);
?>
<section class="panel panel--wide">
    <h1>Diensten</h1>
    <p>De diensten op de dienstenpagina, in het menu en (als ze zijn uitgelicht) op de homepage. De volgorde hieronder is de volgorde op de website. Archiveren verbergt een dienst; er wordt niets verwijderd.</p>
<?php if ($flash !== ''): ?>
    <p class="message message--ok" role="status"><?= e($flash) ?></p>
<?php endif; ?>
<?php if ($ready): ?>
    <p><a class="btn" href="/beheer/diensten/nieuw/">Nieuwe dienst toevoegen</a></p>
<?php else: ?>
    <p class="message message--error" role="alert">De pagina Diensten staat nog niet in de database. Draai in de Terminal: <code>php scripts/seed-content.php</code></p>
<?php endif; ?>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th scope="col">Volgorde</th>
                    <th scope="col">Dienst</th>
<?php foreach ($languages as $code): ?>
                    <th scope="col"><?= e($names[$code] ?? strtoupper($code)) ?></th>
<?php endforeach; ?>
                    <th scope="col">Status</th>
                    <th scope="col">Homepage</th>
                    <th scope="col"><span class="sr-only">Acties</span></th>
                </tr>
            </thead>
            <tbody>
<?php if ($rows === []): ?>
                <tr><td colspan="<?= count($languages) + 5 ?>">Er zijn nog geen diensten.</td></tr>
<?php endif; ?>
<?php foreach ($rows as $row): ?>
                <tr>
                    <td>
                        <span class="order"><?= (int)$row['position'] ?></span>
                        <form method="post" action="/beheer/diensten/<?= (int)$row['id'] ?>/actie/" class="inline-form">
                            <?= \App\Core\Csrf::field() ?>
                            <input type="hidden" name="action" value="up">
                            <button class="btn btn--small btn--ghost" type="submit"<?= $row['position'] === 1 ? ' disabled' : '' ?>>Omhoog<span class="sr-only">: <?= e($row['title']) ?></span></button>
                        </form>
                        <form method="post" action="/beheer/diensten/<?= (int)$row['id'] ?>/actie/" class="inline-form">
                            <?= \App\Core\Csrf::field() ?>
                            <input type="hidden" name="action" value="down">
                            <button class="btn btn--small btn--ghost" type="submit"<?= $row['position'] === $last ? ' disabled' : '' ?>>Omlaag<span class="sr-only">: <?= e($row['title']) ?></span></button>
                        </form>
                    </td>
                    <th scope="row">
                        <a href="/beheer/diensten/<?= (int)$row['id'] ?>/"><?= e($row['title']) ?></a>
<?php foreach ($languages as $code): ?>
<?php if (($row['langs'][$code]['slug'] ?? '') !== ''): ?>
                        <span class="status__detail"><?= e(strtoupper($code)) ?>: <code>#<?= e($row['langs'][$code]['slug']) ?></code></span>
<?php endif; ?>
<?php endforeach; ?>
                    </th>
<?php foreach ($languages as $code): ?>
                    <td>
<?php if ($row['langs'][$code]['complete']): ?>
                        <span class="status status--ok">Compleet</span>
<?php elseif ($row['langs'][$code]['title'] !== ''): ?>
                        <span class="status status--warn">Onvolledig</span>
<?php else: ?>
                        <span class="status status--none">Leeg</span>
<?php endif; ?>
                    </td>
<?php endforeach; ?>
                    <td><span class="status <?= e($statusClass[$row['status']]) ?>"><?= e($statusLabels[$row['status']]) ?></span></td>
                    <td><?= $row['featured'] ? 'Ja' : 'Nee' ?></td>
                    <td>
                        <a class="btn btn--small" href="/beheer/diensten/<?= (int)$row['id'] ?>/">Bewerken<span class="sr-only">: <?= e($row['title']) ?></span></a>
                        <form method="post" action="/beheer/diensten/<?= (int)$row['id'] ?>/actie/" class="inline-form">
                            <?= \App\Core\Csrf::field() ?>
<?php if ($row['archived']): ?>
                            <input type="hidden" name="action" value="restore">
                            <button class="btn btn--small btn--ghost" type="submit">Reactiveren<span class="sr-only">: <?= e($row['title']) ?></span></button>
<?php else: ?>
                            <input type="hidden" name="action" value="archive">
                            <button class="btn btn--small btn--ghost" type="submit">Archiveren<span class="sr-only">: <?= e($row['title']) ?></span></button>
<?php endif; ?>
                        </form>
                    </td>
                </tr>
<?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <p class="hint">Een taal is compleet als de titel en de tekst in die taal zijn ingevuld. Alleen gepubliceerde, niet-gearchiveerde diensten staan op de website; alleen de uitgelichte daarvan op de homepage.</p>
</section>
