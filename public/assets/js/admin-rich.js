/* Hans Vos Fotografie - beheer: lichte opmaakeditor (milestone 2.1).
   Maakt van elke <textarea data-rich="L|V"> een editor met een beperkte toolbar. De textarea blijft het formulierveld (zelfde
   id en name) en krijgt bij elke wijziging en bij verzenden de actuele HTML. Zonder JavaScript blijft de textarea gewoon staan.

   Veiligheid: dit script is geen beveiligingslaag. De server (App\Core\Rich) controleert en schoont alles opnieuw op.
   Hier wordt inhoud nooit als HTML-tekst in de pagina gezet: geladen en geplakte inhoud wordt in een inerte
   DOMParser-document gelezen en daarna knoop voor knoop opnieuw opgebouwd uit een toegestane lijst.

   Profielen: L = vet, cursief, links. V = ook kop 2, kop 3, opsommingen en genummerde lijsten. */
(function () {
    'use strict';

    var MAX_DEPTH = 32;
    var DEFAULT_MAX_TEXT = 4000;

    var PROFILES = {
        L: { headings: false, lists: false },
        V: { headings: true, lists: true }
    };

    // Elementen die met hun inhoud verdwijnen.
    var DROP = {};
    ('script style iframe frame frameset object embed applet form input button select option optgroup textarea fieldset label ' +
     'datalist output template noscript noembed noframes svg math link meta base head title audio video canvas source track param ' +
     'dialog menu img picture map area slot portal plaintext xmp listing hr').split(' ').forEach(function (name) { DROP[name] = true; });

    // Blokelementen waarvan de inhoud blijft maar de tag niet.
    var CONTAINERS = {};
    ('div section article aside header footer main nav blockquote pre address figure figcaption table thead tbody tfoot tr td th ' +
     'caption dl dt dd details summary center li body html').split(' ').forEach(function (name) { CONTAINERS[name] = true; });

    // ---------------------------------------------------------------- links

    function schemeOf(value) {
        var match = /^([a-z][a-z0-9+.\-]*):/i.exec(value);
        return match ? match[1].toLowerCase() : null;
    }

    /* Spiegel van Rich::safeHref (alleen voor de gebruiker; de server beslist). Geeft de href terug of null. */
    function safeHref(href) {
        if (typeof href !== 'string') { return null; }
        href = href.replace(/^\s+|\s+$/g, '');
        if (href === '' || href.length > 2000) { return null; }
        if (/[\u0000-\u001F\u007F\\]/.test(href) || /\s/.test(href)) { return null; }

        var probe = href;
        for (var i = 0; i < 3; i++) {
            var decoded;
            try { decoded = decodeURIComponent(probe); } catch (error) { break; }
            if (decoded === probe) { break; }
            probe = decoded;
        }
        probe = probe.replace(/[\u0000-\u0020\u007F-\u009F\u00A0\u1680\u180E\u2000-\u200F\u2028-\u202F\u205F-\u2064\u3000\uFEFF]+/g, '');

        var rawScheme = schemeOf(href);
        var probeScheme = schemeOf(probe);
        if (rawScheme !== null || probeScheme !== null) {
            if (rawScheme !== probeScheme || ['http', 'https', 'mailto', 'tel'].indexOf(rawScheme) === -1) { return null; }
            if (/["<>`]/.test(href)) { return null; }
            if (rawScheme === 'http' || rawScheme === 'https') {
                return /^https?:\/\/[^\/?#]+/i.test(href) ? href : null;
            }
            if (rawScheme === 'mailto') {
                var address = href.slice(7).split('?')[0];
                try { address = decodeURIComponent(address); } catch (error) { return null; }
                return /^[^\s@,;<>]+@[^\s@,;<>]+\.[^\s@,;<>]+$/.test(address) ? href : null;
            }
            return /^tel:\+?[0-9][0-9().\-]{2,29}$/i.test(href) ? href : null;
        }

        if (href.indexOf('//') === 0 || probe.indexOf('//') === 0) { return null; }
        var first = probe.slice(0, probe.search(/[\/?#]|$/));
        if (first.indexOf(':') !== -1) { return null; }
        return href;
    }

    /* Maakt van wat iemand typt een bruikbaar webadres. Relatieve paden moeten met / beginnen. */
    function normalizeUrl(raw) {
        var value = String(raw === null || raw === undefined ? '' : raw).replace(/^\s+|\s+$/g, '');
        if (value === '') { return ''; }
        if (schemeOf(value) !== null || /^[\/#?]/.test(value)) { return value; }
        if (/^[^\s@\/:]+@[^\s@\/:]+\.[^\s@\/:]+$/.test(value)) { return 'mailto:' + value; }
        if (/^\+?[0-9][0-9 ().\-]{5,}$/.test(value)) {
            return 'tel:' + (value.charAt(0) === '+' ? '+' : '') + value.replace(/[^0-9]/g, '');
        }
        if (/^(www\.)?[a-z0-9\-]+(\.[a-z0-9\-]+)+([\/?#].*)?$/i.test(value)) { return 'https://' + value; }
        return value;
    }

    // ---------------------------------------------------------------- omzetten naar toegestane inhoud

    function nameOf(node) { return node.nodeName.toLowerCase(); }

    function collapse(text) { return text.replace(/[\u00A0 \t\r\n\f]+/g, ' '); }

    function hasContent(element) { return element.textContent.replace(/\s+/g, '') !== ''; }

    function styleFlags(node) {
        var style = node.style || {};
        var weight = String(style.fontWeight || '').toLowerCase();
        var numeric = parseInt(weight, 10);
        return {
            bold: weight === 'bold' || weight === 'bolder' || (!isNaN(numeric) && numeric >= 600),
            normalWeight: weight === 'normal' || (!isNaN(numeric) && numeric > 0 && numeric < 600),
            italic: String(style.fontStyle || '').toLowerCase() === 'italic'
        };
    }

    function copyState(state) { return { strong: state.strong, em: state.em, link: state.link }; }

    function wrap(tag, node, target, state, depth) {
        var key = tag === 'strong' ? 'strong' : 'em';
        if (state[key]) {
            inline(node, target, state, depth + 1);
            return;
        }
        var element = document.createElement(tag);
        var next = copyState(state);
        next[key] = true;
        inline(node, element, next, depth + 1);
        if (hasContent(element)) { target.appendChild(element); }
    }

    function inlineNode(node, target, state, depth) {
        if (node.nodeType === 3) {
            target.appendChild(document.createTextNode(collapse(node.nodeValue || '')));
            return;
        }
        if (node.nodeType !== 1) { return; }
        var name = nameOf(node);
        if (DROP[name]) { return; }
        if (depth > MAX_DEPTH) {
            target.appendChild(document.createTextNode(collapse(node.textContent || '')));
            return;
        }
        if (name === 'br') { target.appendChild(document.createElement('br')); return; }

        var flags = styleFlags(node);
        if (name === 'strong' || name === 'b') {
            // Google Docs wikkelt geplakte tekst in <b style="font-weight:normal">: dat is geen vet.
            if (name === 'b' && flags.normalWeight) { inline(node, target, state, depth + 1); return; }
            wrap('strong', node, target, state, depth);
            return;
        }
        if (name === 'em' || name === 'i') { wrap('em', node, target, state, depth); return; }
        if (name === 'a') {
            if (state.link) { inline(node, target, state, depth + 1); return; }
            var href = safeHref(node.getAttribute('href') || '');
            if (href === null) { inline(node, target, state, depth + 1); return; }
            var link = document.createElement('a');
            link.setAttribute('href', href);
            if (String(node.getAttribute('target') || '').toLowerCase() === '_blank') {
                link.setAttribute('target', '_blank');
                link.setAttribute('rel', 'noopener noreferrer');
            }
            var next = copyState(state);
            next.link = true;
            inline(node, link, next, depth + 1);
            if (hasContent(link)) { target.appendChild(link); }
            return;
        }

        // Word en Google Docs zetten vet en cursief in stijlen op een span.
        if (name === 'span' || name === 'font') {
            if (flags.bold && !state.strong) { wrap('strong', node, target, state, depth); return; }
            if (flags.italic && !state.em) { wrap('em', node, target, state, depth); return; }
        }

        inline(node, target, state, depth + 1);
        if (CONTAINERS[name] || /^h[1-6]$/.test(name) || name === 'p' || name === 'ul' || name === 'ol') {
            target.appendChild(document.createTextNode(' '));
        }
    }

    function inline(source, target, state, depth) {
        for (var i = 0; i < source.childNodes.length; i++) {
            inlineNode(source.childNodes[i], target, state, depth);
        }
    }

    function listItems(list, depth, items) {
        if (depth > MAX_DEPTH) { return; }
        for (var i = 0; i < list.childNodes.length; i++) {
            var child = list.childNodes[i];
            var li = document.createElement('li');
            var nested = [];
            if (child.nodeType === 3) {
                li.appendChild(document.createTextNode(collapse(child.nodeValue || '')));
            } else if (child.nodeType === 1) {
                var name = nameOf(child);
                if (DROP[name]) { continue; }
                if (name === 'ul' || name === 'ol') {
                    listItems(child, depth + 1, items);
                    continue;
                }
                if (name === 'li') {
                    for (var j = 0; j < child.childNodes.length; j++) {
                        var part = child.childNodes[j];
                        if (part.nodeType === 1 && (nameOf(part) === 'ul' || nameOf(part) === 'ol')) {
                            listItems(part, depth + 1, nested);
                        } else {
                            inlineNode(part, li, { strong: false, em: false, link: false }, depth + 1);
                        }
                    }
                } else {
                    inlineNode(child, li, { strong: false, em: false, link: false }, depth + 1);
                }
            } else {
                continue;
            }
            trimEdges(li);
            if (hasContent(li)) { items.push(li); }
            for (var k = 0; k < nested.length; k++) { items.push(nested[k]); }
        }
    }

    function trimEdges(element) {
        var node;
        while ((node = element.firstChild) && (node.nodeName === 'BR' || (node.nodeType === 3 && !/\S/.test(node.nodeValue || '')))) {
            element.removeChild(node);
        }
        while ((node = element.lastChild) && (node.nodeName === 'BR' || (node.nodeType === 3 && !/\S/.test(node.nodeValue || '')))) {
            element.removeChild(node);
        }
        if (element.firstChild && element.firstChild.nodeType === 3) {
            element.firstChild.nodeValue = element.firstChild.nodeValue.replace(/^ +/, '');
        }
        if (element.lastChild && element.lastChild.nodeType === 3) {
            element.lastChild.nodeValue = element.lastChild.nodeValue.replace(/ +$/, '');
        }
    }

    function blocks(source, out, profile, depth) {
        var current = null;
        function paragraph() {
            if (current === null) {
                current = document.createElement('p');
                out.appendChild(current);
            }
            return current;
        }
        function done(element) {
            trimEdges(element);
            if (hasContent(element)) { out.appendChild(element); }
            current = null;
        }
        if (depth > MAX_DEPTH) {
            var text = collapse(source.textContent || '').replace(/^ +| +$/g, '');
            if (text !== '') { paragraph().appendChild(document.createTextNode(text)); }
            return;
        }

        for (var i = 0; i < source.childNodes.length; i++) {
            var node = source.childNodes[i];
            if (node.nodeType === 3) {
                var value = collapse(node.nodeValue || '');
                if (current === null && value.replace(/ /g, '') === '') { continue; }
                paragraph().appendChild(document.createTextNode(value));
                continue;
            }
            if (node.nodeType !== 1) { continue; }
            var name = nameOf(node);
            if (DROP[name]) { continue; }

            var heading = /^h([1-6])$/.exec(name);
            if (heading !== null || name === 'p') {
                current = null;
                var tag = 'p';
                if (heading !== null && profile.headings) { tag = parseInt(heading[1], 10) <= 2 ? 'h2' : 'h3'; }
                var element = document.createElement(tag);
                inline(node, element, { strong: false, em: false, link: false }, depth + 1);
                done(element);
                continue;
            }
            if (name === 'ul' || name === 'ol') {
                current = null;
                var items = [];
                listItems(node, depth + 1, items);
                if (items.length > 0 && profile.lists) {
                    var list = document.createElement(name);
                    for (var n = 0; n < items.length; n++) { list.appendChild(items[n]); }
                    out.appendChild(list);
                } else {
                    for (var m = 0; m < items.length; m++) {
                        var flat = document.createElement('p');
                        while (items[m].firstChild) { flat.appendChild(items[m].firstChild); }
                        out.appendChild(flat);
                    }
                }
                continue;
            }
            if (CONTAINERS[name]) {
                current = null;
                blocks(node, out, profile, depth + 1);
                continue;
            }
            inlineNode(node, paragraph(), { strong: false, em: false, link: false }, depth + 1);
        }

        // Losse inline-paragrafen opruimen.
        for (var k = out.childNodes.length - 1; k >= 0; k--) {
            var child = out.childNodes[k];
            if (child.nodeName === 'P') {
                trimEdges(child);
                if (!hasContent(child)) { out.removeChild(child); }
            }
        }
    }

    /* Bouwt van een bronknoop een nieuwe, losse container met alleen toegestane inhoud. */
    function convert(source, profile) {
        var out = document.createElement('div');
        blocks(source, out, profile, 0);
        return out;
    }

    function convertHtml(html, profileKey) {
        var doc = new DOMParser().parseFromString('<!DOCTYPE html><html><body>' + html + '</body></html>', 'text/html');
        return convert(doc.body, PROFILES[profileKey] || PROFILES.L).innerHTML;
    }

    function visibleLength(container) {
        var parts = [];
        for (var i = 0; i < container.childNodes.length; i++) { parts.push(container.childNodes[i].textContent || ''); }
        return parts.join(' ').replace(/\s+/g, ' ').replace(/^ | $/g, '').length;
    }

    // ---------------------------------------------------------------- de editor

    function exec(command, argument) {
        try {
            return document.execCommand(command, false, argument === undefined ? null : argument);
        } catch (error) {
            return false;
        }
    }

    function state(command) {
        try {
            return !!document.queryCommandState(command);
        } catch (error) {
            return false;
        }
    }

    function labelFor(id) {
        var labels = document.getElementsByTagName('label');
        for (var i = 0; i < labels.length; i++) {
            if (labels[i].htmlFor === id) { return labels[i]; }
        }
        return null;
    }

    function make(tag, className, text) {
        var element = document.createElement(tag);
        if (className) { element.className = className; }
        if (text) { element.textContent = text; }
        return element;
    }

    function activate(textarea) {
        var profileKey = PROFILES[textarea.getAttribute('data-rich')] ? textarea.getAttribute('data-rich') : 'L';
        var profile = PROFILES[profileKey];
        var maxText = parseInt(textarea.getAttribute('data-rich-max') || '', 10) || DEFAULT_MAX_TEXT;
        var id = textarea.id;
        var form = textarea.form;
        if (!id || !form || textarea.hasAttribute('data-rich-active')) { return false; }

        // Opbouw
        var wrapper = make('div', 'rich-editor');
        var toolbar = make('div', 'rich-editor__toolbar');
        toolbar.setAttribute('role', 'toolbar');
        toolbar.setAttribute('aria-label', 'Opmaak');
        var linkPanel = make('div', 'rich-editor__link');
        linkPanel.hidden = true;
        linkPanel.setAttribute('role', 'group');
        linkPanel.setAttribute('aria-label', 'Link');
        var area = make('div', 'rich-editor__area');
        area.id = id + '-editor';
        area.setAttribute('contenteditable', 'true');
        area.setAttribute('role', 'textbox');
        area.setAttribute('aria-multiline', 'true');
        area.setAttribute('data-profile', profileKey);
        var count = make('p', 'rich-editor__count');

        var label = labelFor(id);
        if (label) {
            if (!label.id) { label.id = id + '-label'; }
            area.setAttribute('aria-labelledby', label.id);
            label.addEventListener('click', function () { area.focus(); });
        } else {
            area.setAttribute('aria-label', textarea.getAttribute('aria-label') || 'Tekst');
        }
        if (textarea.hasAttribute('required')) { area.setAttribute('aria-required', 'true'); }
        if (textarea.hasAttribute('aria-invalid')) { area.setAttribute('aria-invalid', textarea.getAttribute('aria-invalid')); }
        if (textarea.hasAttribute('aria-describedby')) { area.setAttribute('aria-describedby', textarea.getAttribute('aria-describedby')); }

        // Inhoud veilig laden: inert lezen, opnieuw opbouwen.
        var container = convert(new DOMParser().parseFromString('<!DOCTYPE html><html><body>' + textarea.value + '</body></html>', 'text/html').body, profile);
        while (container.firstChild) { area.appendChild(container.firstChild); }
        if (!area.firstChild) {
            var first = document.createElement('p');
            first.appendChild(document.createElement('br'));
            area.appendChild(first);
        }

        var lastRange = null;
        var buttons = [];

        function sync() {
            var clean = convert(area, profile);
            textarea.value = clean.innerHTML;
            var length = visibleLength(clean);
            count.textContent = length + ' van ' + maxText + ' tekens';
            count.className = 'rich-editor__count' + (length > maxText ? ' is-over' : '');
        }

        function selectionRange() {
            var selection = window.getSelection();
            if (!selection || selection.rangeCount === 0) { return null; }
            var range = selection.getRangeAt(0);
            return area.contains(range.commonAncestorContainer) ? range : null;
        }

        function restore() {
            area.focus();
            if (lastRange) {
                var selection = window.getSelection();
                selection.removeAllRanges();
                selection.addRange(lastRange);
            }
        }

        function ancestor(node, names) {
            while (node && node !== area) {
                if (node.nodeType === 1 && names.indexOf(nameOf(node)) !== -1) { return node; }
                node = node.parentNode;
            }
            return null;
        }

        function currentBlock() {
            var range = selectionRange();
            if (!range) { return ''; }
            var block = ancestor(range.startContainer, ['h2', 'h3', 'li', 'p']);
            return block ? nameOf(block) : '';
        }

        function currentLink() {
            var range = selectionRange();
            return range ? ancestor(range.commonAncestorContainer, ['a']) : null;
        }

        function refresh() {
            var range = selectionRange();
            if (range) { lastRange = range.cloneRange(); }
            var block = currentBlock();
            var inList = block === 'li';
            buttons.forEach(function (item) {
                var on = false;
                if (item.id === 'bold') { on = state('bold'); }
                else if (item.id === 'italic') { on = state('italic'); }
                else if (item.id === 'h2' || item.id === 'h3') { on = block === item.id; }
                else if (item.id === 'p') { on = block === 'p' || block === ''; }
                else if (item.id === 'ul') { on = inList && state('insertUnorderedList'); }
                else if (item.id === 'ol') { on = inList && state('insertOrderedList'); }
                else if (item.id === 'link') { on = currentLink() !== null; }
                if (item.toggle) { item.element.setAttribute('aria-pressed', on ? 'true' : 'false'); }
            });
        }

        function run(item) {
            restore();
            if (item.id === 'bold') { exec('bold'); }
            else if (item.id === 'italic') { exec('italic'); }
            else if (item.id === 'h2' || item.id === 'h3') { exec('formatBlock', '<' + (currentBlock() === item.id ? 'p' : item.id) + '>'); }
            else if (item.id === 'p') { exec('formatBlock', '<p>'); }
            else if (item.id === 'ul') { exec('insertUnorderedList'); }
            else if (item.id === 'ol') { exec('insertOrderedList'); }
            else if (item.id === 'clear') { clearFormat(); }
            sync();
            refresh();
        }

        function clearFormat() {
            if (state('insertUnorderedList')) { exec('insertUnorderedList'); }
            if (state('insertOrderedList')) { exec('insertOrderedList'); }
            exec('removeFormat');
            exec('unlink');
            if (profile.headings) { exec('formatBlock', '<p>'); }
        }

        // Toolbar
        var definitions = [
            { id: 'bold', text: 'B', label: 'Vet', title: 'Vet (Ctrl+B)', toggle: true, always: true },
            { id: 'italic', text: 'I', label: 'Cursief', title: 'Cursief (Ctrl+I)', toggle: true, always: true },
            { id: 'p', text: 'Alinea', label: 'Gewone alinea', title: 'Gewone alinea', toggle: true, always: false },
            { id: 'h2', text: 'Kop 2', label: 'Kop 2', title: 'Kop 2', toggle: true, always: false },
            { id: 'h3', text: 'Kop 3', label: 'Kop 3', title: 'Kop 3', toggle: true, always: false },
            { id: 'ul', text: 'Opsomming', label: 'Opsomming', title: 'Opsomming', toggle: true, always: false },
            { id: 'ol', text: 'Genummerd', label: 'Genummerde lijst', title: 'Genummerde lijst', toggle: true, always: false },
            { id: 'link', text: 'Link', label: 'Link invoegen of aanpassen', title: 'Link (Ctrl+K)', toggle: true, always: true },
            { id: 'clear', text: 'Wis opmaak', label: 'Opmaak verwijderen', title: 'Opmaak verwijderen', toggle: false, always: true }
        ];
        definitions.forEach(function (definition) {
            if (!definition.always && !profile.headings) { return; }
            var button = make('button', 'rich-editor__button rich-editor__button--' + definition.id, definition.text);
            button.type = 'button';
            button.title = definition.title;
            button.setAttribute('aria-label', definition.label);
            if (definition.toggle) { button.setAttribute('aria-pressed', 'false'); }
            button.tabIndex = buttons.length === 0 ? 0 : -1;
            button.addEventListener('click', function () {
                if (definition.id === 'link') { openLink(); } else { run(definition); }
            });
            toolbar.appendChild(button);
            buttons.push({ id: definition.id, toggle: definition.toggle, element: button });
        });

        toolbar.addEventListener('mousedown', function (event) {
            // De selectie in het tekstvak moet blijven staan als op een knop wordt geklikt.
            if (event.target !== toolbar) { event.preventDefault(); }
        });
        toolbar.addEventListener('keydown', function (event) {
            var index = -1;
            buttons.forEach(function (item, position) { if (item.element === document.activeElement) { index = position; } });
            if (index === -1) { return; }
            var next = -1;
            if (event.key === 'ArrowRight') { next = (index + 1) % buttons.length; }
            else if (event.key === 'ArrowLeft') { next = (index - 1 + buttons.length) % buttons.length; }
            else if (event.key === 'Home') { next = 0; }
            else if (event.key === 'End') { next = buttons.length - 1; }
            if (next !== -1) {
                event.preventDefault();
                buttons.forEach(function (item) { item.element.tabIndex = -1; });
                buttons[next].element.tabIndex = 0;
                buttons[next].element.focus();
            }
        });

        // Linkpaneel
        var urlId = id + '-url';
        var urlLabel = make('label', '', 'Webadres');
        urlLabel.htmlFor = urlId;
        var url = make('input');
        url.type = 'text';
        url.id = urlId;
        url.setAttribute('autocomplete', 'off');
        url.setAttribute('autocapitalize', 'none');
        url.setAttribute('spellcheck', 'false');
        url.setAttribute('placeholder', 'https://, mailto:, tel: of een pad dat met / begint');
        var blankLabel = make('label', 'check');
        var blank = make('input');
        blank.type = 'checkbox';
        blank.id = id + '-blank';
        blankLabel.appendChild(blank);
        blankLabel.appendChild(document.createTextNode(' Openen in een nieuw tabblad'));
        var message = make('p', 'rich-editor__message');
        message.setAttribute('role', 'alert');
        var actions = make('div', 'rich-editor__actions');
        var apply = make('button', 'btn btn--small', 'Toepassen');
        apply.type = 'button';
        var remove = make('button', 'btn btn--small btn--ghost', 'Link verwijderen');
        remove.type = 'button';
        var cancel = make('button', 'link-button', 'Annuleren');
        cancel.type = 'button';
        actions.appendChild(apply);
        actions.appendChild(remove);
        actions.appendChild(cancel);
        [urlLabel, url, blankLabel, message, actions].forEach(function (part) { linkPanel.appendChild(part); });

        var existing = null;

        function closeLink() {
            linkPanel.hidden = true;
            message.textContent = '';
            restore();
            refresh();
        }

        function openLink() {
            var range = selectionRange() || lastRange;
            if (range) { lastRange = range.cloneRange(); }
            existing = currentLink();
            url.value = existing ? (existing.getAttribute('href') || '') : '';
            blank.checked = existing ? existing.getAttribute('target') === '_blank' : false;
            remove.hidden = existing === null;
            message.textContent = '';
            linkPanel.hidden = false;
            url.focus();
            url.select();
        }

        function setAnchor(anchor, href) {
            anchor.setAttribute('href', href);
            if (blank.checked) {
                anchor.setAttribute('target', '_blank');
                anchor.setAttribute('rel', 'noopener noreferrer');
            } else {
                anchor.removeAttribute('target');
                anchor.removeAttribute('rel');
            }
        }

        function applyLink() {
            var typed = normalizeUrl(url.value);
            if (typed === '') {
                message.textContent = 'Vul een webadres in.';
                url.focus();
                return;
            }
            var href = safeHref(typed);
            if (href === null) {
                message.textContent = 'Dit webadres is niet toegestaan. Gebruik http(s), mailto of tel, of een pad dat met / begint.';
                url.focus();
                return;
            }
            linkPanel.hidden = true;
            message.textContent = '';
            restore();
            var selection = window.getSelection();
            var range = selectionRange();

            if (existing && area.contains(existing)) {
                setAnchor(existing, href);
            } else if (range && range.collapsed) {
                var anchor = document.createElement('a');
                setAnchor(anchor, href);
                anchor.appendChild(document.createTextNode(href.replace(/^(mailto|tel):/i, '')));
                range.insertNode(anchor);
                range.setStartAfter(anchor);
                range.collapse(true);
                selection.removeAllRanges();
                selection.addRange(range);
            } else if (range) {
                exec('createLink', href);
                var anchors = area.getElementsByTagName('a');
                for (var i = 0; i < anchors.length; i++) {
                    var inSelection = false;
                    try { inSelection = selection.containsNode(anchors[i], true); } catch (error) { inSelection = false; }
                    if (inSelection) { setAnchor(anchors[i], href); }
                }
            }
            sync();
            area.focus();
            refresh();
        }

        function removeLink() {
            linkPanel.hidden = true;
            message.textContent = '';
            restore();
            if (existing && area.contains(existing)) {
                var range = document.createRange();
                range.selectNodeContents(existing);
                var selection = window.getSelection();
                selection.removeAllRanges();
                selection.addRange(range);
            }
            exec('unlink');
            sync();
            area.focus();
            refresh();
        }

        apply.addEventListener('click', applyLink);
        remove.addEventListener('click', removeLink);
        cancel.addEventListener('click', closeLink);
        linkPanel.addEventListener('keydown', function (event) {
            if (event.key === 'Enter' && event.target === url) {
                event.preventDefault();
                applyLink();
            } else if (event.key === 'Escape') {
                event.preventDefault();
                closeLink();
            }
        });

        // Tekstvak
        area.addEventListener('input', sync);
        area.addEventListener('keyup', refresh);
        area.addEventListener('mouseup', refresh);
        area.addEventListener('focus', function () {
            exec('defaultParagraphSeparator', 'p');
            exec('styleWithCSS', false);
            refresh();
        });
        area.addEventListener('blur', sync);
        area.addEventListener('keydown', function (event) {
            if (!(event.ctrlKey || event.metaKey) || event.altKey || event.shiftKey) { return; }
            var key = String(event.key).toLowerCase();
            if (key === 'b') { event.preventDefault(); run({ id: 'bold' }); }
            else if (key === 'i') { event.preventDefault(); run({ id: 'italic' }); }
            else if (key === 'k') { event.preventDefault(); openLink(); }
        });

        // Plakken: nooit de HTML van het klembord rechtstreeks overnemen.
        area.addEventListener('paste', function (event) {
            event.preventDefault();
            var data = event.clipboardData;
            if (!data) { return; }
            var html = '';
            var text = '';
            try {
                html = data.getData('text/html') || '';
                text = data.getData('text/plain') || '';
            } catch (error) {
                html = '';
            }
            var inserted = false;
            if (html !== '') {
                var clean = convert(new DOMParser().parseFromString(html, 'text/html').body, profile);
                if (clean.firstChild) {
                    var single = clean.childNodes.length === 1 && clean.firstChild.nodeName === 'P';
                    inserted = exec('insertHTML', single ? clean.firstChild.innerHTML : clean.innerHTML);
                }
            }
            if (!inserted && text !== '') { exec('insertText', text.replace(/\r\n?/g, '\n')); }
            sync();
        });
        // Slepen van inhoud naar het vak zou HTML kunnen binnenhalen langs de plakcontrole.
        area.addEventListener('drop', function (event) { event.preventDefault(); });

        document.addEventListener('selectionchange', function () {
            if (selectionRange()) { refresh(); }
        });

        form.addEventListener('submit', sync);

        // Montage: de textarea blijft het veld, maar is verborgen zolang de editor werkt.
        textarea.parentNode.insertBefore(wrapper, textarea);
        wrapper.appendChild(toolbar);
        wrapper.appendChild(linkPanel);
        wrapper.appendChild(area);
        wrapper.appendChild(count);
        wrapper.appendChild(textarea);
        textarea.hidden = true;
        textarea.removeAttribute('required');
        textarea.setAttribute('data-rich-active', 'true');
        var hint = document.getElementById(id + '-nojs');
        if (hint && hint.parentNode) { hint.parentNode.removeChild(hint); }

        sync();
        return true;
    }

    function init() {
        var supported = !!(document.querySelectorAll && window.DOMParser && document.execCommand && window.getSelection &&
            document.createRange && 'contentEditable' in document.documentElement);
        if (!supported) { return; }
        var fields = document.querySelectorAll('textarea[data-rich]');
        for (var i = 0; i < fields.length; i++) {
            try {
                activate(fields[i]);
            } catch (error) {
                // De textarea blijft bruikbaar als de editor niet kan starten.
                fields[i].hidden = false;
            }
        }
    }

    // Voor de gedragstest (tests/js/admin-rich.test.js).
    window.hvRich = { init: init, convertHtml: convertHtml, normalizeUrl: normalizeUrl, safeHref: safeHref };

    init();
}());
