/* Optionele gedragstest voor public/assets/js/lightbox.js (Node + jsdom; de site zelf heeft geen Node nodig).
   Gebruik:  cd tests/js && npm install jsdom --no-save && node lightbox.test.js
   Getest: openen, sluiten (knop, Escape, klik buiten de afbeelding, niet bij klik op de afbeelding), vorige/volgende (knoppen,
   pijltoetsen, vegen, rondlopen), alleen de foto's van het zichtbare tabblad, de grootste variant als bron met srcset,
   toetscombinaties volgen de link, focusbeheer en scrollblokkade, labels uit de pagina, en geen werking zonder links.
   Wat dit NIET dekt: echte aanraking, schermgroottes en laadgedrag op een telefoon of desktop (zie de handmatige controle in docs/RONDE2.md). */
'use strict';
const fs = require('fs');
const path = require('path');
const { JSDOM } = require('jsdom');

const source = fs.readFileSync(path.join(__dirname, '../../public/assets/js/lightbox.js'), 'utf8');
let failures = 0;
function check(name, ok) { if (!ok) { failures++; } console.log((ok ? '  ok      ' : '  MISLUKT ') + name); }

const LABELS = JSON.stringify({ dialog: 'Grote weergave', close: 'Sluiten', prev: 'Vorige foto', next: 'Volgende foto', counter: 'Foto {n} van {total}' });
function link(n, panelHidden) {
    return '<li><a href="/media/photos/f' + n + '-2000.webp" data-lightbox data-srcset="/media/photos/f' + n + '-640.webp 640w, /media/photos/f' + n + '-2000.webp 2000w" data-width="2000" data-height="1333" data-caption="Foto ' + n + '"><img alt="" src="/media/photos/f' + n + '-640.webp"></a></li>';
}
function setup(options) {
    options = options || {};
    const count = options.count === undefined ? 3 : options.count;
    let panelOne = '';
    for (let i = 1; i <= count; i++) { panelOne += link(i); }
    const html = '<!DOCTYPE html><body><section data-portfolio data-lightbox-labels=\'' + LABELS + '\'>'
        + '<div data-panel id="een"><ul>' + panelOne + '</ul></div>'
        + '<div data-panel id="twee" hidden><ul>' + link(7) + link(8) + '</ul></div></section></body>';
    const dom = new JSDOM(html, { runScripts: 'outside-only', url: 'https://example.test/portfolio/' });
    dom.window.eval(source);
    return dom;
}
const click = (w, el, init) => { const e = new w.MouseEvent('click', Object.assign({ bubbles: true, cancelable: true, button: 0 }, init || {})); el.dispatchEvent(e); return e; };
const key = (w, k, init) => w.document.dispatchEvent(new w.KeyboardEvent('keydown', Object.assign({ key: k, bubbles: true, cancelable: true }, init || {})));
const box = (w) => w.document.querySelector('.lightbox');
const shown = (w) => box(w) && !box(w).hidden;
const img = (w) => w.document.querySelector('.lightbox__img');
const touch = (w, el, type, x, y) => {
    const e = new w.Event(type, { bubbles: true });
    const point = [{ clientX: x, clientY: y }];
    e.touches = type === 'touchend' ? [] : point;
    e.changedTouches = point;
    el.dispatchEvent(e);
};

{
    const dom = setup(); const w = dom.window; const d = w.document;
    check('Voor een klik bestaat de lightbox nog niet (geen werk bij het laden)', box(w) === null);
    const links = d.querySelectorAll('#een a[data-lightbox]');
    const e = click(w, links[1]);
    check('Een klik op een foto opent de lightbox en voorkomt het volgen van de link', e.defaultPrevented && shown(w));
    check('De lightbox is een modale dialoog met een label uit de pagina', box(w).getAttribute('role') === 'dialog' && box(w).getAttribute('aria-modal') === 'true' && box(w).getAttribute('aria-label') === 'Grote weergave');
    check('Hij toont de aangeklikte foto met de grootste variant als bron en alle varianten als srcset (nooit een origineel)', img(w).getAttribute('src') === '/media/photos/f2-2000.webp' && img(w).getAttribute('srcset').includes('640w') && img(w).getAttribute('srcset').includes('2000w') && img(w).getAttribute('sizes') === '100vw');
    check('Beschrijving en teller staan erbij, in de taal van de pagina', d.querySelector('.lightbox__caption').textContent === 'Foto 2' && d.querySelector('.lightbox__count').textContent === 'Foto 2 van 3');
    check('Alleen de foto\'s van het zichtbare tabblad doen mee (niet die van het verborgen tabblad)', d.querySelector('.lightbox__count').textContent.endsWith('van 3'));
    check('De scroll van de pagina is geblokkeerd en de focus staat op de sluitknop', d.documentElement.classList.contains('lightbox-open') && d.activeElement === d.querySelector('.lightbox__close'));
    check('De knoppen hebben toegankelijke namen uit de pagina', d.querySelector('.lightbox__close').getAttribute('aria-label') === 'Sluiten' && d.querySelector('.lightbox__prev').getAttribute('aria-label') === 'Vorige foto' && d.querySelector('.lightbox__next').getAttribute('aria-label') === 'Volgende foto');

    click(w, d.querySelector('.lightbox__next'));
    check('Volgende toont de volgende foto', img(w).getAttribute('src') === '/media/photos/f3-2000.webp' && d.querySelector('.lightbox__count').textContent === 'Foto 3 van 3');
    click(w, d.querySelector('.lightbox__next'));
    check('Na de laatste foto loopt het rond naar de eerste', img(w).getAttribute('src') === '/media/photos/f1-2000.webp');
    click(w, d.querySelector('.lightbox__prev'));
    check('Vorige vanaf de eerste loopt rond naar de laatste', img(w).getAttribute('src') === '/media/photos/f3-2000.webp');
    key(w, 'ArrowLeft');
    check('Pijl-links toont de vorige foto', img(w).getAttribute('src') === '/media/photos/f2-2000.webp');
    key(w, 'ArrowRight'); key(w, 'ArrowRight');
    check('Pijl-rechts toont de volgende foto', img(w).getAttribute('src') === '/media/photos/f1-2000.webp');

    touch(w, box(w), 'touchstart', 300, 200); touch(w, box(w), 'touchend', 150, 210);
    check('Naar links vegen toont de volgende foto', img(w).getAttribute('src') === '/media/photos/f2-2000.webp');
    touch(w, box(w), 'touchstart', 100, 200); touch(w, box(w), 'touchend', 260, 205);
    check('Naar rechts vegen toont de vorige foto', img(w).getAttribute('src') === '/media/photos/f1-2000.webp');
    touch(w, box(w), 'touchstart', 100, 100); touch(w, box(w), 'touchend', 130, 300);
    check('Een korte of verticale beweging (scrollen) verandert niets', img(w).getAttribute('src') === '/media/photos/f1-2000.webp');

    click(w, img(w));
    check('Klikken op de afbeelding zelf sluit niet', shown(w));
    key(w, 'Tab');
    check('Tab blijft binnen de lightbox', box(w).contains(d.activeElement));
    key(w, 'Tab', { shiftKey: true });
    check('Shift+Tab blijft ook binnen de lightbox', box(w).contains(d.activeElement));

    click(w, box(w));
    check('Klikken buiten de afbeelding (op de achtergrond) sluit', !shown(w) && !d.documentElement.classList.contains('lightbox-open'));
    check('Na sluiten staat de focus weer op de foto waar het mee begon', d.activeElement === links[1]);

    click(w, links[0]);
    key(w, 'Escape');
    check('Escape sluit', !shown(w));
    click(w, links[2]);
    click(w, d.querySelector('.lightbox__close'));
    check('De sluitknop sluit', !shown(w));
    key(w, 'ArrowRight');
    check('Na sluiten reageren pijltoetsen niet meer', !shown(w));

    const ctrl = click(w, links[0], { ctrlKey: true });
    const middle = click(w, links[0], { button: 1 });
    check('Ctrl-klik en middelste muisknop volgen gewoon de link (nieuw tabblad)', !ctrl.defaultPrevented && !middle.defaultPrevented && !shown(w));

    click(w, d.querySelector('#twee a[data-lightbox]'));
    check('In een ander tabblad bladert het alleen door de foto\'s van dat tabblad', d.querySelector('.lightbox__count').textContent === 'Foto 1 van 2' && img(w).getAttribute('src') === '/media/photos/f7-2000.webp');
    key(w, 'Escape');
}
{
    const dom = setup({ count: 1 }); const w = dom.window; const d = w.document;
    click(w, d.querySelector('#een a[data-lightbox]'));
    check('Bij een enkele foto zijn vorige en volgende verborgen', d.querySelector('.lightbox__prev').hidden && d.querySelector('.lightbox__next').hidden);
    key(w, 'ArrowRight');
    check('Bij een enkele foto blijft pijltoets bladeren op dezelfde foto', img(w).getAttribute('src') === '/media/photos/f1-2000.webp');
    key(w, 'Escape');
}
{
    const dom = new JSDOM('<!DOCTYPE html><body><section data-portfolio><p>Geen foto\'s</p></section></body>', { runScripts: 'outside-only' });
    dom.window.eval(source);
    check('Zonder aanklikbare foto\'s doet het script niets (en geeft geen fout)', dom.window.document.querySelector('.lightbox') === null);
    const none = new JSDOM('<!DOCTYPE html><body><p>Andere pagina</p></body>', { runScripts: 'outside-only' });
    none.window.eval(source);
    check('Zonder portfoliopagina doet het script niets', none.window.document.querySelector('.lightbox') === null);
}
console.log('');
if (failures > 0) { console.log(failures + ' controles mislukt.'); process.exit(1); }
console.log('Alles in orde.');
