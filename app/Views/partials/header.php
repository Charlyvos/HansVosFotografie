<?php
/** Hoofdnavigatie. Variabelen: navTree, switch, homeUrl. */
?>
<header class="site-header" data-site-header>
    <div class="container site-header__inner">
        <?= partial('logo', ['homeUrl' => $homeUrl]) ?>

        <nav class="primary-nav" id="primary-nav" aria-label="<?= e(t('nav_label')) ?>">
            <ul class="primary-nav__list">
<?php foreach ($navTree as $item): ?>
<?php if ($item['key'] === 'home') { continue; } ?>
                <li class="primary-nav__item<?= $item['children'] ? ' has-sub' : '' ?>">
                    <a class="primary-nav__link" href="<?= e($item['url']) ?>"<?= $item['current'] ? ' aria-current="page"' : '' ?>><?= e($item['label']) ?></a>
<?php if ($item['children']): ?>
                    <button type="button" class="sub-toggle" aria-expanded="false" aria-label="<?= e(t('submenu_of') . ' ' . $item['label']) ?>"><?= icon('chevron-down') ?></button>
                    <ul class="submenu">
<?php foreach ($item['children'] as $child): ?>
                        <li><a href="<?= e($child['url']) ?>"><?= e($child['label']) ?></a></li>
<?php endforeach; ?>
                    </ul>
<?php endif; ?>
                </li>
<?php endforeach; ?>
            </ul>
        </nav>

        <div class="site-header__tools">
            <?= partial('lang-switch', ['switch' => $switch]) ?>
            <button type="button" class="menu-toggle" aria-expanded="false" aria-controls="primary-nav" data-menu-toggle>
                <span class="menu-toggle__label"><?= e(t('menu')) ?></span>
                <span class="menu-toggle__bars" aria-hidden="true"></span>
            </button>
        </div>
    </div>
</header>
