<?php
/**
 * Zoek- en filterbalk van de mediabibliotheek, de fotokiezers en het portfolio.
 * Variabelen: action, filters, categories (id => [id, title]), statuses (waarde => naam, of null).
 * Met JavaScript (admin-media.js) wordt direct gezocht en gefilterd; zonder JavaScript is er de knop Filteren.
 */
?>
    <form method="get" action="<?= e($action) ?>" class="filters" data-live-search>
        <div class="filters__field">
            <label for="zoek">Zoeken op titel of bestandsnaam</label>
            <input id="zoek" name="zoek" type="search" maxlength="<?= (int)\App\Admin\MediaAdmin::SEARCH_MAX ?>" value="<?= e($filters['q']) ?>">
        </div>
        <div class="filters__field">
            <label for="categorie">Categorie</label>
            <select id="categorie" name="categorie">
                <option value="">Alle categorieën</option>
<?php foreach ($categories as $category): ?>
                <option value="<?= (int)$category['id'] ?>"<?= $filters['category'] === $category['id'] ? ' selected' : '' ?>><?= e($category['title']) ?></option>
<?php endforeach; ?>
            </select>
        </div>
<?php if ($statuses !== null): ?>
        <div class="filters__field">
            <label for="status">Status</label>
            <select id="status" name="status">
<?php foreach ($statuses as $value => $label): ?>
                <option value="<?= e($value) ?>"<?= $filters['status'] === $value ? ' selected' : '' ?>><?= e($label) ?></option>
<?php endforeach; ?>
            </select>
        </div>
<?php endif; ?>
<?php if (!empty($textFilter)): ?>
        <div class="filters__field">
            <label for="teksten">Teksten</label>
            <select id="teksten" name="teksten">
                <option value="">Alle foto's</option>
                <option value="aandacht"<?= !empty($filters['texts']) ? ' selected' : '' ?>>Titel of alt-tekst nakijken</option>
            </select>
        </div>
<?php endif; ?>
        <div class="filters__actions">
            <noscript><button class="btn btn--small" type="submit">Filteren</button></noscript>
            <a class="link-button" href="<?= e($action) ?>">Wissen</a>
        </div>
    </form>
