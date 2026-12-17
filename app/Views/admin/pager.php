<?php
/** Paginering. Variabelen: page, pages, link (callable: paginanummer => adres). */
?>
<?php if ($pages > 1): ?>
    <nav class="pager" aria-label="Paginering">
<?php if ($page > 1): ?>
        <a class="btn btn--small btn--ghost" href="<?= e($link($page - 1)) ?>" rel="prev">Vorige</a>
<?php else: ?>
        <span class="pager__off">Vorige</span>
<?php endif; ?>
        <span class="pager__info">Pagina <?= (int)$page ?> van <?= (int)$pages ?></span>
<?php if ($page < $pages): ?>
        <a class="btn btn--small btn--ghost" href="<?= e($link($page + 1)) ?>" rel="next">Volgende</a>
<?php else: ?>
        <span class="pager__off">Volgende</span>
<?php endif; ?>
    </nav>
<?php endif; ?>
