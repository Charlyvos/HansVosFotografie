<?php
/** Mediacategorieën. Variabelen: rows (CategoryAdmin::overview), languages, flash. */
$names = ['nl' => 'Nederlands', 'en' => 'Engels'];
?>
<section class="panel panel--wide">
    <h1>Categorieën</h1>
    <p>De categorieën van het portfolio: elk is een tabblad op de portfoliopagina en een onderdeel van het menu. Verbergen haalt een categorie van de website; foto's en koppelingen blijven bewaard. Foto's koppelt u aan categorieën op de detailpagina van een foto in de <a href="/beheer/media/">mediabibliotheek</a>. Een categorie kan alleen worden verwijderd als er geen foto's meer aan gekoppeld zijn; foto's en koppelingen gaan nooit verloren.</p>
<?php if ($flash !== ''): ?>
    <p class="message message--ok" role="status"><?= e($flash) ?></p>
<?php endif; ?>
    <p><a class="btn" href="/beheer/categorieen/nieuw/">Categorie toevoegen</a></p>
    <form method="post" action="/beheer/categorieen/volgorde/" id="order-form" data-sort-form>
        <?= \App\Core\Csrf::field() ?>
        <input type="hidden" name="volgorde" value="<?= e(implode(',', array_column($rows, 'id'))) ?>">
    </form>
    <p class="hint">Sleep een rij of gebruik de pijlen. Met JavaScript klikt u daarna op Volgorde opslaan.</p>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th scope="col">Volgorde</th>
<?php foreach ($languages as $code): ?>
                    <th scope="col"><?= e($names[$code] ?? strtoupper($code)) ?></th>
<?php endforeach; ?>
                    <th scope="col">Foto's</th>
                    <th scope="col">Status</th>
                    <th scope="col"><span class="sr-only">Acties</span></th>
                </tr>
            </thead>
            <tbody data-sort-list>
<?php if ($rows === []): ?>
                <tr><td colspan="<?= count($languages) + 4 ?>">Er zijn nog geen categorieën.</td></tr>
<?php endif; ?>
<?php foreach ($rows as $row): ?>
                <tr data-sort-item data-id="<?= (int)$row['id'] ?>">
                    <td class="sort-buttons">
                        <button class="btn btn--small btn--ghost" type="submit" form="order-form" name="omhoog" value="<?= (int)$row['id'] ?>" data-move="-1" aria-label="Omhoog: <?= e($row['titles']['nl'] ?? '') ?>">↑</button>
                        <button class="btn btn--small btn--ghost" type="submit" form="order-form" name="omlaag" value="<?= (int)$row['id'] ?>" data-move="1" aria-label="Omlaag: <?= e($row['titles']['nl'] ?? '') ?>">↓</button>
                    </td>
<?php foreach ($languages as $code): ?>
                    <td><?= e($row['titles'][$code] ?? '–') ?><?php if (($row['slugs'][$code] ?? '') !== ''): ?> <span class="status__detail"><code>#<?= e($row['slugs'][$code]) ?></code></span><?php endif; ?></td>
<?php endforeach; ?>
                    <td><?= (int)$row['photos'] ?><?= $row['photos'] !== $row['active'] ? ' (' . (int)$row['active'] . ' actief)' : '' ?></td>
                    <td><?php if ($row['locked']): ?><span class="status status--warn">Verborgen (website-afbeeldingen)</span><?php elseif ($row['visible']): ?><span class="status status--ok">Zichtbaar</span><?php else: ?><span class="status status--warn">Verborgen</span><?php endif; ?>
<?php if (!$row['locked'] || $row['visible']): ?>
                        <form method="post" action="/beheer/categorieen/<?= (int)$row['id'] ?>/zichtbaarheid/" class="inline-form">
                            <?= \App\Core\Csrf::field() ?>
                            <input type="hidden" name="zichtbaar" value="<?= $row['visible'] ? '0' : '1' ?>">
                            <button class="btn btn--small btn--ghost" type="submit"><?= $row['visible'] ? 'Verbergen' : 'Tonen' ?><span class="sr-only">: <?= e($row['titles']['nl'] ?? '') ?></span></button>
                        </form>
<?php endif; ?>
                    </td>
                    <td>
<?php if ($row['locked']): ?>
                        Vergrendeld
<?php else: ?>
                        <a class="btn btn--small" href="/beheer/categorieen/<?= (int)$row['id'] ?>/">Bewerken<span class="sr-only">: <?= e($row['titles']['nl'] ?? '') ?></span></a>
<?php if ($row['deletable']): ?>
                        <a class="btn btn--small btn--ghost" href="/beheer/categorieen/<?= (int)$row['id'] ?>/verwijderen/">Verwijderen<span class="sr-only">: <?= e($row['titles']['nl'] ?? '') ?></span></a>
<?php else: ?>
                        <span class="status__detail">Nog in gebruik</span>
<?php endif; ?>
<?php endif; ?>
                    </td>
                </tr>
<?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <p><button class="btn btn--small" type="submit" form="order-form" data-sort-save>Volgorde opslaan</button></p>
    <p class="hint">De naam van een categorie kunt u aanpassen; het adres van het tabblad (<code>#naam</code>) blijft gelijk, zodat bestaande links blijven werken. De verborgen categorie voor website-afbeeldingen blijft altijd verborgen op de portfoliopagina en wordt door de import gebruikt.</p>
</section>
