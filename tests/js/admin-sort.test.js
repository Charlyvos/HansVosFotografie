/* Volgorde in het beheer: pijlen en slepen werken het verborgen veld bij. Draaien: node tests/js/admin-sort.test.js (jsdom). */
'use strict';
const fs = require('fs');
const path = require('path');
const { JSDOM } = require('jsdom');

let failed = 0;
function check(name, ok) { if (!ok) { failed++; console.log('  MISLUKT: ' + name); } }

const item = (id) => `<li data-sort-item data-id="${id}"><button type="submit" name="omhoog" value="${id}" data-move="-1">up</button><button type="submit" name="omlaag" value="${id}" data-move="1">down</button></li>`;
const dom = new JSDOM(`<form data-sort-form><input type="hidden" name="volgorde" value="1,2,3"><ol data-sort-list>${[1, 2, 3].map(item).join('')}</ol></form>`, { runScripts: 'outside-only' });
const { window } = dom;
window.eval(fs.readFileSync(path.join(__dirname, '../../public/assets/js/admin-sort.js'), 'utf8'));
const doc = window.document;
const value = () => doc.querySelector('input').value;
const click = (id, move) => doc.querySelector(`[data-id="${id}"] [data-move="${move}"]`).click();

click(3, -1); check('Omhoog', value() === '1,3,2');
click(1, 1); check('Omlaag', value() === '3,1,2');
click(3, -1); check('Bovenaan blijft bovenaan', value() === '3,1,2');
const fire = (id, type) => doc.querySelector(`[data-id="${id}"]`).dispatchEvent(new window.Event(type, { bubbles: true, cancelable: true }));
fire(2, 'dragstart'); fire(3, 'dragover'); fire(2, 'dragend');
check('Slepen', value() === '2,3,1');

console.log(failed === 0 ? 'Alles in orde.' : failed + ' MISLUKT.');
process.exit(failed === 0 ? 0 : 1);
