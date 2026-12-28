<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Patch 57: structures and POS in text copied from EVE: a D-scan ([type id,] name, type,
 * distance) or overview rows (the columns a pilot shows: distance, name, type, …, corp ticker).
 * Each row whose type is a structure we track gives its kind, type, name, owner ticker and
 * distance. Anything else (ships, customs offices, chat) is left out.
 */
final class StructureScan
{
    /** Type names (lower case) → our kind. Faction Fortizars and the Upwell Keepstar count as their hull. */
    private const array TYPES = [
        'astrahus' => 'astrahus',
        'fortizar' => 'fortizar',
        "'moreau' fortizar" => 'fortizar',
        "'draccous' fortizar" => 'fortizar',
        "'horizon' fortizar" => 'fortizar',
        "'marginis' fortizar" => 'fortizar',
        "'prometheus' fortizar" => 'fortizar',
        'keepstar' => 'keepstar',
        'upwell palatine keepstar' => 'keepstar',
        'raitaru' => 'raitaru',
        'azbel' => 'azbel',
        'sotiyo' => 'sotiyo',
        'athanor' => 'athanor',
        'tatara' => 'tatara',
    ];

    /** Structure type numbers, as a chat link carries them ("showinfo:35833//1021628175407") → our kind. */
    private const array TYPE_IDS = [
        35832 => 'astrahus',
        35833 => 'fortizar',
        47512 => 'fortizar',
        47513 => 'fortizar',
        47514 => 'fortizar',
        47515 => 'fortizar',
        47516 => 'fortizar',
        35834 => 'keepstar',
        40340 => 'keepstar',
        35825 => 'raitaru',
        35826 => 'azbel',
        35827 => 'sotiyo',
        35835 => 'athanor',
        35836 => 'tatara',
    ];

    /**
     * 28 Dec: structures linked in chat, copied with their links: right-click the link → Copy
     * ("<url=showinfo:35833//1021628175407>J142631 - black hole (Some Corporation)</url>"), or
     * "Copy Selected With Formatting" in the chat box (the same as an <a href>). The number is the
     * structure's own: it stays when it's renamed or handed over.
     *
     * @return list<array{kind: string, eve_id: int, name: string|null, owner: string|null}>
     */
    public static function links(string $text): array
    {
        preg_match_all('~<(?:url=|a href=["\']?)showinfo:(\d+)//(\d+)["\']?\s*>(.*?)</(?:url|a)>~isu', $text, $matches, PREG_SET_ORDER);
        $found = [];
        foreach ($matches as $match) {
            $kind = self::TYPE_IDS[(int) $match[1]] ?? null;
            $eveId = (int) $match[2];
            if ($kind === null || $eveId < 1_000_000_000_000) {
                continue;
            }
            $label = mb_trim(html_entity_decode(strip_tags($match[3]), ENT_QUOTES | ENT_HTML5));
            $owner = null;
            if (preg_match('~^(.*\S)\s*\(([^()]+)\)$~u', $label, $named) === 1) {
                [, $label, $owner] = $named;
            }
            $found[$eveId] = ['kind' => $kind, 'eve_id' => $eveId, 'name' => $label === '' ? null : $label, 'owner' => $owner === null ? null : mb_trim($owner)];
        }

        return array_values($found);
    }

    /**
     * @return list<array{kind: string, type: string, name: string|null, owner: string|null, distance: string|null}>
     */
    public static function parse(string $text): array
    {
        $found = [];
        foreach (preg_split('~\R~', $text) ?: [] as $line) {
            if (! str_contains($line, "\t")) {
                continue;
            }
            $columns = array_map(fn (string $column): string => mb_trim($column), explode("\t", $line));
            $typeAt = null;
            $kind = '';
            foreach ($columns as $index => $column) {
                $kindOfColumn = self::kindOf($column);
                if ($kindOfColumn !== null) {
                    $typeAt = $index;
                    $kind = $kindOfColumn;
                    break;
                }
            }
            if ($typeAt === null) {
                continue;
            }

            $name = null;
            $owner = null;
            $distance = null;
            foreach ($columns as $index => $column) {
                if ($index === $typeAt || $column === '' || $column === '-') {
                    continue;
                }
                if ($distance === null && self::isDistance($column)) {
                    $distance = $column;
                } elseif ($owner === null && preg_match('~^\[([A-Z0-9 .\-_]{1,5})\]$~i', $column, $m)) {
                    $owner = mb_strtoupper(mb_trim($m[1]));
                } elseif ($name === null && $index < $typeAt && ! ctype_digit($column) && ! self::isNumber($column)) {
                    $name = $column;
                }
            }

            $key = $kind.'|'.mb_strtolower((string) $name);
            $found[$key] ??= ['kind' => $kind, 'type' => $columns[$typeAt], 'name' => $name, 'owner' => $owner, 'distance' => $distance];
        }

        return array_values($found);
    }

    /** The kind for a structure's type number (chat links, killmails). */
    public static function kindOfTypeId(int $typeId): ?string
    {
        return self::TYPE_IDS[$typeId] ?? null;
    }

    /**
     * @return list<int>
     */
    public static function typeIds(): array
    {
        return array_keys(self::TYPE_IDS);
    }

    public static function kindOf(string $type): ?string
    {
        $lower = mb_strtolower(mb_trim($type));
        if (isset(self::TYPES[$lower])) {
            return self::TYPES[$lower];
        }

        return str_contains($lower, 'control tower') ? 'pos' : null;
    }

    private static function isDistance(string $value): bool
    {
        return preg_match('~^[\d.,\s\x{00a0}]+\s*(m|km|au)$~iu', $value) === 1;
    }

    private static function isNumber(string $value): bool
    {
        return preg_match('~^[\d.,\s\x{00a0}%+-]+$~u', $value) === 1;
    }
}
