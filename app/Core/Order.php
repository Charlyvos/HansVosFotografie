<?php
declare(strict_types=1);

namespace App\Core;

/** Handmatige volgorde: invoer uit het beheer lezen, controleren en een stap verplaatsen. */
final class Order
{
    /**
     * "3,1,2" naar [3, 1, 2]. Null bij ongeldige invoer of dubbele waarden.
     *
     * @return list<int>|null
     */
    public static function parse(mixed $raw): ?array
    {
        if (!is_string($raw) || preg_match('/^[1-9][0-9]{0,9}(,[1-9][0-9]{0,9})*$/', $raw) !== 1) {
            return null;
        }
        $ids = array_map('intval', explode(',', $raw));
        return count($ids) === count(array_unique($ids)) ? $ids : null;
    }

    /** Bevatten beide lijsten precies dezelfde id's? @param list<int> $a @param list<int> $b */
    public static function sameSet(array $a, array $b): bool
    {
        sort($a);
        sort($b);
        return $a === $b;
    }

    /** Verplaatst een id een plaats omhoog (-1) of omlaag (+1). @param list<int> $ids @return list<int> */
    public static function move(array $ids, int $id, int $step): array
    {
        $from = array_search($id, $ids, true);
        if ($from === false || !isset($ids[$from + $step])) {
            return $ids;
        }
        [$ids[$from], $ids[$from + $step]] = [$ids[$from + $step], $ids[$from]];
        return $ids;
    }

    /**
     * De volgorde die een sorteerformulier bedoelt: het veld 'volgorde', met daarop eventueel de knop 'omhoog' of 'omlaag'
     * (zonder JavaScript).
     *
     * @param array<string, mixed> $post
     * @return list<int>|null
     */
    public static function fromPost(array $post): ?array
    {
        $ids = self::parse($post['volgorde'] ?? null);
        if ($ids === null) {
            return null;
        }
        foreach (['omhoog' => -1, 'omlaag' => 1] as $name => $step) {
            if (is_string($post[$name] ?? null) && ctype_digit($post[$name])) {
                $ids = self::move($ids, (int)$post[$name], $step);
            }
        }
        return $ids;
    }
}
