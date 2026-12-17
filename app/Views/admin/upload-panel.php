<?php
/** Uploadpaneel van de mediabibliotheek (public/assets/js/admin-upload.js). Variabelen: categories. */
$bytes = static function (string $key): int {
    $value = trim((string)ini_get($key));
    $number = (int)$value;
    return match (strtolower(substr($value, -1))) {
        'g' => $number * 1073741824,
        'm' => $number * 1048576,
        'k' => $number * 1024,
        default => $number,
    };
};
$maxFile = min($bytes('upload_max_filesize') ?: PHP_INT_MAX, \App\Core\PhotoUploader::MAX_VARIANT_BYTES);
$missing = \App\Core\PhotoImporter::missingRequirements();
?>
<details class="upload" data-upload data-max-file="<?= (int)$maxFile ?>" data-max-post="<?= (int)$bytes('post_max_size') ?>" data-max-original="<?= (int)\App\Core\PhotoUploader::MAX_ORIGINAL_BYTES ?>">
    <summary class="btn btn--small">Foto's uploaden</summary>
    <div class="upload__body">
<?php if ($missing !== []): ?>
        <p class="message message--error">Uploaden kan niet op deze server: <?= e(implode(' ', $missing)) ?></p>
<?php else: ?>
        <noscript><p class="message message--error">Voor uploaden is JavaScript nodig: de foto's worden in de browser verkleind.</p></noscript>
        <?= \App\Core\Csrf::field() ?>
        <label for="upload-category">Categorie voor deze foto's</label>
        <select id="upload-category" data-upload-category>
            <option value="">Kies een categorie</option>
<?php foreach ($categories as $category): ?>
            <option value="<?= (int)$category['id'] ?>"><?= e($category['title']) ?><?= $category['visible'] ? '' : ' (verborgen)' ?></option>
<?php endforeach; ?>
        </select>
        <label class="upload__drop" data-upload-drop>
            <span>Sleep foto's hierheen of klik om te kiezen</span>
            <span class="hint">JPEG, PNG of WebP, tot 80 MB per foto. Je originelen blijven op deze computer: alleen verkleinde webversies worden verstuurd.</span>
            <input type="file" accept="image/jpeg,image/png,image/webp" multiple data-upload-input>
        </label>
        <ul class="upload__list" data-upload-list></ul>
        <progress data-upload-progress max="1" value="0" hidden></progress>
        <p role="status" data-upload-status></p>
        <button class="btn btn--small" type="button" data-upload-start disabled>Uploaden</button>
<?php endif; ?>
    </div>
</details>
