/* Optionele gedragstest voor public/assets/js/admin-media.js (Node + jsdom; de site zelf heeft geen Node nodig).
   Gebruik:  cd tests/js && npm install jsdom --no-save && node admin-media.test.js */
'use strict';
const fs = require('fs');
const path = require('path');
const { JSDOM } = require('jsdom');

const source = fs.readFileSync(path.join(__dirname, '../../public/assets/js/admin-media.js'), 'utf8');
let failures = 0;
function check(name, ok) { if (!ok) { failures++; } console.log((ok ? '  ok      ' : '  MISLUKT ') + name); }
const wait = (ms) => new Promise((r) => setTimeout(r, ms));

function page(search) {
    return '<form method="get" action="/beheer/media/" data-live-search>'
        + '<input id="zoek" name="zoek" type="search" value="' + search + '">'
        + '<select name="categorie"><option value="">Alle</option><option value="3" selected>Drie</option></select>'
        + '<select name="status"><option value="actief">Actief</option><option value="alle" selected>Alle</option></select>'
        + '<button type="submit">Filteren</button></form>'
        + '<div data-media-results><p>oud</p></div>';
}

function setup(responder) {
    const dom = new JSDOM(page(''), { runScripts: 'outside-only', url: 'https://example.test/beheer/media/?pagina=3&categorie=3&status=alle' });
    const w = dom.window;
    const calls = [];
    w.fetch = (url, opts) => {
        calls.push(url);
        return Promise.resolve(responder(url, opts));
    };
    w.eval(source);
    return { w, calls, input: w.document.getElementById('zoek'), results: w.document.querySelector('[data-media-results]') };
}
const ok = (html) => ({ ok: true, redirected: false, text: () => Promise.resolve('<div data-media-results>' + html + '</div>') });
function type(env, value) { env.input.value = value; env.input.dispatchEvent(new env.w.Event('input', { bubbles: true })); }

(async () => {
    console.log('Live zoeken (jsdom)');
    let env = setup(() => ok('<p>nieuw</p>'));
    type(env, 'z'); await wait(100); type(env, 'zal'); await wait(100); type(env, 'zalm');
    await wait(150);
    check('Binnen 300 ms na de laatste toets is er nog geen verzoek', env.calls.length === 0);
    await wait(250);
    check('Na de pauze precies een verzoek voor de hele reeks toetsaanslagen', env.calls.length === 1);
    check('Het verzoek bewaart categorie en status en heeft nooit een pagina (dus pagina 1)', env.calls[0] === '/beheer/media/?zoek=zalm&categorie=3&status=alle');
    await wait(20);
    check('Het resultatengebied is vervangen', env.results.textContent === 'nieuw' && !env.results.hasAttribute('aria-busy'));
    check('De adresbalk is bijgewerkt zonder paginanummer', env.w.location.search === '?zoek=zalm&categorie=3&status=alle');

    type(env, '  zalm  '); await wait(400);
    check('Dezelfde zoekopdracht (alleen spaties erbij) geeft geen nieuw verzoek', env.calls.length === 1);
    type(env, 'za\u0001lm'); await wait(400);
    check('Stuurtekens worden zoals op de server genegeerd (geen nieuw verzoek)', env.calls.length === 1 || env.calls[1] === '/beheer/media/?zoek=za+lm&categorie=3&status=alle');

    env = setup(() => ok('x'));
    type(env, 'abc');
    env.w.document.querySelector('form').dispatchEvent(new env.w.Event('submit', { cancelable: true }));
    await wait(450);
    check('Een submit (Enter of Filteren) annuleert het wachtende live verzoek', env.calls.length === 0);

    env = setup(() => ({ ok: true, redirected: true, text: () => Promise.resolve('<div data-media-results>NIEUW</div>') }));
    type(env, 'abc'); await wait(450);
    check('Bij een doorverwijzing (bijvoorbeeld uitgelogd) worden de resultaten niet vervangen', env.results.textContent === 'oud');

    env = setup((url) => ok(url.includes('zoek=eerste') ? '<p>EERSTE</p>' : '<p>TWEEDE</p>'));
    type(env, 'eerste'); await wait(320);
    type(env, 'tweede'); await wait(380);
    check('Het laatste antwoord wint (geen verouderde resultaten)', env.results.textContent === 'TWEEDE');

    const bare = new JSDOM('<p>geen formulier</p>', { runScripts: 'outside-only' });
    let threw = false;
    try { bare.window.eval(source); } catch (e) { threw = true; }
    check('Op een pagina zonder zoekformulier gebeurt er niets', !threw);

    console.log(failures === 0 ? '\nAlles in orde.' : '\n' + failures + ' controle(s) mislukt.');
    process.exit(failures === 0 ? 0 : 1);
})();
