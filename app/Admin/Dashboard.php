<?php
declare(strict_types=1);

namespace App\Admin;

use App\Models\Portfolio;
use PDO;
use Throwable;

/**
 * Cijfers en aandachtspunten voor de startpagina van het beheer. Alleen lezen.
 * Een onderdeel dat niet uit de database te lezen is, wordt weggelaten in plaats van als nul getoond.
 */
final class Dashboard
{
    private const LIST_MAX = 5;

    /** Gebeurtenissen uit admin_log die inhoud wijzigen: naam en beheeronderdeel. */
    private const EVENTS = [
        'page_saved' => ['Pagina opgeslagen', 'paginas/'],
        'page_image_set' => ['Pagina-afbeelding gekozen', 'paginas/'],
        'page_image_clear' => ['Pagina-afbeelding verwijderd van plek', 'paginas/'],
        'social_saved' => ['Social media opgeslagen', 'paginas/'],
        'contact_saved' => ['Contactgegevens opgeslagen', 'paginas/'],
        'service_created' => ['Dienst toegevoegd', 'diensten/'],
        'service_saved' => ['Dienst opgeslagen', 'diensten/'],
        'service_image_set' => ['Foto van dienst gekozen', 'diensten/'],
        'service_image_clear' => ['Foto van dienst losgekoppeld', 'diensten/'],
        'photo_upload' => ['Foto geüpload', 'media/'],
        'photo_texts' => ['Titel of alt-tekst gewijzigd', 'media/'],
        'photo_archive' => ['Foto gearchiveerd', 'media/'],
        'photo_restore' => ['Foto teruggezet', 'media/'],
        'photo_categories' => ['Categorieën van foto gewijzigd', 'media/'],
        'portfolio_archive' => ['Uit portfolio gearchiveerd', 'portfolio/'],
        'portfolio_restore' => ['Terug in portfolio', 'portfolio/'],
        'portfolio_order' => ['Volgorde van foto\'s gewijzigd', 'portfolio/'],
        'home_photo_set' => ['Homepagefoto gekozen', 'homepage/'],
        'home_photo_clear' => ['Homepagefoto verwijderd van positie', 'homepage/'],
        'category_created' => ['Categorie toegevoegd', 'categorieen/'],
        'category_saved' => ['Categorie hernoemd', 'categorieen/'],
        'category_deleted' => ['Categorie verwijderd', 'categorieen/'],
        'category_order' => ['Volgorde van categorieën gewijzigd', 'categorieen/'],
        'category_shown' => ['Categorie zichtbaar gemaakt', 'categorieen/'],
        'category_hidden' => ['Categorie verborgen', 'categorieen/'],
        'record_created' => ['Item aan lijst toegevoegd', 'lijsten/'],
        'record_saved' => ['Item in lijst opgeslagen', 'lijsten/'],
        'record_deleted' => ['Item uit lijst verwijderd', 'lijsten/'],
    ];

    /** @param list<string> $languages */
    public function __construct(private PDO $pdo, private array $languages = ['nl', 'en'])
    {
    }

    /** @return array{stats: list<array{label: string, value: int, href: string}>, issues: list<array<string, mixed>>, recent: list<array{label: string, href: string, when: string, who: string}>} */
    public function data(): array
    {
        return ['stats' => $this->stats(), 'issues' => $this->issues(), 'recent' => $this->recent()];
    }

    private function count(string $sql): ?int
    {
        try {
            return (int)$this->pdo->query($sql)->fetchColumn();
        } catch (Throwable) {
            return null;
        }
    }

    private function stats(): array
    {
        $portfolio = 'SELECT COUNT(*) FROM photos p WHERE p.archived_at IS NULL'
            . (Portfolio::hasItemArchive($this->pdo) ? ' AND p.portfolio_archived_at IS NULL' : '')
            . ' AND EXISTS (SELECT 1 FROM photo_category pc JOIN categories c ON c.id = pc.category_id WHERE pc.photo_id = p.id AND c.is_visible = 1)';
        $services = "SELECT COUNT(*) FROM page_items i JOIN pages p ON p.id = i.page_id WHERE p.page_key = 'services' AND i.item_group = 'services' AND i.archived_at IS NULL";
        $rows = [
            ['Actieve foto\'s', 'SELECT COUNT(*) FROM photos WHERE archived_at IS NULL', 'media/'],
            ['Gearchiveerde foto\'s', 'SELECT COUNT(*) FROM photos WHERE archived_at IS NOT NULL', 'media/?status=gearchiveerd'],
            ['Foto\'s in het portfolio', $portfolio, 'portfolio/'],
            ['Categorieën zichtbaar', 'SELECT COUNT(*) FROM categories WHERE is_visible = 1', 'categorieen/'],
            ['Categorieën verborgen', 'SELECT COUNT(*) FROM categories WHERE is_visible = 0', 'categorieen/'],
            ['Diensten gepubliceerd', $services . ' AND i.is_visible = 1', 'diensten/'],
            ['Diensten in concept', $services . ' AND i.is_visible = 0', 'diensten/'],
            ['Pagina\'s', 'SELECT COUNT(*) FROM pages', 'paginas/'],
        ];
        $out = [];
        foreach ($rows as [$label, $sql, $href]) {
            $value = $this->count($sql);
            if ($value !== null) {
                $out[] = ['label' => $label, 'value' => $value, 'href' => AdminController::BASE . $href];
            }
        }
        return $out;
    }

    private function issues(): array
    {
        $out = [];
        try {
            $media = new MediaAdmin($this->pdo, $this->languages);
            $found = $media->textIssues();
            $labels = ['title' => 'Foto\'s zonder titel', 'alt' => 'Foto\'s zonder alt-tekst', 'auto' => 'Foto\'s met alleen de bestandsnaam als alt-tekst'];
            foreach ($labels as $issue => $label) {
                foreach ($this->languages as $lang) {
                    $ids = [];
                    foreach ($found as $id => $problems) {
                        if (in_array(['lang' => $lang, 'issue' => $issue], $problems, true)) {
                            $ids[] = $id;
                        }
                    }
                    if ($ids !== []) {
                        $links = [];
                        foreach (array_slice($ids, 0, self::LIST_MAX) as $id) {
                            $links[] = ['label' => 'Foto ' . $id, 'href' => MediaAdmin::BASE . $id . '/#teksten'];
                        }
                        $out[] = ['label' => $label . ' (' . strtoupper($lang) . ')', 'count' => count($ids), 'href' => MediaAdmin::BASE . '?teksten=aandacht', 'links' => $links];
                    }
                }
            }
        } catch (Throwable $e) {
            error_log('Dashboard foto\'s: ' . $e->getMessage());
        }

        foreach ($this->languages as $lang) {
            $code = $this->pdo->quote($lang);
            $checks = [
                ['Categorieën zonder naam', 'categorieen/', 'SELECT COUNT(*) FROM categories c WHERE NOT EXISTS (SELECT 1 FROM category_translations t WHERE t.category_id = c.id AND t.lang = ' . $code . " AND t.title <> '')"],
                ['Diensten zonder volledige vertaling', 'diensten/', "SELECT COUNT(*) FROM page_items i WHERE i.item_group = 'services' AND i.archived_at IS NULL AND NOT EXISTS (SELECT 1 FROM page_item_translations t WHERE t.item_id = i.id AND t.lang = " . $code . " AND t.title <> '' AND t.body <> '')"],
            ];
            foreach ($checks as [$label, $href, $sql]) {
                $value = $this->count($sql);
                if ($value !== null && $value > 0) {
                    $out[] = ['label' => $label . ' (' . strtoupper($lang) . ')', 'count' => $value, 'href' => AdminController::BASE . $href, 'links' => []];
                }
            }
        }
        return $out;
    }

    private function recent(): array
    {
        try {
            $names = implode(', ', array_map(fn(string $event): string => $this->pdo->quote($event), array_keys(self::EVENTS)));
            $rows = $this->pdo->query(
                'SELECT l.event, l.created_at, u.username FROM admin_log l LEFT JOIN users u ON u.id = l.user_id '
                . 'WHERE l.event IN (' . $names . ') ORDER BY l.id DESC LIMIT 8'
            )->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            error_log('Dashboard logboek: ' . $e->getMessage());
            return [];
        }
        $zone = new \DateTimeZone(date_default_timezone_get());
        $out = [];
        foreach ($rows as $row) {
            [$label, $href] = self::EVENTS[$row['event']];
            $when = date_create_immutable((string)$row['created_at'], new \DateTimeZone('UTC'));
            $out[] = [
                'label' => $label,
                'href' => AdminController::BASE . $href,
                'when' => $when ? $when->setTimezone($zone)->format('d-m-Y H:i') : '',
                'who' => (string)($row['username'] ?? ''),
            ];
        }
        return $out;
    }
}
