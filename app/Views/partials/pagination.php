<?php
/**
 * Paginering met vorige, volgende en paginanummers.
 * Variabelen: current, total, baseUrl, param. Pagina 1 heeft de URL zonder parameter.
 */
$url = static fn (int $p): string => $p === 1 ? $baseUrl : $baseUrl . '?' . $param . '=' . $p;

$numbers = [];
for ($p = 1; $p <= $total; $p++) {
    if ($p === 1 || $p === $total || abs($p - $current) <= 1) {
        $numbers[] = $p;
    }
}
?>
<nav class="pagination" aria-label="<?= e(t('pagination.label')) ?>">
<?php if ($current > 1): ?>
    <a class="btn btn--outline-dark btn--prev" href="<?= e($url($current - 1)) ?>" rel="prev"><?= icon('arrow-left') ?><span><?= e(t('pagination.prev')) ?></span></a>
<?php else: ?>
    <span class="pagination__spacer"></span>
<?php endif; ?>

    <ul class="pagination__numbers">
<?php $previous = 0; ?>
<?php foreach ($numbers as $p): ?>
<?php if ($p - $previous > 1): ?>
        <li class="pagination__gap" aria-hidden="true">&hellip;</li>
<?php endif; ?>
        <li>
<?php if ($p === $current): ?>
            <span class="pagination__item is-current" aria-current="page"><span class="sr-only"><?= e(t('pagination.page')) ?> </span><?= $p ?></span>
<?php else: ?>
            <a class="pagination__item" href="<?= e($url($p)) ?>"><span class="sr-only"><?= e(t('pagination.page')) ?> </span><?= $p ?></a>
<?php endif; ?>
        </li>
<?php $previous = $p; ?>
<?php endforeach; ?>
    </ul>

<?php if ($current < $total): ?>
    <a class="btn btn--outline-dark" href="<?= e($url($current + 1)) ?>" rel="next"><span><?= e(t('pagination.next')) ?></span><?= icon('arrow-right') ?></a>
<?php else: ?>
    <span class="pagination__spacer"></span>
<?php endif; ?>
</nav>
