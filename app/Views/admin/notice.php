<?php
/** Melding. Variabelen: heading, text, href, label, code. */
?>
<section class="panel panel--narrow">
    <h1><?= e($heading) ?></h1>
    <p><?= e($text) ?></p>
<?php if ($code !== ''): ?>
    <pre class="code"><?= e($code) ?></pre>
<?php endif; ?>
<?php if (!empty($href) && !empty($label)): ?>
    <p><a class="btn" href="<?= e($href) ?>"><?= e($label) ?></a></p>
<?php endif; ?>
</section>
