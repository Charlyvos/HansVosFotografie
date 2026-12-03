<?php
$root = dirname(__DIR__);
$photoRoot = $root . '/photos-clean';
$trashRoot = $root . '/photos-deleted';
$dataFile = __DIR__ . '/data/categories.json';

$categories = [
    'architectuur' => 'Architectuur',
    'mensen' => 'Mensen aan het werk',
    'luchtfotografie' => 'Luchtfotografie',
    'vrijwerk' => 'Vrij werk',
    'websitebeelden' => 'Websitebeelden'
];

function scanPhotos($folder, $prefix) {
    $result = [];
    if (!is_dir($folder)) return $result;

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS)
    );

    foreach ($iterator as $file) {
        if (!$file->isFile()) continue;

        $ext = strtolower($file->getExtension());
        if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'])) continue;

        $path = $file->getPathname();
        $relative = str_replace('\\', '/', substr($path, strlen($folder) + 1));
        $info = @getimagesize($path);
        if (!$info) continue;

        $url = '/' . $prefix . '/' . implode(
            '/',
            array_map('rawurlencode', explode('/', $relative))
        );

        $result[] = [
            'id' => $relative,
            'name' => basename($relative),
            'url' => $url,
            'width' => $info[0],
            'height' => $info[1],
            'hash' => hash_file('sha256', $path)
        ];
    }

    usort($result, fn($a, $b) => strnatcasecmp($a['name'], $b['name']));
    return $result;
}

function safePath($base, $relative) {
    if (!$relative || str_contains($relative, "\0")) return false;

    $parts = explode('/', str_replace('\\', '/', $relative));
    if (in_array('..', $parts, true) || in_array('.', $parts, true)) return false;

    return $base . '/' . implode('/', $parts);
}

$saved = file_exists($dataFile)
    ? json_decode(file_get_contents($dataFile), true) ?? []
    : [];

$photos = scanPhotos($photoRoot, 'photos-clean');
$trash = scanPhotos($trashRoot, 'photos-deleted');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');

    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    $action = $input['action'] ?? '';

    if ($action === 'save') {
        $updated = $saved;

        foreach (($input['selections'] ?? []) as $id => $selected) {
            $selected = array_values(array_intersect(
                (array)$selected,
                array_keys($categories)
            ));
            $updated[$id] = $selected;
        }

        $temp = $dataFile . '.tmp';
        file_put_contents($temp, json_encode($updated, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);
        rename($temp, $dataFile);
        $saved = $updated;

        echo json_encode(['success' => true]);
        exit;
    }

    if ($action === 'delete' || $action === 'restore') {
        $id = $input['id'] ?? '';
        $sourceRoot = $action === 'delete' ? $photoRoot : $trashRoot;
        $targetRoot = $action === 'delete' ? $trashRoot : $photoRoot;

        $source = safePath($sourceRoot, $id);
        $target = safePath($targetRoot, $id);

        if (!$source || !$target || !is_file($source)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Bestand niet gevonden']);
            exit;
        }

        $realSource = realpath($source);
        $realBase = realpath($sourceRoot);

        if (!$realSource || !$realBase || !str_starts_with($realSource, $realBase . DIRECTORY_SEPARATOR)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Ongeldig bestandspad']);
            exit;
        }

        if (!is_dir(dirname($target))) {
            mkdir(dirname($target), 0755, true);
        }

        if (file_exists($target) || !rename($source, $target)) {
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => 'Verplaatsen is mislukt']);
            exit;
        }

        echo json_encode(['success' => true]);
        exit;
    }

    http_response_code(400);
    echo json_encode(['success' => false]);
    exit;
}

if (isset($_GET['export'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="hansvos-portfolio-indeling.csv"');

    $out = fopen('php://output', 'w');
    fputs($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Bestandsnaam', 'Pad', 'Breedte', 'Hoogte', 'Portfolio-categorieën', 'Websitebeelden'], ';');

    foreach ($photos as $photo) {
        $selected = $saved[$photo['id']] ?? [];
        $portfolio = array_intersect($selected, ['architectuur', 'mensen', 'luchtfotografie', 'vrijwerk']);

        $labels = array_map(fn($key) => $categories[$key], $portfolio);

        fputcsv($out, [
            $photo['name'],
            $photo['id'],
            $photo['width'],
            $photo['height'],
            implode(', ', $labels),
            in_array('websitebeelden', $selected) ? 'Ja' : 'Nee'
        ], ';');
    }

    fclose($out);
    exit;
}

$hashCounts = [];
foreach ($photos as $photo) {
    $hashCounts[$photo['hash']] = ($hashCounts[$photo['hash']] ?? 0) + 1;
}

$duplicateHashes = array_keys(array_filter($hashCounts, fn($count) => $count > 1));

$initial = [];
foreach ($photos as $photo) {
    $initial[$photo['id']] = $saved[$photo['id']] ?? [];
}
?>
<!DOCTYPE html>
<html lang="nl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Hans Vos — Fotocatalogus</title>
<style>
* { box-sizing:border-box }
body { margin:0;background:#f3f2ef;color:#242424;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif }
header { background:#202020;color:white;padding:28px 4% }
header h1 { margin:0 0 7px;font-size:25px;font-weight:500 }
header p { margin:0;color:#aaa;font-size:14px }
main { padding:25px 4% }
.toolbar { display:flex;gap:10px;flex-wrap:wrap;align-items:center;margin-bottom:18px }
input[type=search] { flex:1;min-width:200px;padding:12px;border:1px solid #ccc;background:white;font-size:14px }
button,.filter { border:0;background:#252525;color:white;padding:11px 15px;cursor:pointer;font-size:13px }
button:hover,.filter:hover { background:#555 }
.filter.active { background:#777 }
.stats { color:#666;font-size:13px;margin:12px 0 20px }
.grid { display:grid;grid-template-columns:repeat(auto-fill,minmax(230px,1fr));gap:17px }
.card { background:white;border:1px solid #e1dfdb;min-width:0 }
.card img { display:block;width:100%;height:175px;object-fit:cover;background:#ddd }
.info { padding:12px }
.filename { font-size:12px;line-height:1.4;overflow-wrap:anywhere;min-height:34px }
.dimensions { color:#888;font-size:11px;margin:7px 0 12px }
.checks { display:grid;gap:8px }
.checks label { display:flex;align-items:center;gap:8px;font-size:12px;cursor:pointer }
.checks input { accent-color:#333;width:15px;height:15px }
.card-actions { display:flex;align-items:center;justify-content:space-between;margin-top:13px;padding-top:10px;border-top:1px solid #eee }
.card-actions button { padding:8px 10px;font-size:11px }
.duplicate { font-size:10px;color:#a15b29;font-weight:600 }
.empty { padding:30px;color:#777 }
#status { font-size:12px;color:#666 }
@media(max-width:600px) {
 main {padding:16px 3%}
 .grid {grid-template-columns:repeat(2,minmax(0,1fr));gap:9px}
 .card img {height:125px}
 .info {padding:9px}
}
</style>
</head>
<body>
<header>
<h1>Hans Vos — Fotocatalogus</h1>
<p>Beheer en categoriseer de fotocollectie</p>
</header>
<main>
<div class="toolbar">
<input type="search" id="search" placeholder="Zoek op bestandsnaam...">
<button onclick="location.href='?export=1'">Exporteer CSV</button>
<span id="status">Gereed</span>
</div>
<div class="toolbar" id="filters">
<button class="filter active" data-filter="all">Alle foto's</button>
<button class="filter" data-filter="portfolio">Portfolio</button>
<button class="filter" data-filter="website">Websitebeelden</button>
<button class="filter" data-filter="unassigned">Niet ingedeeld</button>
<button class="filter" data-filter="duplicates">Duplicaten</button>
<button class="filter" data-filter="trash">Prullenbak</button>
</div>
<p class="stats" id="count"></p>
<div class="grid" id="grid"></div>
</main>
<script>
const photos = <?= json_encode($photos, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
const trash = <?= json_encode($trash, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
const categories = <?= json_encode($categories) ?>;
const selected = <?= json_encode($initial, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
const duplicateHashes = <?= json_encode($duplicateHashes) ?>;

let filter = 'all';
let saveTimer;

const grid = document.getElementById('grid');
const search = document.getElementById('search');
const status = document.getElementById('status');
const count = document.getElementById('count');

function escapeHtml(value) {
    return String(value).replace(/[&<>"']/g, c => ({
        '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'
    })[c]);
}

function render() {
    const isTrash = filter === 'trash';
    const source = isTrash ? trash : photos;
    const term = search.value.toLowerCase();

    const visible = source.filter(photo => {
        if (!photo.name.toLowerCase().includes(term)) return false;
        const assigned = selected[photo.id] || [];
        if (filter === 'portfolio' && !assigned.some(x => ['architectuur','mensen','luchtfotografie','vrijwerk'].includes(x))) return false;
        if (filter === 'website' && !assigned.includes('websitebeelden')) return false;
        if (filter === 'unassigned' && assigned.length) return false;
        if (filter === 'duplicates' && !duplicateHashes.includes(photo.hash)) return false;
        return true;
    });

    count.textContent = `${visible.length} foto's weergegeven · ${photos.length} actief · ${trash.length} in prullenbak`;

    if (!visible.length) {
        grid.innerHTML = `<div class="empty">Geen foto's gevonden.</div>`;
        return;
    }

    grid.innerHTML = visible.map(photo => {
        const assigned = selected[photo.id] || [];
        const checks = isTrash ? '' : Object.entries(categories).map(([key,label]) => `
            <label>
                <input type="checkbox" data-id="${encodeURIComponent(photo.id)}" data-category="${key}" ${assigned.includes(key) ? 'checked' : ''}>
                ${label}
            </label>
        `).join('');

        const duplicate = duplicateHashes.includes(photo.hash)
            ? '<span class="duplicate">EXACT DUBBEL</span>' : '';

        return `
        <article class="card">
            <img src="${photo.url}" loading="lazy" alt="">
            <div class="info">
                <div class="filename">${escapeHtml(photo.name)}</div>
                <div class="dimensions">${photo.width} × ${photo.height} px</div>
                <div class="checks">${checks}</div>
                <div class="card-actions">
                    ${duplicate}
                    ${isTrash
                        ? `<button data-action="restore" data-id="${encodeURIComponent(photo.id)}">Terugzetten</button>`
                        : `<button data-action="delete" data-id="${encodeURIComponent(photo.id)}">Verwijderen</button>`
                    }
                </div>
            </div>
        </article>`;
    }).join('');
}

async function request(payload) {
    const response = await fetch('/photo-catalog/', {
        method:'POST',
        headers:{'Content-Type':'application/json'},
        body:JSON.stringify(payload)
    });
    const result = await response.json();
    if (!response.ok || !result.success) throw new Error(result.error || 'Actie mislukt');
    return result;
}

async function save() {
    status.textContent = 'Opslaan...';
    try {
        await request({action:'save', selections:selected});
        status.textContent = 'Opgeslagen';
    } catch (error) {
        status.textContent = 'Opslaan mislukt';
    }
}

grid.addEventListener('change', event => {
    const input = event.target;
    if (!input.matches('input[type=checkbox]')) return;

    const id = decodeURIComponent(input.dataset.id);
    const category = input.dataset.category;
    selected[id] ??= [];

    if (input.checked && !selected[id].includes(category)) selected[id].push(category);
    if (!input.checked) selected[id] = selected[id].filter(x => x !== category);

    status.textContent = 'Wijzigingen...';
    clearTimeout(saveTimer);
    saveTimer = setTimeout(save, 400);
});

grid.addEventListener('click', async event => {
    const button = event.target.closest('button[data-action]');
    if (!button) return;

    const id = decodeURIComponent(button.dataset.id);
    const action = button.dataset.action;
    const photo = [...photos,...trash].find(p => p.id === id);
    if (!photo) return;

    const message = action === 'delete'
        ? `Weet je zeker dat je "${photo.name}" naar de prullenbak wilt verplaatsen?`
        : `Wil je "${photo.name}" terugzetten?`;

    if (!confirm(message)) return;

    button.disabled = true;
    try {
        await request({action, id});
        status.textContent = action === 'delete' ? 'Foto verplaatst' : 'Foto hersteld';
        location.reload();
    } catch (error) {
        alert(error.message);
        button.disabled = false;
    }
});

search.addEventListener('input', render);

document.getElementById('filters').addEventListener('click', event => {
    const button = event.target.closest('[data-filter]');
    if (!button) return;
    filter = button.dataset.filter;
    document.querySelectorAll('.filter').forEach(el => el.classList.toggle('active', el === button));
    render();
});

render();
</script>
</body>
</html>
