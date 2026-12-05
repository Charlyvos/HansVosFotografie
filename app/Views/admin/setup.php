<?php
/** Eerste beheerder aanmaken. Variabelen: values, errors. */
?>
<section class="panel panel--narrow">
    <h1>Eerste beheerder aanmaken</h1>
    <p>Deze pagina verdwijnt zodra er een beheerder is. U hebt de installatiecode nodig uit <code>config/config.local.php</code>.</p>
<?php if ($errors !== []): ?>
    <ul class="message message--error" role="alert">
<?php foreach ($errors as $error): ?>
        <li><?= e($error) ?></li>
<?php endforeach; ?>
    </ul>
<?php endif; ?>
    <form method="post" action="/beheer/installatie/">
        <?= \App\Core\Csrf::field() ?>
        <label for="setup_code">Installatiecode</label>
        <input id="setup_code" name="setup_code" type="password" autocomplete="off" maxlength="200" required>
        <label for="username">Gebruikersnaam</label>
        <input id="username" name="username" type="text" value="<?= e($values['username'] ?? '') ?>" autocomplete="username" autocapitalize="none" spellcheck="false" maxlength="50" required>
        <label for="display_name">Weergavenaam (optioneel)</label>
        <input id="display_name" name="display_name" type="text" value="<?= e($values['display_name'] ?? '') ?>" autocomplete="name" maxlength="150">
        <label for="password">Wachtwoord (minimaal 12 tekens)</label>
        <input id="password" name="password" type="password" autocomplete="new-password" maxlength="200" required>
        <label for="password_repeat">Herhaal het wachtwoord</label>
        <input id="password_repeat" name="password_repeat" type="password" autocomplete="new-password" maxlength="200" required>
        <button class="btn" type="submit">Beheerder aanmaken</button>
    </form>
</section>
