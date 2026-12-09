<?php
/** Dashboard (mijlpaal 1: alleen een welkomstpagina). Variabelen: user. */
?>
<section class="panel">
    <h1>Welkom, <?= e($user['name']) ?></h1>
    <p>U bent ingelogd in het beheer.</p>
    <p><a class="btn" href="/beheer/paginas/">Pagina's beheren</a> <a class="btn" href="/beheer/diensten/">Diensten beheren</a> <a class="btn" href="/beheer/media/">Media beheren</a></p>
    <p class="hint">Het uploaden van foto's, het portfolio, de navigatie en de website-instellingen volgen in latere mijlpalen.</p>
</section>
