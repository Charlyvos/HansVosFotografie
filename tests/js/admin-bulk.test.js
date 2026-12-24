/* Selecteren in het mediaoverzicht (public/assets/js/admin-media.js). Draaien: node tests/js/admin-bulk.test.js (jsdom). */
'use strict';
const fs = require('fs');
const path = require('path');
const { JSDOM } = require('jsdom');

let failed = 0;
function check(name, ok) { if (!ok) { failed++; console.log('  MISLUKT: ' + name); } }

const card = (id) => `<li class="media-card"><label data-bulk-item hidden><input type="checkbox" form="bulk-form" name="foto[]" value="${id}"></label></li>`;
const dom = new JSDOM(`<div data-bulk-tools hidden><button type="button" data-bulk-all></button></div>
<div data-media-results><ul>${[1, 2, 3].map(card).join('')}</ul></div>
<form id="bulk-form" data-bulk-bar hidden><input type="hidden" name="bevestigd" value="0"><input type="hidden" name="terug" value="">
<strong data-bulk-count></strong><button type="button" data-bulk-clear></button>
<select name="doelcategorie"><option value="">Kies</option><option value="2">Luchtfotografie</option></select>
<button type="button" data-bulk-assign></button>
<div data-bulk-confirm hidden><span data-bulk-question></span><button type="submit"></button><button type="button" data-bulk-cancel></button></div></form>`,
    { url: 'https://example.test/beheer/media/?zoek=a', runScripts: 'outside-only' });
const { window } = dom;
window.eval(fs.readFileSync(path.join(__dirname, '../../public/assets/js/admin-media.js'), 'utf8'));
const doc = window.document;
const q = (s) => doc.querySelector(s);
const boxes = () => Array.from(doc.querySelectorAll('input[name="foto[]"]'));
const submit = () => { const e = new window.Event('submit', { cancelable: true }); q('form').dispatchEvent(e); return !e.defaultPrevented; };
const count = () => q('[data-bulk-count]').textContent;

check('Vakjes en knop worden zichtbaar, balk nog niet', !q('[data-bulk-tools]').hidden && !q('[data-bulk-item]').hidden && q('form').hidden);
boxes()[0].click();
check('Een selectie toont de balk en teller', !q('form').hidden && count() === '1 foto geselecteerd');
q('[data-bulk-all]').click();
check('Alles op de pagina selecteren', boxes().every((b) => b.checked) && count() === "3 foto's geselecteerd");
q('[data-bulk-clear]').click();
check('Selectie wissen', boxes().every((b) => !b.checked) && q('form').hidden);
q('[data-bulk-all]').click();
q('[data-bulk-assign]').click();
check('Zonder categorie geen bevestiging', q('[data-bulk-confirm]').hidden && !submit());
q('select').value = '2';
check('Enter verstuurt niet zonder bevestiging', !submit() && !q('[data-bulk-confirm]').hidden);
check('Bevestiging noemt aantal en categorie', q('[data-bulk-question]').textContent.startsWith("3 foto's toevoegen aan de categorie \u201cLuchtfotografie\u201d?"));
boxes()[0].click();
check('Andere selectie vraagt opnieuw om bevestiging', q('[data-bulk-confirm]').hidden && q('input[name="bevestigd"]').value === '0');
q('[data-bulk-assign]').click();
q('[data-bulk-cancel]').click();
check('Annuleren', q('[data-bulk-confirm]').hidden && !submit());
check('Na bevestigen wordt verstuurd, met de filters', submit() && q('input[name="terug"]').value === '?zoek=a');

// Nieuwe zoekresultaten: alleen wat nog zichtbaar is blijft geselecteerd (foto 2 en 3 waren gekozen).
q('[data-media-results]').innerHTML = `<ul>${[3, 4].map(card).join('')}</ul>`;
doc.dispatchEvent(new window.CustomEvent('media:results'));
check('Selectie volgt de zichtbare resultaten', count() === '1 foto geselecteerd' && boxes()[0].checked && !boxes()[1].checked && !q('[data-bulk-item]').hidden);

console.log(failed === 0 ? 'Alles in orde.' : failed + ' MISLUKT.');
process.exit(failed === 0 ? 0 : 1);
