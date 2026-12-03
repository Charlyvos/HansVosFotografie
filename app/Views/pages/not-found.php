<?php
/** 404-pagina. Verwachte variabelen: homeUrl. */
?>
<?= partial('page-hero', ['title' => t('not_found_title')]) ?>

<section class="section section--light">
    <div class="container">
        <div class="prose">
        <p><?= e(t('not_found_text')) ?></p>
        <p><?= partial('button', ['href' => $homeUrl, 'label' => t('back_home'), 'variant' => 'solid-dark']) ?></p>
        </div>
    </div>
</section>
