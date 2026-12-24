<?php
declare(strict_types=1);

namespace App\Admin;

use App\Core\MediaStorage;
use App\Core\PhotoImporter;
use App\Core\HomePhotos;
use App\Models\Portfolio;
use PDO;
use PDOStatement;

/**
 * Mediabeheer (mijlpaal 3b): overzicht, zoeken, filteren, detail, archiveren en terugzetten van de bestaande foto's.
 *
 * - De tabel photos blijft de enige bron. Uploaden gebeurt in App\Core\PhotoUploader; titel en alt-tekst zijn per taal te bewerken; er is geen verwijdering.
 * - Schrijft archived_at, portfolio_archived_at en in photo_translations alleen title en alt_text. Archiveren en terugzetten raken geen bestanden, categorieen,
 *   is_featured, featured_sort of updated_at aan: terugzetten brengt dus precies de oorspronkelijke gegevens terug.
 * - Actief betekent overal archived_at IS NULL, ook op de publieke site (App\Models\Portfolio).
 * - Alle SQL is vaste tekst met gebonden parameters (ook LIMIT en OFFSET, als integer). De enige dynamische tekst
 *   is een lijst met vraagtekens voor een IN (...) met een vast aantal id's. Standaard-SQL, dus SQLite en MySQL:
 *   geen GROUP BY (ONLY_FULL_GROUP_BY) en LIKE met ESCAPE '!' (een backslash werkt niet op beide).
 * - Ontbrekende metadata (NULL bij foto's van voor migratie 005) wordt als 'niet vastgelegd' getoond, nooit als fout.
 * - Gebruik: alleen wat aantoonbaar in de applicatie wordt gebruikt (categorieen en de gekozen homepagefoto's).
 */
final class MediaAdmin
{
    public const BASE = '/beheer/media/';
    /** Standaard aantal foto's per pagina van listing() (ook de paginakiezer voor pagina-afbeeldingen). */
    public const PER_PAGE = 24;
    /** Standaard aantal foto's per pagina in het mediaoverzicht; instelbaar met media.per_page. */
    public const OVERVIEW_PER_PAGE = 48;
    public const PER_PAGE_MIN = 12;
    public const PER_PAGE_MAX = 100;
    public const SEARCH_MAX = 100;
    /** Aantal foto's in de homepage-selectie. Gelijk aan Portfolio::selection($lang, 4) in PageController::homeData. */
    public const HOMEPAGE_LIMIT = 4;

    private const STATUSES = ['actief', 'gearchiveerd', 'alle'];
    public const PHOTO_TITLE_MAX = 255;
    public const PHOTO_ALT_MAX = 500;

    /** Zoeken op titel (elke taal), bestandssleutel en oorspronkelijke bestandsnaam. */
    private const SEARCH = " AND (? = '' OR LOWER(p.file_key) LIKE ? ESCAPE '!' OR LOWER(COALESCE(p.original_filename, '')) LIKE ? ESCAPE '!'"
        . " OR LOWER(REPLACE(p.file_key, '-', ' ')) LIKE ? ESCAPE '!'"
        . " OR EXISTS (SELECT 1 FROM photo_translations pt WHERE pt.photo_id = p.id AND LOWER(COALESCE(pt.title, '')) LIKE ? ESCAPE '!'))";

    /**
     * Gedeelde voorwaarde voor telling en lijst. Parameters in deze volgorde:
     * toon actief (1/0), toon gearchiveerd (1/0), categorie, categorie, zoektekst, en vier keer het patroon.
     */
    private const WHERE = ' WHERE ((p.archived_at IS NULL AND ? = 1) OR (p.archived_at IS NOT NULL AND ? = 1))'
        . ' AND (? = 0 OR EXISTS (SELECT 1 FROM photo_category pc WHERE pc.photo_id = p.id AND pc.category_id = ?))'
        . self::SEARCH;

    /** Als WHERE, maar de status gaat over portfolio_archived_at en alleen foto's in een zichtbare categorie tellen. */
    private const PORTFOLIO_WHERE = ' WHERE ((p.portfolio_archived_at IS NULL AND ? = 1) OR (p.portfolio_archived_at IS NOT NULL AND ? = 1))'
        . ' AND (? = 0 OR EXISTS (SELECT 1 FROM photo_category pc WHERE pc.photo_id = p.id AND pc.category_id = ?))'
        . self::SEARCH
        . ' AND EXISTS (SELECT 1 FROM photo_category v JOIN categories vc ON vc.id = v.category_id WHERE v.photo_id = p.id AND vc.is_visible = 1)';

    private string $mediaDir;

    /** @var array<int, true>|null */

    /** @param list<string> $languages */
    public function __construct(private PDO $pdo, private array $languages = ['nl', 'en'], ?string $mediaDir = null)
    {
        $this->mediaDir = rtrim($mediaDir ?? PhotoImporter::defaultMediaDir(), '/');
    }

    // ------------------------------------------------------------------ invoer

    /**
     * Aantal foto's per pagina in het mediaoverzicht: media.per_page uit de configuratie, begrensd op 12 tot en met 100.
     * Een ongeldige waarde geeft de standaard (48).
     */
    public static function overviewPerPage(): int
    {
        $value = \App\Core\Config::get('media.per_page', self::OVERVIEW_PER_PAGE);
        if (!is_int($value) && !(is_string($value) && preg_match('/^[0-9]{1,4}$/', $value) === 1)) {
            return self::OVERVIEW_PER_PAGE;
        }
        $value = (int)$value;
        return $value < self::PER_PAGE_MIN || $value > self::PER_PAGE_MAX ? self::OVERVIEW_PER_PAGE : $value;
    }

    /**
     * Maakt van de query-string veilige filterwaarden. Onbekende of ongeldige waarden vallen terug op de standaard.
     *
     * @param array<string, mixed> $get
     * @return array{q: string, status: string, category: int, page: int}
     */
    public static function filters(array $get): array
    {
        $status = $get['status'] ?? '';
        $status = is_string($status) && in_array($status, self::STATUSES, true) ? $status : 'actief';

        $category = $get['categorie'] ?? '';
        $category = is_string($category) && preg_match('/^[1-9][0-9]{0,9}$/', $category) === 1 ? (int)$category : 0;

        $page = $get['pagina'] ?? '';
        $page = is_string($page) && preg_match('/^[1-9][0-9]{0,5}$/', $page) === 1 ? (int)$page : 1;

        $filters = ['q' => self::searchText($get['zoek'] ?? ''), 'status' => $status, 'category' => $category, 'page' => $page];
        if (($get['teksten'] ?? '') === 'aandacht') {
            $filters['texts'] = true;
        }
        return $filters;
    }

    private static function searchText(mixed $raw): string
    {
        if (!is_string($raw) || !mb_check_encoding($raw, 'UTF-8')) {
            return '';
        }
        $value = (string)preg_replace('/[\x00-\x1F\x7F]+/', ' ', $raw);
        $value = trim((string)preg_replace('/\s+/u', ' ', $value));
        return trim(mb_substr($value, 0, self::SEARCH_MAX));
    }

    /** Adres van het overzicht met deze filters (zonder de standaardwaarden). Gebruik e() bij het tonen. */
    public static function url(array $filters, ?int $page = null, string $base = self::BASE): string
    {
        $query = [];
        if ($filters['q'] !== '') {
            $query['zoek'] = $filters['q'];
        }
        if ($filters['category'] > 0) {
            $query['categorie'] = (string)$filters['category'];
        }
        if ($filters['status'] !== 'actief') {
            $query['status'] = $filters['status'];
        }
        if (!empty($filters['texts'])) {
            $query['teksten'] = 'aandacht';
        }
        $page ??= $filters['page'];
        if ($page > 1) {
            $query['pagina'] = (string)$page;
        }
        return $base . ($query === [] ? '' : '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986));
    }

    // ------------------------------------------------------------------ lezen

    /**
     * Een pagina van het overzicht.
     *
     * @param array<string, mixed> $get
     * @return array{rows: list<array<string, mixed>>, total: int, page: int, pages: int, filters: array{q: string, status: string, category: int, page: int}, categories: array<int, array{id: int, title: string, visible: bool}>}
     */
    public function listing(array $get, ?int $perPage = null, bool $portfolio = false): array
    {
        $perPage = $perPage === null ? self::PER_PAGE : max(1, min(self::PER_PAGE_MAX, $perPage));
        $filters = self::filters($get);
        $categories = $this->categories();
        if ($portfolio) {
            $categories = array_filter($categories, static fn(array $c): bool => $c['visible']);
        }
        if ($filters['category'] !== 0 && !isset($categories[$filters['category']])) {
            $filters['category'] = 0;
        }
        $params = self::whereParams($filters);
        $where = $portfolio ? self::PORTFOLIO_WHERE : self::WHERE;
        $columns = $portfolio ? ', p.portfolio_archived_at ' : ' ';
        if (!empty($filters['texts'])) {
            // Alleen gehele getallen uit de database, dus veilig in de tekst van de query.
            $ids = array_keys($this->textIssues());
            $where .= $ids === [] ? ' AND 1 = 0' : ' AND p.id IN (' . implode(',', array_map('intval', $ids)) . ')';
        }

        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM photos p' . $where);
        self::bind($statement, $params);
        $statement->execute();
        $total = (int)$statement->fetchColumn();

        $pages = max(1, (int)ceil($total / $perPage));
        $page = min($filters['page'], $pages);
        $filters['page'] = $page;

        $statement = $this->pdo->prepare(
            'SELECT p.id, p.file_key, p.width, p.height, p.variants, p.is_featured, p.featured_sort, '
            . 'p.original_filename, p.original_width, p.original_height, p.original_bytes, p.archived_at, '
            . "(SELECT t.title FROM photo_translations t WHERE t.photo_id = p.id AND t.lang = 'nl') AS title_nl"
            . $columns
            . 'FROM photos p' . $where . ' ORDER BY p.id DESC LIMIT ? OFFSET ?'
        );
        self::bind($statement, array_merge($params, [$perPage, ($page - 1) * $perPage]));
        $statement->execute();

        $rows = [];
        $ids = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $item = self::item($row);
            $item['name'] = self::displayName(trim((string)($row['title_nl'] ?? '')), (string)$item['originalName'], $item['key']);
            $rows[] = $item + ['portfolioArchived' => ($row['portfolio_archived_at'] ?? null) !== null];
            $ids[] = (int)$row['id'];
        }
        $byPhoto = $this->categoriesFor($ids, $categories);
        foreach ($rows as $i => $row) {
            $rows[$i]['categories'] = $byPhoto[$row['id']] ?? [];
        }

        return ['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages, 'filters' => $filters, 'categories' => $categories, 'perPage' => $perPage];
    }

    /** Bestaat deze foto? */
    public function isPhoto(int $id): bool
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM photos WHERE id = ?');
        $statement->execute([$id]);
        return (int)$statement->fetchColumn() > 0;
    }

    /**
     * Een foto met alle beschikbare metadata, of null als hij niet bestaat.
     *
     * @return array<string, mixed>|null
     */
    public function find(int $id): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT id, file_key, width, height, variants, photo_year, is_featured, featured_sort, sha256, '
            . 'original_filename, original_width, original_height, original_bytes, archived_at, created_at '
            . 'FROM photos WHERE id = ?'
        );
        $statement->execute([$id]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        $photo = self::item($row);
        $photo['name'] = self::displayName(self::dutchTitles($this->pdo, [$id])[$id] ?? '', (string)$photo['originalName'], $photo['key']);
        $year = $row['photo_year'] ?? null;
        $sha = is_string($row['sha256'] ?? null) ? trim($row['sha256']) : '';
        $photo['year'] = $year !== null && (int)$year > 0 ? (int)$year : null;
        $photo['sha256'] = $sha !== '' ? $sha : null;
        $photo['createdAt'] = (string)($row['created_at'] ?? '');
        $photo['archivedAt'] = $photo['archived'] ? (string)$row['archived_at'] : null;
        $photo['image'] = self::variant($row['variants'] ?? null, 1280);

        $photo['files'] = [];
        foreach (self::variantList($row['variants'] ?? null) as $variant) {
            $path = $this->mediaDir . '/' . $variant['f'];
            $exists = is_file($path);
            $size = $exists ? filesize($path) : false;
            $photo['files'][] = [
                'w' => $variant['w'],
                'file' => $variant['f'],
                'exists' => $exists,
                'bytes' => $size === false ? null : (int)$size,
            ];
        }

        $photo['texts'] = [];
        foreach ($this->languages as $lang) {
            $photo['texts'][$lang] = ['title' => '', 'alt' => '', 'location' => ''];
        }
        $statement = $this->pdo->prepare('SELECT lang, title, alt_text, location FROM photo_translations WHERE photo_id = ?');
        $statement->execute([$id]);
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $translation) {
            $lang = (string)$translation['lang'];
            if (isset($photo['texts'][$lang])) {
                $photo['texts'][$lang] = [
                    'title' => trim((string)($translation['title'] ?? '')),
                    'alt' => trim((string)($translation['alt_text'] ?? '')),
                    'location' => trim((string)($translation['location'] ?? '')),
                ];
            }
        }

        $photo['categories'] = $this->categoriesFor([$id])[$id] ?? [];
        return $photo;
    }

    /**
     * Gebruik van een foto, alleen voor wat de applicatie aantoonbaar gebruikt: categorieen (portfolio) en de vier
     * handmatig gekozen homepagefoto's (App\Core\HomePhotos).
     * homepage is een van: position (staat op positie homepagePosition), archived_position (gekozen, maar gearchiveerd:
     * niet zichtbaar), none.
     *
     * @param array<string, mixed> $photo resultaat van find()
     * @return array{categories: list<array{id: int, title: string, visible: bool}>, homepage: string, homepagePosition: int|null}
     */
    public function usage(array $photo): array
    {
        $position = null;
        foreach (HomePhotos::ids($this->pdo) as $n => $id) {
            if ($id === $photo['id']) {
                $position = $n;
                break;
            }
        }
        $homepage = $position === null ? 'none' : ($photo['archived'] ? 'archived_position' : 'position');

        return [
            'categories' => $photo['categories'],
            'homepage' => $homepage,
            'homepagePosition' => $position,
        ];
    }

    /**
     * Actieve foto's waarvan een titel of alt-tekst aandacht vraagt. 'auto' is een alt-tekst die alleen de bestandsnaam herhaalt.
     *
     * @return array<int, list<array{lang: string, issue: string}>> foto-id => problemen (issue: title, alt of auto)
     */
    public function textIssues(): array
    {
        $texts = [];
        foreach ($this->pdo->query('SELECT photo_id, lang, title, alt_text FROM photo_translations')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $texts[(int)$row['photo_id']][(string)$row['lang']] = $row;
        }
        $out = [];
        $photos = $this->pdo->query('SELECT id, file_key, original_filename FROM photos WHERE archived_at IS NULL ORDER BY id DESC');
        foreach ($photos->fetchAll(PDO::FETCH_ASSOC) as $photo) {
            $id = (int)$photo['id'];
            foreach ($this->languages as $lang) {
                $row = $texts[$id][$lang] ?? [];
                if (trim((string)($row['title'] ?? '')) === '') {
                    $out[$id][] = ['lang' => $lang, 'issue' => 'title'];
                }
                $alt = trim((string)($row['alt_text'] ?? ''));
                if ($alt === '') {
                    $out[$id][] = ['lang' => $lang, 'issue' => 'alt'];
                } elseif (self::isFilenameText($alt, (string)($photo['original_filename'] ?? ''), (string)$photo['file_key'])) {
                    $out[$id][] = ['lang' => $lang, 'issue' => 'auto'];
                }
            }
        }
        return $out;
    }

    public static function isFilenameText(string $text, string $originalName, string $key): bool
    {
        $plain = static fn(string $value): string => mb_strtolower((string)preg_replace('/[^\p{L}\p{N}]+/u', '', $value), 'UTF-8');
        $needle = $plain($text);
        $names = [pathinfo($originalName, PATHINFO_FILENAME), (string)preg_replace('/-[0-9a-f]{6,}$/', '', $key)];
        foreach ($names as $name) {
            if ($needle !== '' && $needle === $plain($name)) {
                return true;
            }
        }
        return false;
    }

    // ------------------------------------------------------------------ schrijven

    /**
     * Controleert titel en alt-tekst per taal. Een leeg veld mag: dan geldt op de website de Nederlandse tekst.
     *
     * @param array<string, mixed> $post velden title[taal] en alt[taal]
     * @return array{values: array<string, array{title: string, alt: string}>, errors: list<string>}
     */
    public function validateTexts(array $post): array
    {
        $values = [];
        $errors = [];
        foreach ($this->languages as $lang) {
            foreach (['title' => self::PHOTO_TITLE_MAX, 'alt' => self::PHOTO_ALT_MAX] as $field => $max) {
                $raw = is_array($post[$field] ?? null) ? ($post[$field][$lang] ?? null) : null;
                $label = ($field === 'title' ? 'Titel' : 'Alt-tekst') . ' (' . strtoupper($lang) . ')';
                if (!is_string($raw) || !mb_check_encoding($raw, 'UTF-8')) {
                    $errors[] = $label . ': ongeldige invoer.';
                    continue;
                }
                $value = trim((string)preg_replace('/[\x00-\x1F\x7F]+/', ' ', $raw));
                if (mb_strlen($value) > $max) {
                    $errors[] = $label . ': hooguit ' . $max . ' tekens.';
                }
                $values[$lang][$field] = $value;
            }
        }
        return ['values' => $values, 'errors' => $errors];
    }

    /**
     * Slaat titel en alt-tekst op. Locatie, beschrijving, bestanden en koppelingen blijven ongewijzigd.
     *
     * @param array<string, array{title: string, alt: string}> $values resultaat van validateTexts() zonder fouten
     * @return int aantal talen dat gewijzigd is
     */
    public function saveTexts(int $id, array $values): int
    {
        $select = $this->pdo->prepare('SELECT title, alt_text FROM photo_translations WHERE photo_id = ? AND lang = ?');
        $insert = $this->pdo->prepare('INSERT INTO photo_translations (photo_id, lang, title, alt_text) VALUES (?, ?, ?, ?)');
        $update = $this->pdo->prepare('UPDATE photo_translations SET title = ?, alt_text = ? WHERE photo_id = ? AND lang = ?');
        $changed = 0;
        $this->pdo->beginTransaction();
        try {
            foreach ($this->languages as $lang) {
                if (!isset($values[$lang])) {
                    continue;
                }
                ['title' => $title, 'alt' => $alt] = $values[$lang];
                $select->execute([$id, $lang]);
                $row = $select->fetch(PDO::FETCH_ASSOC);
                $select->closeCursor();
                if (!is_array($row)) {
                    if ($title === '' && $alt === '') {
                        continue;
                    }
                    $insert->execute([$id, $lang, $title ?: null, $alt ?: null]);
                } elseif ((string)$row['title'] !== $title || (string)$row['alt_text'] !== $alt) {
                    $update->execute([$title !== '' ? $title : null, $alt !== '' ? $alt : null, $id, $lang]);
                } else {
                    continue;
                }
                $changed++;
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
        return $changed;
    }

    /** Archiveert een foto. @return bool false als hij al gearchiveerd was (of niet bestaat) */
    public function archive(int $id): bool
    {
        $statement = $this->pdo->prepare('UPDATE photos SET archived_at = ? WHERE id = ? AND archived_at IS NULL');
        $statement->execute([gmdate('Y-m-d H:i:s'), $id]);
        return $statement->rowCount() > 0;
    }

    /** Zet een foto terug. @return bool false als hij niet gearchiveerd was (of niet bestaat) */
    public function restore(int $id): bool
    {
        $statement = $this->pdo->prepare('UPDATE photos SET archived_at = NULL WHERE id = ? AND archived_at IS NOT NULL');
        $statement->execute([$id]);
        return $statement->rowCount() > 0;
    }

    /**
     * Portfoliostatus van een foto, los van archiveren in de mediabibliotheek. Null zolang migratie 007 niet is uitgevoerd.
     *
     * @return array{visible: bool, archived: bool}|null visible: hangt aan minstens een zichtbare categorie
     */
    public function portfolioState(int $id): ?array
    {
        if (!Portfolio::hasItemArchive($this->pdo)) {
            return null;
        }
        $statement = $this->pdo->prepare(
            'SELECT p.portfolio_archived_at, (SELECT COUNT(*) FROM photo_category pc JOIN categories c ON c.id = pc.category_id '
            . 'WHERE pc.photo_id = p.id AND c.is_visible = 1) AS visible_links FROM photos p WHERE p.id = ?'
        );
        $statement->execute([$id]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return !is_array($row) ? null : ['visible' => (int)$row['visible_links'] > 0, 'archived' => $row['portfolio_archived_at'] !== null];
    }

    /** Archiveert een portfolio-item of maakt het weer actief. Wijzigt alleen portfolio_archived_at. */
    public function setPortfolioArchived(int $id, bool $archive): bool
    {
        if ($archive) {
            $statement = $this->pdo->prepare('UPDATE photos SET portfolio_archived_at = ? WHERE id = ? AND portfolio_archived_at IS NULL');
            $statement->execute([gmdate('Y-m-d H:i:s'), $id]);
        } else {
            $statement = $this->pdo->prepare('UPDATE photos SET portfolio_archived_at = NULL WHERE id = ? AND portfolio_archived_at IS NOT NULL');
            $statement->execute([$id]);
        }
        return $statement->rowCount() > 0;
    }

    // ------------------------------------------------------------------ weergave

    /**
     * De ingevulde Nederlandse titels.
     *
     * @param list<int> $ids
     * @return array<int, string>
     */
    public static function dutchTitles(PDO $pdo, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $statement = $pdo->prepare("SELECT photo_id, title FROM photo_translations WHERE lang = 'nl' AND photo_id IN ($placeholders)");
        $statement->execute(array_values($ids));
        $out = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (trim((string)$row['title']) !== '') {
                $out[(int)$row['photo_id']] = trim((string)$row['title']);
            }
        }
        return $out;
    }

    /**
     * Naam in het beheer: de titel, anders een leesbare versie van de bestandsnaam zonder extensie en technische codes.
     * Alleen voor weergave; bestandsnaam en sleutel veranderen niet.
     */
    public static function displayName(string $title, string $originalName, string $key): string
    {
        if ($title !== '') {
            return $title;
        }
        $name = $originalName !== '' ? $originalName : $key;
        $name = (string)preg_replace('/\.(jpe?g|png|webp|gif|tiff?|heic|avif)$/i', '', $name);
        $name = (string)preg_replace('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', '', $name);
        // Hexadecimale codes (minstens 8 tekens, met een cijfer) en WordPress-toevoegingen.
        $name = (string)preg_replace('/(?<![\p{L}\p{N}])(?=[a-f]*[0-9])[0-9a-f]{8,}(?![\p{L}\p{N}])/iu', '', $name);
        $name = (string)preg_replace('/[-_](scaled|\d{2,5}x\d{2,5}|e\d{10,})(?=$|[-_])/i', '', $name);
        $name = trim((string)preg_replace('/[\s_.\-]+/u', ' ', $name));
        // Alleen een cameranaam, datum of nummer over: dat is geen titel.
        if ($name === '' || preg_match('/^((img|dsc|dscf|dscn|mg|p|pxl)\s?)?[\d ]+$/i', $name) === 1) {
            return 'Foto zonder titel';
        }
        return mb_strtoupper(mb_substr($name, 0, 1)) . mb_substr($name, 1);
    }

    public static function bytes(?int $bytes): string
    {
        if ($bytes === null) {
            return '–';
        }
        if ($bytes < 1024) {
            return $bytes . ' B';
        }
        if ($bytes < 1048576) {
            return number_format($bytes / 1024, 0, ',', '.') . ' kB';
        }
        return number_format($bytes / 1048576, 1, ',', '.') . ' MB';
    }

    public static function dimensions(?int $width, ?int $height): string
    {
        return $width !== null && $height !== null ? $width . ' × ' . $height . ' px' : '–';
    }

    /**
     * Een afbeeldingsvariant uit de kolom variants: de kleinste met minstens $target pixels breed, anders de grootste.
     * Gebruikt alleen bestaande varianten; er worden geen bestanden gemaakt. Null bij ontbrekende of ongeldige gegevens.
     *
     * @return array{w: int, f: string, src: string}|null
     */
    public static function variant(mixed $json, int $target): ?array
    {
        $list = self::variantList($json);
        foreach ($list as $variant) {
            if ($variant['w'] >= $target) {
                return $variant;
            }
        }
        return $list === [] ? null : $list[count($list) - 1];
    }

    /**
     * Alle geldige varianten, van klein naar groot.
     *
     * @return list<array{w: int, f: string, src: string}>
     */
    public static function variantList(mixed $json): array
    {
        if (!is_string($json) || $json === '') {
            return [];
        }
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return [];
        }
        $list = [];
        foreach ($decoded as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $file = $entry['f'] ?? null;
            $width = $entry['w'] ?? null;
            if (!is_string($file) || !MediaStorage::isValidName($file) || !is_numeric($width) || (int)$width <= 0) {
                continue;
            }
            $list[] = ['w' => (int)$width, 'f' => $file, 'src' => Portfolio::MEDIA_URL . $file];
        }
        usort($list, static fn(array $a, array $b): int => $a['w'] <=> $b['w']);
        return $list;
    }

    // ------------------------------------------------------------------ hulpfuncties

    /**
     * @param array{q: string, status: string, category: int, page: int} $filters
     * @return list<int|string>
     */
    private static function whereParams(array $filters): array
    {
        $like = '%' . strtr(mb_strtolower($filters['q'], 'UTF-8'), ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
        return [
            $filters['status'] !== 'gearchiveerd' ? 1 : 0,
            $filters['status'] !== 'actief' ? 1 : 0,
            $filters['category'],
            $filters['category'],
            $filters['q'],
            $like,
            $like,
            $like,
            $like,
        ];
    }

    /** @param list<int|string> $params */
    private static function bind(PDOStatement $statement, array $params): void
    {
        foreach (array_values($params) as $i => $value) {
            $statement->bindValue($i + 1, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function item(array $row): array
    {
        $original = is_string($row['original_filename'] ?? null) ? trim($row['original_filename']) : '';
        $number = static fn(mixed $value): ?int => $value !== null && (int)$value > 0 ? (int)$value : null;

        return [
            'id' => (int)$row['id'],
            'key' => (string)$row['file_key'],
            'name' => $original !== '' ? $original : (string)$row['file_key'],
            'originalName' => $original !== '' ? $original : null,
            'width' => $number($row['width'] ?? null),
            'height' => $number($row['height'] ?? null),
            'originalWidth' => $number($row['original_width'] ?? null),
            'originalHeight' => $number($row['original_height'] ?? null),
            'originalBytes' => $number($row['original_bytes'] ?? null),
            'featured' => (int)($row['is_featured'] ?? 0) === 1,
            'featuredSort' => (int)($row['featured_sort'] ?? 0),
            'archived' => ($row['archived_at'] ?? null) !== null,
            'thumb' => self::variant($row['variants'] ?? null, 480),
            'categories' => [],
        ];
    }

    /**
     * Alle categorieen (ook verborgen), met de Nederlandse titel, op volgorde.
     *
     * @return array<int, array{id: int, title: string, visible: bool}>
     */
    private function categories(): array
    {
        $statement = $this->pdo->prepare(
            'SELECT c.id, c.is_visible, ct.title FROM categories c '
            . 'LEFT JOIN category_translations ct ON ct.category_id = c.id AND ct.lang = ? '
            . 'ORDER BY c.sort_order, c.id'
        );
        $statement->execute(['nl']);
        $out = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $id = (int)$row['id'];
            $title = trim((string)($row['title'] ?? ''));
            $out[$id] = ['id' => $id, 'title' => $title !== '' ? $title : 'Categorie ' . $id, 'visible' => (int)$row['is_visible'] === 1];
        }
        return $out;
    }

    /**
     * Categorieen van een aantal foto's in een keer (geen N+1).
     *
     * @param list<int> $ids
     * @param array<int, array{id: int, title: string, visible: bool}>|null $categories al geladen categorieen (bespaart een query)
     * @return array<int, list<array{id: int, title: string, visible: bool}>>
     */
    private function categoriesFor(array $ids, ?array $categories = null): array
    {
        $ids = array_values(array_unique($ids));
        if ($ids === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $statement = $this->pdo->prepare(
            'SELECT pc.photo_id, pc.category_id FROM photo_category pc '
            . 'JOIN categories c ON c.id = pc.category_id '
            . 'WHERE pc.photo_id IN (' . $placeholders . ') ORDER BY c.sort_order, c.id'
        );
        $statement->execute($ids);

        $categories ??= $this->categories();
        $out = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $category = $categories[(int)$row['category_id']] ?? null;
            if ($category !== null) {
                $out[(int)$row['photo_id']][] = $category;
            }
        }
        return $out;
    }
}
