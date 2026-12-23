/* Hans Vos Fotografie - eenvoudige lightbox voor de portfoliopagina.
   Zonder JavaScript zijn de foto's gewone links naar het grote (geoptimaliseerde) bestand. Met JavaScript opent een klik
   op een foto een grote weergave van de foto's van het zichtbare tabblad.
   Sluiten: sluitknop, Escape of klikken buiten de afbeelding. Vorige/volgende: knoppen, pijltjestoetsen of vegen.
   Er worden alleen de geoptimaliseerde formaten uit srcset gebruikt, nooit de originele bestanden. */
(function () {
    'use strict';

    var root = document.querySelector('[data-portfolio]');
    if (!root || !root.querySelector('a[data-lightbox]')) { return; }

    var labels = { dialog: '', close: 'Close', prev: 'Previous', next: 'Next', counter: '{n} / {total}' };
    try {
        var parsed = JSON.parse(root.getAttribute('data-lightbox-labels') || '{}');
        Object.keys(parsed).forEach(function (key) { if (typeof parsed[key] === 'string') { labels[key] = parsed[key]; } });
    } catch (error) { /* standaardteksten */ }

    var html = document.documentElement;
    var box = null, img, caption, count, closeBtn, prevBtn, nextBtn;
    var items = [], index = 0, opener = null, startX = 0, startY = 0, tracking = false;

    function el(tag, className, attrs) {
        var node = document.createElement(tag);
        if (className) { node.className = className; }
        Object.keys(attrs || {}).forEach(function (name) { node.setAttribute(name, attrs[name]); });
        return node;
    }

    function build() {
        box = el('div', 'lightbox', { role: 'dialog', 'aria-modal': 'true', 'aria-label': labels.dialog, hidden: '' });
        var figure = el('figure', 'lightbox__figure');
        img = el('img', 'lightbox__img', { alt: '' });
        caption = el('figcaption', 'lightbox__caption');
        figure.appendChild(img);
        figure.appendChild(caption);
        count = el('p', 'lightbox__count', { 'aria-live': 'polite' });
        closeBtn = el('button', 'lightbox__btn lightbox__close', { type: 'button', 'aria-label': labels.close });
        closeBtn.textContent = '\u00d7';
        prevBtn = el('button', 'lightbox__btn lightbox__prev', { type: 'button', 'aria-label': labels.prev });
        prevBtn.textContent = '\u2039';
        nextBtn = el('button', 'lightbox__btn lightbox__next', { type: 'button', 'aria-label': labels.next });
        nextBtn.textContent = '\u203a';
        [figure, count, closeBtn, prevBtn, nextBtn].forEach(function (node) { box.appendChild(node); });
        document.body.appendChild(box);

        closeBtn.addEventListener('click', close);
        prevBtn.addEventListener('click', function () { show(index - 1); });
        nextBtn.addEventListener('click', function () { show(index + 1); });
        // Klikken buiten de afbeelding (achtergrond of het lege deel naast de foto) sluit.
        box.addEventListener('click', function (event) {
            if (event.target === box || event.target === figure) { close(); }
        });
        box.addEventListener('touchstart', function (event) {
            if (event.touches.length !== 1) { tracking = false; return; }
            tracking = true; startX = event.touches[0].clientX; startY = event.touches[0].clientY;
        }, { passive: true });
        box.addEventListener('touchend', function (event) {
            if (!tracking || !event.changedTouches.length) { return; }
            tracking = false;
            var dx = event.changedTouches[0].clientX - startX;
            var dy = event.changedTouches[0].clientY - startY;
            if (Math.abs(dx) > 50 && Math.abs(dx) > Math.abs(dy) * 1.5) { show(index + (dx < 0 ? 1 : -1)); }
        }, { passive: true });
    }

    function load(i) {
        var item = items[i];
        if (!item) { return null; }
        return item;
    }

    function preload(i) {
        var item = load(i);
        if (item && typeof window.Image === 'function') {
            var pre = new window.Image();
            if (item.srcset) { pre.srcset = item.srcset; pre.sizes = '100vw'; }
            pre.src = item.src;
        }
    }

    function show(i) {
        if (items.length === 0) { return; }
        index = (i + items.length) % items.length;
        var item = items[index];
        box.classList.add('is-loading');
        img.onload = img.onerror = function () { box.classList.remove('is-loading'); };
        img.alt = item.alt || item.caption;
        if (item.srcset) { img.setAttribute('srcset', item.srcset); img.setAttribute('sizes', '100vw'); } else { img.removeAttribute('srcset'); img.removeAttribute('sizes'); }
        if (item.width) { img.setAttribute('width', item.width); } else { img.removeAttribute('width'); }
        if (item.height) { img.setAttribute('height', item.height); } else { img.removeAttribute('height'); }
        img.src = item.src;
        caption.textContent = item.caption;
        caption.hidden = item.caption === '';
        count.textContent = labels.counter.replace('{n}', String(index + 1)).replace('{total}', String(items.length));
        var single = items.length < 2;
        prevBtn.hidden = single;
        nextBtn.hidden = single;
        if (!single) { preload((index + 1) % items.length); preload((index - 1 + items.length) % items.length); }
    }

    function open(link) {
        var panel = link.closest('[data-panel]') || root;
        var links = Array.prototype.slice.call(panel.querySelectorAll('a[data-lightbox]'));
        items = links.map(function (a) {
            return {
                src: a.getAttribute('href'),
                srcset: a.getAttribute('data-srcset') || '',
                width: a.getAttribute('data-width') || '',
                height: a.getAttribute('data-height') || '',
                caption: a.getAttribute('data-caption') || '',
                alt: a.getAttribute('data-alt') || ''
            };
        });
        if (!box) { build(); }
        opener = link;
        box.hidden = false;
        html.classList.add('lightbox-open');
        show(links.indexOf(link));
        closeBtn.focus();
        document.addEventListener('keydown', onKey);
    }

    function close() {
        if (!box || box.hidden) { return; }
        box.hidden = true;
        html.classList.remove('lightbox-open');
        document.removeEventListener('keydown', onKey);
        img.removeAttribute('src');
        img.removeAttribute('srcset');
        if (opener && typeof opener.focus === 'function') { opener.focus(); }
        opener = null;
    }

    function onKey(event) {
        if (event.key === 'Escape' || event.key === 'Esc') { event.preventDefault(); close(); return; }
        if (event.key === 'ArrowLeft') { event.preventDefault(); show(index - 1); return; }
        if (event.key === 'ArrowRight') { event.preventDefault(); show(index + 1); return; }
        if (event.key === 'Tab') {
            // Focus blijft binnen de lightbox.
            var focusable = [closeBtn, prevBtn, nextBtn].filter(function (b) { return !b.hidden; });
            var position = focusable.indexOf(document.activeElement);
            event.preventDefault();
            var next = event.shiftKey ? position - 1 : position + 1;
            focusable[(next + focusable.length) % focusable.length].focus();
        }
    }

    root.addEventListener('click', function (event) {
        var link = event.target.closest ? event.target.closest('a[data-lightbox]') : null;
        if (!link || !root.contains(link)) { return; }
        // Met een toetscombinatie of middelste muisknop: gewoon de link volgen (bijvoorbeeld in een nieuw tabblad).
        if (event.defaultPrevented || event.button > 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) { return; }
        event.preventDefault();
        open(link);
    });
}());
