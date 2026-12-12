<?php
/** Serverdiagnose voor opgemaakte tekst. Variabelen: checks (lijst met name, ok, detail). */
$failed = count(array_filter($checks, static fn (array $c): bool => !$c['ok']));
?>
<section class="panel panel--wide">
    <h1>Diagnose opgemaakte tekst</h1>
    <p>Controleert of deze server opgemaakte tekst veilig kan verwerken. Er worden geen gegevens gewijzigd en geen gevoelige gegevens getoond.</p>
<?php if ($failed === 0): ?>
    <p class="message message--ok" role="status">Alles in orde: opgemaakte tekst kan op deze server worden gebruikt.</p>
<?php else: ?>
    <p class="message message--error" role="alert">Er is een probleem. Zolang dit niet is opgelost, wordt opgemaakte tekst veilig geweigerd en blijft gewone tekst gewoon werken. Vraag de hostingprovider om de PHP-extensie dom (php-xml) in te schakelen.</p>
<?php endif; ?>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr><th scope="col">Controle</th><th scope="col">Uitkomst</th><th scope="col">Toelichting</th></tr>
            </thead>
            <tbody>
<?php foreach ($checks as $check): ?>
                <tr>
                    <th scope="row"><?= e($check['name']) ?></th>
                    <td><span class="status <?= $check['ok'] ? 'status--ok' : 'status--warn' ?>"><?= $check['ok'] ? 'In orde' : 'Probleem' ?></span></td>
                    <td><?= e($check['detail']) ?></td>
                </tr>
<?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
