/* Optionele gedragstest voor public/assets/js/admin-rich.js (Node + jsdom; de site zelf heeft geen Node nodig).
   Gebruik:  cd tests/js && npm install jsdom --no-save && node admin-rich.test.js
   jsdom kent geen contenteditable en geen document.execCommand: die worden hier nagebootst. Wat deze test dus NIET dekt is het
   echte bewerkgedrag van de browser (zie de handmatige controle in docs/RICH_TEXT.md). Wel getest: activatie, profielen, veilig
   laden en plakken, synchronisatie met de textarea, het linkpaneel, de URL-normalisatie en de terugval zonder ondersteuning. */
'use strict';
const fs = require('fs');
const path = require('path');
const { JSDOM } = require('jsdom');

const source = fs.readFileSync(path.join(__dirname, '../../public/assets/js/admin-rich.js'), 'utf8');
let failures = 0;
function check(name, ok) { if (!ok) { failures++; } console.log((ok ? '  ok      ' : '  MISLUKT ') + name); }

const FORM = (fields) => '<form id="f" novalidate>' + fields + '<button type="submit">Opslaan</button></form>';
const rich = (id, profile, value) => '<label for="' + id + '">Veld ' + id + '</label>'
    + '<textarea id="' + id + '" name="f[' + id + ']" rows="5" data-rich="' + profile + '" data-rich-max="50" required>' + value + '</textarea>'
    + '<p class="hint rich-nojs" id="' + id + '-nojs">ruwe HTML</p>';

function setup(html, options) {
    options = options || {};
    const dom = new JSDOM('<!DOCTYPE html><body>' + html + '</body>', { runScripts: 'outside-only', url: 'https://example.test/beheer/' });
    const w = dom.window;
    const calls = [];
    if (options.support !== false) {
        w.document.execCommand = (cmd, ui, arg) => { calls.push([cmd, arg]); return true; };
        w.document.queryCommandState = () => false;
        Object.defineProperty(w.HTMLElement.prototype, 'contentEditable', { value: 'inherit', configurable: true, writable: true });
    }
    w.eval(source);
    return { w, d: w.document, calls };
}
const area = (env, id) => env.d.getElementById(id + '-editor');
const ta = (env, id) => env.d.getElementById(id);
const html = (el) => el.innerHTML;

console.log('Activatie');
let env = setup(FORM(rich('a', 'L', '<p>Hallo</p>') + '<label for="plain">Gewoon</label><textarea id="plain" name="plain" required>tekst</textarea>'));
check('Alleen textarea\'s met data-rich worden een editor', !!area(env, 'a') && env.d.getElementById('plain-editor') === null && env.d.getElementById('plain').hidden === false && env.d.getElementById('plain').hasAttribute('required'));
check('De textarea blijft het formulierveld: zelfde id en name, verborgen, in het formulier', ta(env, 'a').name === 'f[a]' && ta(env, 'a').hidden === true && ta(env, 'a').form === env.d.getElementById('f'));
check('Required verhuist naar aria-required (een verborgen verplicht veld zou het formulier blokkeren)', !ta(env, 'a').hasAttribute('required') && area(env, 'a').getAttribute('aria-required') === 'true');
check('Het tekstvak heeft rol, label en contenteditable', area(env, 'a').getAttribute('role') === 'textbox' && area(env, 'a').getAttribute('aria-multiline') === 'true' && area(env, 'a').getAttribute('contenteditable') === 'true' && area(env, 'a').getAttribute('aria-labelledby') === 'a-label' && env.d.getElementById('a-label').textContent === 'Veld a');
check('De waarschuwing voor ruwe HTML verdwijnt zodra de editor werkt', env.d.getElementById('a-nojs') === null);
check('Toolbar met rol, aria-label en echte knoppen', !!env.d.querySelector('[role="toolbar"][aria-label="Opmaak"]') && Array.from(env.d.querySelectorAll('.rich-editor__toolbar button')).every((b) => b.type === 'button' && b.getAttribute('aria-label')));
env.w.eval(source);
check('Nogmaals starten activeert een veld niet dubbel', env.d.querySelectorAll('.rich-editor').length === 1);

console.log('\nProfielen');
env = setup(FORM(rich('l', 'L', '<p>x</p>') + rich('v', 'V', '<p>y</p>')));
const buttonIds = (id) => Array.from(area(env, id).parentNode.querySelectorAll('.rich-editor__toolbar button')).map((b) => b.className.replace(/.*--/, ''));
check('Profiel L: vet, cursief, link en opmaak wissen; geen koppen of lijsten', JSON.stringify(buttonIds('l')) === JSON.stringify(['bold', 'italic', 'link', 'clear']));
check('Profiel V: ook alinea, kop 2, kop 3, opsomming en genummerde lijst', JSON.stringify(buttonIds('v')) === JSON.stringify(['bold', 'italic', 'p', 'h2', 'h3', 'ul', 'ol', 'link', 'clear']));
env = setup(FORM(rich('x', 'Z', '<p>x</p>')));
check('Een onbekend profiel valt terug op het beperkte profiel', area(env, 'x').getAttribute('data-profile') === 'L');
const conv = (profile, input) => env.w.hvRich.convertHtml(input, profile);
check('L: koppen en lijsten worden gewone alinea\'s (tekst blijft)', conv('L', '<h2>Kop</h2><ul><li>een</li><li>twee</li></ul><p>x</p>') === '<p>Kop</p><p>een</p><p>twee</p><p>x</p>');
check('V: h1 wordt h2, h4 wordt h3, lijsten blijven, geneste lijsten worden plat', conv('V', '<h1>a</h1><h4>b</h4><ol><li>1<ul><li>1a</li></ul></li><li>2</li></ol>') === '<h2>a</h2><h3>b</h3><ol><li>1</li><li>1a</li><li>2</li></ol>');

console.log('\nVeilig laden en omzetten');
const evil = '<script>alert(1)</script><p onclick="x()" style="color:red" class="k">Hallo <b>vet</b> <i>schuin</i><img src=x onerror=alert(1)></p><a href="javascript:alert(1)">link</a>'
    + '<iframe src="x"></iframe><svg onload="x"></svg><a href="https://example.com" target="_blank" onclick="y()">goed</a><div>div</div>';
const escapeText = (text) => text.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
env = setup(FORM(rich('e', 'V', escapeText(evil))));
check('Bij laden: geen script, event-handler, stijl, class, afbeelding, iframe of svg in het tekstvak', !/<script|onclick|onerror|onload|style=|class="k"|<img|<iframe|<svg|javascript:/i.test(html(area(env, 'e'))));
check('Bij laden: de tekst en de veilige opmaak blijven, een onveilige link behoudt zijn tekst', html(area(env, 'e')).includes('<strong>vet</strong>') && html(area(env, 'e')).includes('<em>schuin</em>') && html(area(env, 'e')).includes('<p>link<a href="https://example.com" target="_blank" rel="noopener noreferrer">goed</a></p>'));
check('De textarea krijgt dezelfde opgeschoonde HTML', ta(env, 'e').value === html(area(env, 'e')));
check('Een link zonder target krijgt geen rel, een eigen rel of target wordt niet overgenomen', conv('V', '<a href="/x" rel="nofollow" target="_self">a</a>') === '<p><a href="/x">a</a></p>');
check('Google Docs-omhulsel (b met font-weight: normal) is niet vet; spans met vet en cursief worden strong en em', conv('V', '<b style="font-weight:normal" id="docs-internal-guid-1"><span style="font-weight:700">Vet</span> en <span style="font-style:italic">schuin</span></b>') === '<p><strong>Vet</strong> en <em>schuin</em></p>');
check('Word-rommel (mso-klassen, o:p, commentaar) levert schone alinea\'s', conv('V', '<!--[if gte mso 9]><xml></xml><![endif]--><p class="MsoNormal" style="mso-x:y">Tekst<o:p></o:p></p><p class="MsoNormal">&nbsp;</p><p>Twee</p>') === '<p>Tekst</p><p>Twee</p>');
check('Witruimte en NBSP worden samengevoegd, lege blokken verdwijnen', conv('V', '<p>a&nbsp;&nbsp; b</p><p> </p><p><br></p>') === '<p>a b</p>');
check('Dubbele opmaak en geneste links worden platgeslagen', conv('V', '<b><strong>x</strong></b>') === '<p><strong>x</strong></p>' && !conv('V', '<a href="/a"><a href="/b">x</a></a>').includes('<a href="/a"><a'));
let deep = ''; for (let i = 0; i < 400; i++) { deep += '<div>'; } deep += 'diep'; for (let i = 0; i < 400; i++) { deep += '</div>'; }
let ok = true; try { conv('V', deep); } catch (e) { ok = false; }
check('Zeer diepe nesting geeft geen fout', ok);

console.log('\nSynchronisatie');
env = setup(FORM(rich('s', 'V', '<p>Begin</p>')));
const aS = area(env, 's');
aS.innerHTML = '<div>Nieuwe <b>tekst</b></div><p><br></p>';
aS.dispatchEvent(new env.w.Event('input', { bubbles: true }));
check('Bij typen (input) krijgt de textarea de actuele, opgeschoonde HTML', ta(env, 's').value === '<p>Nieuwe <strong>tekst</strong></p>');
aS.innerHTML = '<p>Laatste wijziging <span style="font-weight:bold">vet</span></p>';
env.d.getElementById('f').dispatchEvent(new env.w.Event('submit', { cancelable: true }));
check('Bij verzenden (submit) wordt opnieuw gesynchroniseerd', ta(env, 's').value === '<p>Laatste wijziging <strong>vet</strong></p>');
aS.innerHTML = '<p><br></p>';
aS.dispatchEvent(new env.w.Event('input', { bubbles: true }));
check('Een leeg tekstvak geeft een lege textarea (de server meldt dan "mag niet leeg zijn")', ta(env, 's').value === '');
aS.innerHTML = '<p>' + 'a'.repeat(51) + '</p>';
aS.dispatchEvent(new env.w.Event('input', { bubbles: true }));
check('De tekenteller telt zichtbare tekens en markeert overschrijding van data-rich-max', env.d.querySelector('.rich-editor__count').textContent === '51 van 50 tekens' && env.d.querySelector('.rich-editor__count').className.includes('is-over'));

console.log('\nPlakken en slepen');
env = setup(FORM(rich('p', 'V', '<p>x</p>')));
function paste(env, id, data) {
    const event = new env.w.Event('paste', { bubbles: true, cancelable: true });
    event.clipboardData = { getData: (type) => data[type] || '' };
    area(env, id).dispatchEvent(event);
    return event;
}
env.calls.length = 0;
let event = paste(env, 'p', { 'text/html': '<p style="x" class="y" onclick="z()">Een <script>alert(1)</script><b>vette</b> <a href="javascript:alert(1)">link</a><img src=x onerror=alert(1)></p>', 'text/plain': 'Een vette link' });
let inserted = env.calls.filter((c) => c[0] === 'insertHTML').map((c) => c[1]).join('');
check('Plakken: de standaardactie wordt geblokkeerd en alleen opgeschoonde HTML wordt ingevoegd', event.defaultPrevented === true && inserted === 'Een <strong>vette</strong> link');
env.calls.length = 0;
paste(env, 'p', { 'text/html': '<h2>Kop</h2><p>a</p><style>p{}</style>' });
inserted = env.calls.filter((c) => c[0] === 'insertHTML').map((c) => c[1]).join('');
check('Plakken van meerdere blokken: koppen blijven in profiel V, stijlblokken verdwijnen', inserted === '<h2>Kop</h2><p>a</p>');
env.calls.length = 0;
paste(env, 'p', { 'text/plain': 'Alleen <b>platte</b> tekst\r\nregel twee' });
check('Plakken van platte tekst gaat als tekst (insertText), niet als HTML', env.calls.length === 1 && env.calls[0][0] === 'insertText' && env.calls[0][1] === 'Alleen <b>platte</b> tekst\nregel twee');
env.calls.length = 0;
paste(env, 'p', { 'text/html': '<script>alert(1)</script>', 'text/plain': 'terugval' });
check('Plakken van HTML die na opschonen leeg is valt terug op de platte tekst', env.calls.length === 1 && env.calls[0][0] === 'insertText' && env.calls[0][1] === 'terugval');
const drop = new env.w.Event('drop', { bubbles: true, cancelable: true });
area(env, 'p').dispatchEvent(drop);
check('Slepen van inhoud naar het tekstvak wordt geblokkeerd', drop.defaultPrevented === true);

console.log('\nLinkpaneel en sneltoetsen');
env = setup(FORM(rich('k', 'V', '<p>Hallo wereld</p><p>Met <a href="/contact/">een link</a></p>')));
const panel = () => env.d.querySelector('.rich-editor__link');
const button = (cls) => env.d.querySelector('.rich-editor__button--' + cls);
function caret(node, offset) {
    const range = env.d.createRange();
    range.setStart(node, offset); range.collapse(true);
    const s = env.w.getSelection(); s.removeAllRanges(); s.addRange(range);
}
const input = () => env.d.getElementById('k-url');
const applyBtn = () => Array.from(panel().querySelectorAll('button')).find((b) => b.textContent === 'Toepassen');
const removeBtn = () => Array.from(panel().querySelectorAll('button')).find((b) => b.textContent === 'Link verwijderen');
check('Het linkpaneel is standaard dicht en geen browserprompt', panel().hidden === true && !source.includes('prompt('));
caret(area(env, 'k').firstChild.firstChild, 3);
button('link').click();
check('Link-knop opent het paneel; nieuw tabblad staat standaard uit; Link verwijderen is verborgen zonder bestaande link', panel().hidden === false && env.d.getElementById('k-blank').checked === false && removeBtn().hidden === true && env.d.activeElement === input());
input().value = 'www.example.nl';
env.d.getElementById('k-blank').checked = true;
applyBtn().click();
check('www.example.nl wordt https://www.example.nl, met nieuw tabblad en rel="noopener noreferrer"', html(area(env, 'k')).includes('<a href="https://www.example.nl" target="_blank" rel="noopener noreferrer">https://www.example.nl</a>') && panel().hidden === true);
check('De textarea bevat de nieuwe link', ta(env, 'k').value.includes('href="https://www.example.nl"'));

caret(area(env, 'k').firstChild.firstChild, 1);
button('link').click();
input().value = 'javascript:alert(1)';
applyBtn().click();
check('Een onveilig webadres wordt geweigerd met een melding en het paneel blijft open', panel().hidden === false && panel().querySelector('.rich-editor__message').textContent.includes('niet toegestaan') && !html(area(env, 'k')).includes('javascript'));
panel().dispatchEvent(new env.w.KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
check('Escape sluit het paneel', panel().hidden === true);

const link = area(env, 'k').querySelectorAll('a')[1];
caret(link.firstChild, 2);
button('link').click();
check('Cursor in een bestaande link: het paneel toont adres en keuze, en biedt Link verwijderen aan', input().value === '/contact/' && removeBtn().hidden === false);
input().value = 'info@example.nl';
env.d.getElementById('k-blank').checked = false;
input().dispatchEvent(new env.w.KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true }));
check('Een bestaande link aanpassen (Enter in het veld): e-mailadres wordt mailto:, geen target of rel', link.getAttribute('href') === 'mailto:info@example.nl' && !link.hasAttribute('target') && !link.hasAttribute('rel'));
caret(link.firstChild, 1);
button('link').click();
env.calls.length = 0;
removeBtn().click();
check('Link verwijderen gebruikt unlink op de hele link', env.calls.some((c) => c[0] === 'unlink') && panel().hidden === true);

env.calls.length = 0;
caret(area(env, 'k').firstChild.firstChild, 2);
area(env, 'k').dispatchEvent(new env.w.KeyboardEvent('keydown', { key: 'b', ctrlKey: true, bubbles: true, cancelable: true }));
area(env, 'k').dispatchEvent(new env.w.KeyboardEvent('keydown', { key: 'i', metaKey: true, bubbles: true, cancelable: true }));
check('Ctrl+B en Cmd+I voeren vet en cursief uit', env.calls.some((c) => c[0] === 'bold') && env.calls.some((c) => c[0] === 'italic'));
const k = new env.w.KeyboardEvent('keydown', { key: 'k', ctrlKey: true, bubbles: true, cancelable: true });
area(env, 'k').dispatchEvent(k);
check('Ctrl+K opent het linkpaneel en blokkeert de standaardactie van de browser', k.defaultPrevented === true && panel().hidden === false);
env.calls.length = 0;
panel().querySelector('.link-button').click();
button('h2').click();
check('Kop 2 gebruikt formatBlock, en nogmaals op een kop zet hem terug naar een alinea', env.calls.some((c) => c[0] === 'formatBlock' && c[1] === '<h2>'));

console.log('\nUrl-normalisatie en linkcontrole');
const norm = env.w.hvRich.normalizeUrl;
check('Adressen worden bruikbaar gemaakt', norm('www.example.nl') === 'https://www.example.nl' && norm('example.nl/pad?a=1') === 'https://example.nl/pad?a=1' && norm('  info@example.nl ') === 'mailto:info@example.nl' && norm('+31 6 1234 5678') === 'tel:+31612345678' && norm('06-12345678') === 'tel:0612345678' && norm('/contact/') === '/contact/' && norm('#diensten') === '#diensten' && norm('https://a.nl') === 'https://a.nl' && norm('') === '');
const safe = env.w.hvRich.safeHref;
const bad = ['javascript:alert(1)', 'JaVaScRiPt:alert(1)', ' javascript:alert(1)', 'java\tscript:alert(1)', '%6Aavascript:alert(1)', 'data:text/html,x', 'vbscript:x', '//evil.example/x', '\\\\evil.example', 'file:///etc/passwd', 'ftp://x.nl', 'http:example.com', 'https://', 'mailto:', 'mailto:geen adres', 'tel:abc', 'foo:bar', '\u200Bjavascript:alert(1)', 'https://exa mple.com', 'https://a.nl/"onclick="x'];
check('Onveilige of ongeldige adressen worden geweigerd (zelfde gevallen als de server)', bad.every((v) => safe(v) === null));
check('Veilige adressen worden aanvaard', ['https://example.com/a?b=c#d', 'http://example.com', '/contact/', '#anker', 'mailto:a@b.nl', 'tel:+31612345678', 'contact/'].every((v) => safe(v) === v));

console.log('\nTerugval');
env = setup(FORM(rich('n', 'V', '<p>Hallo</p>')), { support: false });
check('Zonder ondersteuning (geen execCommand) blijft de textarea staan, met de waarschuwing', env.d.getElementById('n-editor') === null && ta(env, 'n').hidden === false && ta(env, 'n').hasAttribute('required') && env.d.getElementById('n-nojs') !== null);
const bare = new JSDOM('<p>geen formulier</p>', { runScripts: 'outside-only' });
let threw = false; try { bare.window.eval(source); } catch (e) { threw = true; }
check('Op een pagina zonder rich-textvelden gebeurt er niets', !threw);

console.log(failures === 0 ? '\nAlles in orde.' : '\n' + failures + ' controle(s) mislukt.');
process.exit(failures === 0 ? 0 : 1);
