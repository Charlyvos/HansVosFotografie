<?php
/** Beheerlayout. Variabelen: title, content, scripts (optioneel: bestandsnamen in public/assets/js), user (null of lijst met id, username, name). */
?>
<!DOCTYPE html>
<html lang="nl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title><?= e($title) ?> | Beheer Hans Vos Fotografie</title>
    <link rel="stylesheet" href="<?= e(asset('css/admin.css')) ?>">
<?php foreach (($scripts ?? []) as $script): ?>
    <script src="<?= e(asset('js/' . $script)) ?>" defer></script>
<?php endforeach; ?>
</head>
<body class="admin">
<?php if (!empty($user)): ?>
<header class="admin-bar">
    <a class="admin-bar__title" href="/beheer/">Beheer</a>
    <nav class="admin-bar__nav" aria-label="Beheer">
        <a href="/beheer/paginas/">Pagina's</a>
        <a href="/beheer/diensten/">Diensten</a>
        <a href="/beheer/media/">Media</a>
        <a href="/beheer/portfolio/">Portfolio</a>
        <a href="/beheer/categorieen/">Categorieën</a>
        <a href="/beheer/homepage/">Homepage-foto's</a>
        <a href="/beheer/lijsten/">Boeken &amp; exposities</a>
    </nav>
    <div class="admin-bar__user">
        <span><?= e($user['name']) ?></span>
        <form method="post" action="/beheer/uitloggen/">
            <?= \App\Core\Csrf::field() ?>
            <button type="submit" class="link-button">Uitloggen</button>
        </form>
    </div>
</header>
<?php endif; ?>
<main class="admin-main">
<?= $content ?>
</main>
</body>
</html>
