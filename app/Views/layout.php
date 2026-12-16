<?php
/**
 * Basislayout. Verwachte variabelen: lang, title, canonical, alternates, navTree, switch,
 * homeUrl, noindex, bodyClass, debug, description, ogImage, ogLocale, ogLocaleAlt, jsonLd, content.
 */
?>
<!DOCTYPE html>
<html lang="<?= e($lang) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($title) ?></title>
<?php if (!empty($description)): ?>
    <meta name="description" content="<?= e($description) ?>">
<?php endif; ?>
<?php if (!empty($noindex)): ?>
    <meta name="robots" content="noindex, nofollow">
<?php endif; ?>
<?php if (!empty($canonical)): ?>
    <link rel="canonical" href="<?= e($canonical) ?>">
<?php endif; ?>
<?php foreach ($alternates as $code => $href): ?>
    <link rel="alternate" hreflang="<?= e((string)$code) ?>" href="<?= e($href) ?>">
<?php endforeach; ?>
<?php if (!empty($canonical)): ?>
    <meta property="og:type" content="website">
    <meta property="og:site_name" content="<?= e(t('site_name')) ?>">
    <meta property="og:title" content="<?= e($title) ?>">
<?php if (!empty($description)): ?>
    <meta property="og:description" content="<?= e($description) ?>">
<?php endif; ?>
    <meta property="og:url" content="<?= e($canonical) ?>">
    <meta property="og:locale" content="<?= e($ogLocale) ?>">
<?php foreach ($ogLocaleAlt as $locale): ?>
    <meta property="og:locale:alternate" content="<?= e($locale) ?>">
<?php endforeach; ?>
<?php if (!empty($ogImage)): ?>
    <meta property="og:image" content="<?= e($ogImage) ?>">
    <meta name="twitter:card" content="summary_large_image">
<?php endif; ?>
<?php endif; ?>
<?php if (!empty($jsonLd)): ?>
    <script type="application/ld+json"><?= json_encode($jsonLd, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?></script>
<?php endif; ?>
    <link rel="stylesheet" href="<?= e(asset('css/site.css')) ?>">
    <script src="<?= e(asset('js/site.js')) ?>" defer></script>
<?php foreach (($scripts ?? []) as $script): ?>
    <script src="<?= e(asset('js/' . $script)) ?>" defer></script>
<?php endforeach; ?>
</head>
<body class="<?= e($bodyClass) ?>">
<a class="skip-link" href="#main"><?= e(t('skip_to_content')) ?></a>
<?= partial('header', ['navTree' => $navTree, 'switch' => $switch, 'homeUrl' => $homeUrl]) ?>
<main id="main">
<?= $content ?>
</main>
<?= partial('footer', ['navTree' => $navTree, 'switch' => $switch, 'homeUrl' => $homeUrl, 'debug' => $debug]) ?>
</body>
</html>
