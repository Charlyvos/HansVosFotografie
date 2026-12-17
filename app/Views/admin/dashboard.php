<?php
/** Dashboard (mijlpaal 1: alleen een welkomstpagina). Variabelen: user. */
?>
<section class="panel">
    <h1>Welkom, <?= e($user['name']) ?></h1>
    <p>U bent ingelogd in het beheer.</p>
    <p><a class="btn" href="/beheer/paginas/">Pagina's beheren</a> <a class="btn" href="/beheer/diensten/">Diensten beheren</a> <a class="btn" href="/beheer/media/">Media beheren</a></p>
    <p><a class="btn" href="/beheer/homepage/">Homepage-foto's</a> <a class="btn" href="/beheer/categorieen/">Categorieën</a> <a class="btn" href="/beheer/lijsten/">Boeken, publicaties, prijzen en exposities</a></p>
    <p class="hint">Foto's uploaden doe je bij Media. De navigatie volgt later. Contactgegevens en socialmedia-links staan bij Pagina's, Contact.</p>
</section>
