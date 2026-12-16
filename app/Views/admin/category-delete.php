<?php /** Categorie verwijderen bevestigen. Variabelen: category. */ ?>
<section class="panel">
    <p class="crumbs"><a href="/beheer/categorieen/">Categorieën</a> / Verwijderen</p>
    <h1>Categorie verwijderen?</h1>
<?php if ($category['deletable']): ?>
    <p>U staat op het punt de categorie <strong><?= e($category['titles']['nl'] ?? '') ?></strong> (<?= e($category['titles']['en'] ?? '') ?>) te verwijderen. Er zijn geen foto's aan gekoppeld, dus er gaat geen foto en geen koppeling verloren. Het tabblad verdwijnt van de portfoliopagina.</p>
    <form method="post" action="/beheer/categorieen/<?= (int)$category['id'] ?>/verwijderen/" class="inline-form">
        <?= \App\Core\Csrf::field() ?>
        <button class="btn" type="submit">Ja, verwijderen</button>
    </form>
<?php else: ?>
    <p class="message message--error" role="alert">Deze categorie kan niet worden verwijderd: er zijn nog <?= (int)$category['photos'] ?> foto's aan gekoppeld, of de categorie is vergrendeld.</p>
<?php endif; ?>
    <a class="link-button" href="/beheer/categorieen/">Terug naar de categorieën</a>
</section>
