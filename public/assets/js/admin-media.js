/* Hans Vos Fotografie - beheer: live zoeken en filteren in het mediaoverzicht, de fotokiezers en het portfolio.
   Zonder JavaScript werkt het GET-formulier gewoon met de knop Filteren. Met JavaScript zoekt het zoekveld vanzelf
   zodra er 300 ms niet getypt is; een gekozen categorie of status geldt direct. Alleen het resultatengebied wordt
   vervangen en er wordt altijd pagina 1 getoond. */
(function () {
    'use strict';

    var DELAY = 300;
    var SEARCH_MAX = 100;

    var form = document.querySelector('form[data-live-search]');
    var results = document.querySelector('[data-media-results]');
    var input = form ? form.querySelector('input[name="zoek"]') : null;

    if (!form || !results || !input ||
        !window.fetch || !window.URLSearchParams || !window.DOMParser || !window.AbortController ||
        !results.replaceChildren || !window.history || !history.replaceState) {
        return;
    }

    var timer = null;
    var controller = null;
    var sequence = 0;

    // Dezelfde schoonmaak als op de server (MediaAdmin::searchText): stuurtekens en dubbele spaties weg, ingekort.
    function cleanSearch(value) {
        return value.replace(/[\u0000-\u001F\u007F]+/g, ' ').replace(/\s+/g, ' ').trim().slice(0, SEARCH_MAX).trim();
    }

    function field(name) {
        var element = form.elements[name];
        return element && typeof element.value === 'string' ? element.value : '';
    }

    // Adres zoals MediaAdmin::url(): alleen niet-standaardwaarden, nooit een paginanummer (dus pagina 1).
    function currentUrl() {
        var params = new URLSearchParams();
        var q = cleanSearch(input.value);
        var category = field('categorie');
        var status = field('status');
        if (q !== '') { params.set('zoek', q); }
        if (/^[1-9][0-9]{0,9}$/.test(category)) { params.set('categorie', category); }
        if (status === 'gearchiveerd' || status === 'alle') { params.set('status', status); }
        if (field('teksten') === 'aandacht') { params.set('teksten', 'aandacht'); }
        var query = params.toString();
        return form.getAttribute('action') + (query !== '' ? '?' + query : '');
    }

    var lastUrl = currentUrl();

    function run() {
        timer = null;
        var url = currentUrl();
        // Niets veranderd (bijvoorbeeld alleen een extra spatie): geen verzoek.
        if (url === lastUrl) { return; }

        if (controller) { controller.abort(); }
        controller = new AbortController();
        var mine = ++sequence;
        results.setAttribute('aria-busy', 'true');

        fetch(url, { credentials: 'same-origin', headers: { 'Accept': 'text/html' }, signal: controller.signal })
            .then(function (response) {
                // Een doorverwijzing (bijvoorbeeld naar het inlogscherm) of een fout: gewoon die pagina openen.
                if (!response.ok || response.redirected) {
                    window.location.assign(url);
                    return null;
                }
                return response.text();
            })
            .then(function (html) {
                if (html === null || mine !== sequence) { return; }
                var fresh = new DOMParser().parseFromString(html, 'text/html').querySelector('[data-media-results]');
                if (!fresh) {
                    window.location.assign(url);
                    return;
                }
                var nodes = Array.prototype.map.call(fresh.childNodes, function (node) {
                    return document.importNode(node, true);
                });
                results.replaceChildren.apply(results, nodes);
                history.replaceState(null, '', url);
                lastUrl = url;
                results.removeAttribute('aria-busy');
                document.dispatchEvent(new window.CustomEvent('media:results'));
            })
            .catch(function (error) {
                if (error && error.name === 'AbortError') { return; }
                if (mine === sequence) { results.removeAttribute('aria-busy'); }
            });
    }

    function schedule() {
        if (timer !== null) { clearTimeout(timer); }
        timer = setTimeout(run, DELAY);
    }

    input.addEventListener('input', function (event) {
        if (event.isComposing) { return; }
        schedule();
    });
    input.addEventListener('compositionend', schedule);

    // Een categorie of status wordt direct toegepast (en toont dus weer pagina 1).
    form.addEventListener('change', function (event) {
        if (!event.target || event.target.tagName !== 'SELECT') { return; }
        if (timer !== null) { clearTimeout(timer); }
        run();
    });

    // Na een upload: de resultaten opnieuw ophalen met dezelfde filters.
    document.addEventListener('media:refresh', function () {
        lastUrl = null;
        run();
    });

    // Met Enter of de knop Filteren gaat het formulier gewoon zelf (en dus ook naar pagina 1).
    form.addEventListener('submit', function () {
        if (timer !== null) { clearTimeout(timer); timer = null; }
        sequence++;
        if (controller) { controller.abort(); }
    });
}());

/* Hans Vos Fotografie - beheer: meerdere foto's selecteren in het mediaoverzicht en aan een categorie toevoegen.
   De selectie geldt voor de foto's die op het scherm staan: wat door zoeken of filteren verdwijnt, valt eruit.
   Zonder JavaScript blijven de selectievakjes verborgen; categorieen wijzigen kan dan per foto. */
(function () {
    'use strict';

    var bar = document.querySelector('[data-bulk-bar]');
    var tools = document.querySelector('[data-bulk-tools]');
    var results = document.querySelector('[data-media-results]');
    if (!bar || !tools || !results) { return; }

    var confirmRow = bar.querySelector('[data-bulk-confirm]');
    var select = bar.querySelector('select[name="doelcategorie"]');
    var confirmed = bar.querySelector('input[name="bevestigd"]');
    var selected = {};

    function boxes() { return Array.prototype.slice.call(results.querySelectorAll('input[name="foto[]"]')); }
    function chosen() { return boxes().filter(function (box) { return box.checked; }); }
    function photos(n) { return n === 1 ? "1 foto" : n + " foto's"; }

    function closeConfirm() {
        confirmRow.hidden = true;
        confirmed.value = '0';
    }

    function update() {
        var count = chosen().length;
        selected = {};
        boxes().forEach(function (box) {
            if (box.checked) { selected[box.value] = true; }
            var card = box.closest('.media-card');
            if (card) { card.classList.toggle('is-selected', box.checked); }
        });
        bar.hidden = count === 0;
        bar.querySelector('[data-bulk-count]').textContent = photos(count) + ' geselecteerd';
        closeConfirm();
    }

    // Na zoeken, filteren of uploaden: vakjes tonen en de selectie herstellen voor wat nog zichtbaar is.
    function refresh() {
        var items = results.querySelectorAll('[data-bulk-item]');
        Array.prototype.forEach.call(items, function (item) { item.hidden = false; });
        boxes().forEach(function (box) { if (selected[box.value]) { box.checked = true; } });
        tools.hidden = items.length === 0;
        update();
    }

    function setAll(checked) {
        boxes().forEach(function (box) { box.checked = checked; });
        update();
    }

    function ask() {
        var count = chosen().length;
        if (!select || count === 0) { return; }
        if (select.value === '') { select.focus(); return; }
        bar.querySelector('[data-bulk-question]').textContent = photos(count) + ' toevoegen aan de categorie \u201c'
            + select.options[select.selectedIndex].text + '\u201d? Andere categorie\u00ebn blijven gekoppeld.';
        confirmed.value = '1';
        confirmRow.hidden = false;
        confirmRow.querySelector('button[type="submit"]').focus();
    }

    results.addEventListener('change', function (event) {
        if (event.target && event.target.name === 'foto[]') { update(); }
    });
    tools.querySelector('[data-bulk-all]').addEventListener('click', function () { setAll(true); });
    bar.querySelector('[data-bulk-clear]').addEventListener('click', function () { setAll(false); });
    bar.querySelector('[data-bulk-cancel]').addEventListener('click', closeConfirm);
    if (select) {
        select.addEventListener('change', closeConfirm);
        bar.querySelector('[data-bulk-assign]').addEventListener('click', ask);
    }
    bar.addEventListener('submit', function (event) {
        if (confirmed.value !== '1' || chosen().length === 0) {
            event.preventDefault();
            ask();
            return;
        }
        bar.querySelector('input[name="terug"]').value = window.location.search;
    });
    document.addEventListener('media:results', refresh);
    refresh();
}());
