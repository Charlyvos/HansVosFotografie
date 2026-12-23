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
