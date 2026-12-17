/* Hans Vos Fotografie - beheer: foto's uploaden.
   De originelen blijven op de computer. Per foto maakt de browser de webformaten (640, 1280 en 2000 px breed, zonder
   metadata) en stuurt alleen die, een foto per verzoek. Kan de browser geen WebP maken (Safari), dan gaan JPEG- of
   PNG-versies mee en zet de server ze om naar WebP. */
(function () {
    'use strict';

    var WIDTHS = [640, 1280, 2000];
    var TYPES = /\.(jpe?g|png|webp)$/i;

    var panel = document.querySelector('[data-upload]');
    var input = panel && panel.querySelector('[data-upload-input]');
    if (!input || !window.createImageBitmap || !window.FormData) { return; }

    var category = panel.querySelector('[data-upload-category]');
    var drop = panel.querySelector('[data-upload-drop]');
    var list = panel.querySelector('[data-upload-list]');
    var bar = panel.querySelector('[data-upload-progress]');
    var status = panel.querySelector('[data-upload-status]');
    var start = panel.querySelector('[data-upload-start]');
    var csrf = panel.querySelector('input[type="hidden"]');
    var maxFile = Number(panel.getAttribute('data-max-file'));
    var maxPost = Number(panel.getAttribute('data-max-post'));
    var maxOriginal = Number(panel.getAttribute('data-max-original'));
    var queue = [];
    var busy = false;

    function mark(item, text, kind) {
        item.state.textContent = text;
        item.state.className = kind ? 'is-' + kind : '';
    }

    function refreshButton() {
        start.disabled = busy || category.value === '' || !queue.some(function (item) { return item.todo; });
    }

    function choose(files) {
        if (busy) { return; }
        list.textContent = '';
        status.textContent = '';
        bar.hidden = true;
        queue = Array.prototype.map.call(files, function (file) {
            var row = document.createElement('li');
            var name = document.createElement('span');
            var state = document.createElement('span');
            name.textContent = file.name;
            row.appendChild(name);
            row.appendChild(state);
            list.appendChild(row);
            var item = { file: file, state: state, todo: true };
            if (!TYPES.test(file.name)) {
                item.todo = false;
                mark(item, 'Niet ondersteund (alleen JPEG, PNG, WebP)', 'error');
            } else if (file.size === 0 || file.size > maxOriginal) {
                item.todo = false;
                mark(item, file.size === 0 ? 'Leeg bestand' : 'Te groot (meer dan 80 MB)', 'error');
            } else {
                mark(item, 'Klaar om te uploaden');
            }
            return item;
        });
        refreshButton();
    }

    // Oriëntatie en opnamejaar uit de EXIF van een JPEG. De metadata zelf wordt niet verstuurd.
    function readExif(buffer) {
        var out = { orientation: 1, year: '' };
        try {
            var view = new DataView(buffer);
            var offset = 2;
            if (view.getUint16(0) !== 0xFFD8) { return out; }
            while (offset + 10 < view.byteLength) {
                var marker = view.getUint16(offset);
                if (marker === 0xFFE1 && view.getUint32(offset + 4) === 0x45786966) {
                    var tiff = offset + 10;
                    var little = view.getUint16(tiff) === 0x4949;
                    var u16 = function (at) { return view.getUint16(at, little); };
                    var u32 = function (at) { return view.getUint32(at, little); };
                    var walk = function (ifd) {
                        var count = u16(ifd);
                        for (var i = 0; i < count; i++) {
                            var entry = ifd + 2 + i * 12;
                            var tag = u16(entry);
                            if (tag === 0x0112) { out.orientation = u16(entry + 8); }
                            if (tag === 0x8769) { walk(tiff + u32(entry + 8)); }
                            if (tag === 0x9003) {
                                var at = tiff + u32(entry + 8);
                                var year = '';
                                for (var n = 0; n < 4; n++) { year += String.fromCharCode(view.getUint8(at + n)); }
                                out.year = year;
                            }
                        }
                    };
                    walk(tiff + u32(tiff + 4));
                    return out;
                }
                if ((marker & 0xFF00) !== 0xFF00) { break; }
                offset += 2 + view.getUint16(offset + 2);
            }
        } catch (error) { /* beschadigde EXIF: standaardwaarden */ }
        return out;
    }

    function sha256(buffer) {
        if (!window.crypto || !window.crypto.subtle) { return Promise.resolve(''); }
        return window.crypto.subtle.digest('SHA-256', buffer).then(function (digest) {
            return Array.prototype.map.call(new Uint8Array(digest), function (byte) {
                return ('0' + byte.toString(16)).slice(-2);
            }).join('');
        });
    }

    function canvas(width, height, source) {
        var element = document.createElement('canvas');
        element.width = width;
        element.height = height;
        var context = element.getContext('2d');
        context.imageSmoothingEnabled = true;
        context.imageSmoothingQuality = 'high';
        context.drawImage(source, 0, 0, width, height);
        return element;
    }

    // In stappen halveren geeft een scherper resultaat dan in een keer sterk verkleinen.
    function scale(source, width, height) {
        var current = source;
        while (current.width / 2 >= width) {
            current = canvas(Math.round(current.width / 2), Math.round(current.height / 2), current);
        }
        return canvas(width, height, current);
    }

    function encode(element, type, quality) {
        return new Promise(function (resolve, reject) {
            element.toBlob(function (blob) {
                if (blob) { resolve(blob); } else { reject(new Error('De browser kan deze foto niet verwerken (te weinig geheugen?).')); }
            }, type, quality);
        });
    }

    function webVersion(element, original) {
        return encode(element, 'image/webp', 0.82).then(function (blob) {
            if (blob.type === 'image/webp') { return blob; }
            return /\.jpe?g$/i.test(original) ? encode(element, 'image/jpeg', 0.92) : encode(element, 'image/png');
        });
    }

    function prepare(file) {
        var data = new FormData();
        return file.arrayBuffer().then(function (buffer) {
            var exif = readExif(buffer);
            return Promise.all([
                sha256(buffer),
                createImageBitmap(file, { imageOrientation: 'from-image' }).catch(function () {
                    throw new Error('Geen geldige afbeelding of beschadigd bestand.');
                })
            ]).then(function (results) {
                var bitmap = results[1];
                var turned = exif.orientation >= 5 && exif.orientation <= 8;
                data.append(csrf.name, csrf.value);
                data.append('category', category.value);
                data.append('name', file.name);
                data.append('bytes', String(file.size));
                data.append('sha256', results[0]);
                data.append('year', exif.year);
                data.append('width', String(turned ? bitmap.height : bitmap.width));
                data.append('height', String(turned ? bitmap.width : bitmap.height));

                var largest = Math.min(WIDTHS[WIDTHS.length - 1], bitmap.width);
                var master = scale(bitmap, largest, Math.max(1, Math.round(bitmap.height * largest / bitmap.width)));
                bitmap.close();

                var targets = WIDTHS.map(function (w) { return Math.min(w, largest); })
                    .filter(function (w, i, all) { return all.indexOf(w) === i; });
                var total = 0;
                return targets.reduce(function (chain, target) {
                    return chain.then(function () {
                        var element = target === largest ? master : scale(master, target, Math.max(1, Math.round(master.height * target / largest)));
                        return webVersion(element, file.name).then(function (blob) {
                            total += blob.size;
                            if (blob.size > maxFile || (maxPost > 0 && total > maxPost - 16384)) {
                                throw new Error('De webversie is groter dan de server toestaat.');
                            }
                            data.append('variant[' + target + ']', blob, target + '.img');
                        });
                    });
                }, Promise.resolve()).then(function () { return data; });
            });
        });
    }

    function send(data, progress) {
        return new Promise(function (resolve, reject) {
            var request = new XMLHttpRequest();
            request.open('POST', '/beheer/media/upload/');
            request.upload.addEventListener('progress', function (event) {
                if (event.lengthComputable) { progress(event.loaded / event.total); }
            });
            request.addEventListener('load', function () {
                var reply = null;
                try { reply = JSON.parse(request.responseText); } catch (error) { reply = null; }
                if (reply && reply.ok) { resolve(reply); return; }
                var failure = new Error(reply && reply.error ? reply.error : 'De server gaf een onverwacht antwoord (' + request.status + ').');
                failure.stop = request.status === 401 || request.status === 403;
                reject(failure);
            });
            request.addEventListener('error', function () { reject(new Error('Geen verbinding met de server.')); });
            request.send(data);
        });
    }

    function run() {
        var todo = queue.filter(function (item) { return item.todo; });
        if (busy || category.value === '' || todo.length === 0) { return; }
        busy = true;
        refreshButton();
        input.disabled = true;
        category.disabled = true;
        bar.hidden = false;
        bar.value = 0;
        var added = 0;
        var duplicates = 0;
        var failed = 0;
        var stopped = false;
        var chosen = category.value;

        todo.reduce(function (chain, item, index) {
            return chain.then(function () {
                if (stopped) { return null; }
                status.textContent = 'Foto ' + (index + 1) + ' van ' + todo.length + '…';
                mark(item, 'Verwerken…');
                category.disabled = false;
                category.value = chosen;
                category.disabled = true;
                return prepare(item.file).then(function (data) {
                    mark(item, 'Uploaden…');
                    return send(data, function (part) {
                        bar.value = (index + part) / todo.length;
                        mark(item, 'Uploaden ' + Math.round(part * 100) + '%');
                    });
                }).then(function (reply) {
                    item.todo = false;
                    if (reply.status === 'duplicate') {
                        duplicates++;
                        mark(item, 'Stond al in de bibliotheek (niet gewijzigd)');
                    } else {
                        added++;
                        mark(item, 'Toegevoegd', 'ok');
                    }
                }).catch(function (error) {
                    failed++;
                    stopped = Boolean(error.stop);
                    mark(item, error.message, 'error');
                }).then(function () {
                    bar.value = (index + 1) / todo.length;
                });
            });
        }, Promise.resolve()).then(function () {
            busy = false;
            input.disabled = false;
            category.disabled = false;
            status.textContent = 'Klaar: ' + added + ' toegevoegd, ' + duplicates + ' al aanwezig, ' + failed + ' mislukt.'
                + (failed > 0 ? ' Klik op Uploaden om de mislukte foto\'s opnieuw te proberen.' : '');
            refreshButton();
            if (added > 0) { document.dispatchEvent(new CustomEvent('media:refresh')); }
        });
    }

    input.addEventListener('change', function () { choose(input.files); });
    category.addEventListener('change', refreshButton);
    start.addEventListener('click', run);
    ['dragenter', 'dragover'].forEach(function (name) {
        drop.addEventListener(name, function (event) {
            event.preventDefault();
            drop.classList.add('is-over');
        });
    });
    drop.addEventListener('dragleave', function () { drop.classList.remove('is-over'); });
    drop.addEventListener('drop', function (event) {
        event.preventDefault();
        drop.classList.remove('is-over');
        if (event.dataTransfer) { choose(event.dataTransfer.files); }
    });
    // Naast het vak loslaten mag de foto niet in het venster openen.
    ['dragover', 'drop'].forEach(function (name) {
        window.addEventListener(name, function (event) { event.preventDefault(); });
    });
    window.addEventListener('beforeunload', function (event) {
        if (busy) {
            event.preventDefault();
            event.returnValue = '';
        }
    });
}());
