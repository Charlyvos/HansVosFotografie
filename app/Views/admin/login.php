<?php
/** Inloggen. Variabelen: values, error, notice, setupAvailable. */
?>
<section class="panel panel--narrow">
    <h1>Inloggen</h1>
<?php if ($notice !== ''): ?>
    <p class="message message--ok" role="status"><?= e($notice) ?></p>
<?php endif; ?>
<?php if ($error !== ''): ?>
    <p class="message message--error" role="alert"><?= e($error) ?></p>
<?php endif; ?>
    <form method="post" action="/beheer/inloggen/">
        <?= \App\Core\Csrf::field() ?>
        <label for="username">Gebruikersnaam</label>
        <input id="username" name="username" type="text" value="<?= e($values['username'] ?? '') ?>" autocomplete="username" autocapitalize="none" spellcheck="false" maxlength="150" required autofocus>
        <label for="password">Wachtwoord</label>
        <input id="password" name="password" type="password" autocomplete="current-password" maxlength="1000" required>
        <button class="btn" type="submit">Inloggen</button>
    </form>
<?php if (!empty($setupAvailable)): ?>
    <p class="hint"><a href="/beheer/installatie/">De eerste beheerder aanmaken</a></p>
<?php endif; ?>
</section>
