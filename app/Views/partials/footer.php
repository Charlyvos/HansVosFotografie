<?php
/** Footer. Variabelen: navTree, switch, homeUrl, debug. */
$socialItems = [];
foreach (['youtube' => 'YouTube', 'instagram' => 'Instagram', 'linkedin' => 'LinkedIn'] as $key => $name) {
    $url = (string)\App\Core\Config::get('social.' . $key, '');
    if (str_starts_with($url, 'https://')) {
        $socialItems[] = ['key' => $key, 'name' => $name, 'url' => $url];
    } elseif (!empty($debug)) {
        // Alleen lokaal: tonen waar de icoontjes komen, zodat de opmaak te beoordelen is.
        $socialItems[] = ['key' => $key, 'name' => $name, 'url' => ''];
    }
}
?>
<footer class="site-footer">
    <div class="container">
        <div class="site-footer__top">
            <?= partial('logo', ['homeUrl' => $homeUrl]) ?>

            <nav class="site-footer__nav" aria-label="<?= e(t('footer_nav_label')) ?>">
                <ul>
<?php foreach ($navTree as $item): ?>
<?php if ($item['key'] === 'home') { continue; } ?>
                    <li><a href="<?= e($item['url']) ?>"><?= e($item['label']) ?></a></li>
<?php endforeach; ?>
                </ul>
            </nav>

            <div class="site-footer__side">
<?php if ($socialItems): ?>
                <ul class="social" aria-label="<?= e(t('footer.social')) ?>">
<?php foreach ($socialItems as $item): ?>
<?php if ($item['url'] !== ''): ?>
                    <li><a href="<?= e($item['url']) ?>" rel="noopener" aria-label="<?= e($item['name']) ?>"><?= icon($item['key']) ?></a></li>
<?php else: ?>
                    <li><span class="social__pending" title="<?= e($item['name'] . ': ' . t('footer.social_pending')) ?>"><?= icon($item['key']) ?></span></li>
<?php endif; ?>
<?php endforeach; ?>
                </ul>
<?php endif; ?>
                <?= partial('lang-switch', ['switch' => $switch]) ?>
            </div>
        </div>
        <div class="site-footer__bottom">
            <p>&copy; <?= e(date('Y')) ?> <?= e(t('footer.copyright')) ?></p>
        </div>
    </div>
</footer>
