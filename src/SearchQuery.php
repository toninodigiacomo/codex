<?php

declare(strict_types=1);

/**
 * Recherche texte de Codex.
 *
 * Syntaxe (la même dans le champ simple, dans le panneau avancé et dans l'URL) :
 *   mot1 mot2            tous les mots doivent apparaître (ET), dans n'importe quel ordre
 *   "phrase exacte"      la phrase entière, telle quelle
 *   -mot  -"une phrase"  exclut les fiches qui contiennent ce mot / cette phrase
 *   champ:mot            limite le critère à un champ (champ:"deux mots", -champ:mot pour exclure)
 *
 * Les accents, les majuscules et l'apostrophe typographique sont ignorés ; « % » et « _ » sont cherchés tels quels.
 * Sans champ, le critère porte sur le titre, la série, l'éditeur et le nom de fichier.
 */
final class SearchQuery
{
    /** Champ canonique => noms acceptés (sans accent, en minuscules). */
    private const FIELD_ALIASES = [
        'title' => ['title', 'titre'],
        'series' => ['series', 'serie', 'collection'],
        'publisher' => ['publisher', 'editeur'],
        'file' => ['file', 'filename', 'fichier', 'path', 'chemin'],
        'writer' => ['writer', 'scenariste', 'scenario', 'auteur'],
        'penciller' => ['penciller', 'dessinateur', 'dessin', 'artist'],
        'inker' => ['inker', 'encreur'],
        'colorist' => ['colorist', 'coloriste', 'couleurs'],
        'letterer' => ['letterer', 'lettreur'],
        'cover_artist' => ['cover_artist', 'couverture'],
        'editor' => ['editor', 'redacteur'],
        'genre' => ['genre'],
        'characters' => ['characters', 'character', 'personnage', 'personnages'],
        'tag' => ['tag', 'tags', 'etiquette'],
        'synopsis' => ['synopsis', 'resume'],
    ];

    /** Champ canonique => comment le retrouver dans la base (alias de table `d` = comic_details). */
    private const COMIC_COLUMNS = [
        'writer', 'penciller', 'inker', 'colorist', 'letterer', 'cover_artist', 'editor', 'genre', 'characters',
    ];

    /** Champs cherchés quand le critère ne précise pas de champ. */
    private const DEFAULT_FIELDS = ['title', 'series', 'publisher', 'file'];

    private static bool $registered = false;

    /** Minuscules, sans accents, apostrophes et tirets typographiques normalisés. */
    public static function fold(string $s): string
    {
        $s = mb_strtolower($s, 'UTF-8');
        $s = strtr($s, [
            "\u{2019}" => "'", "\u{2018}" => "'", "\u{02BC}" => "'", "\u{2013}" => '-', "\u{2014}" => '-',
            'œ' => 'oe', 'æ' => 'ae', 'ß' => 'ss', 'ø' => 'o', 'đ' => 'd', 'ł' => 'l',
        ]);
        if (class_exists('Normalizer')) {
            $n = Normalizer::normalize($s, Normalizer::FORM_D);
            if (is_string($n)) {
                return preg_replace('/\p{Mn}+/u', '', $n) ?? $s;
            }
        }
        return strtr($s, [
            'à' => 'a', 'á' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'å' => 'a', 'ā' => 'a',
            'ç' => 'c', 'ć' => 'c', 'č' => 'c',
            'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e', 'ē' => 'e', 'ę' => 'e', 'ě' => 'e',
            'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i', 'ī' => 'i',
            'ñ' => 'n', 'ń' => 'n', 'ň' => 'n',
            'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o', 'ō' => 'o', 'ő' => 'o',
            'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u', 'ū' => 'u', 'ů' => 'u', 'ű' => 'u',
            'ý' => 'y', 'ÿ' => 'y', 'ś' => 's', 'š' => 's', 'ź' => 'z', 'ż' => 'z', 'ž' => 'z',
        ]);
    }

    /** Déclare cdx_fold() dans SQLite (une seule fois par connexion). */
    public static function register(PDO $pdo): void
    {
        if (self::$registered) {
            return;
        }
        $pdo->sqliteCreateFunction('cdx_fold', fn($v) => $v === null ? '' : self::fold((string) $v), 1, PDO::SQLITE_DETERMINISTIC);
        self::$registered = true;
    }

    /**
     * @return array<int, array{neg: bool, field: ?string, text: string}>
     */
    public static function parse(string $q): array
    {
        $terms = [];
        $len = strlen($q);
        $i = 0;
        while ($i < $len) {
            while ($i < $len && ctype_space($q[$i])) {
                $i++;
            }
            if ($i >= $len) {
                break;
            }
            $neg = false;
            if ($q[$i] === '-' && $i + 1 < $len && !ctype_space($q[$i + 1])) {
                $neg = true;
                $i++;
            }
            $field = null;
            // champ: (lettres, chiffres, _ ) directement suivi de « : » et d'une valeur
            if (preg_match('/\G([\p{L}_]+):(?=\S)/u', $q, $m, 0, $i)) {
                $canon = self::canonicalField($m[1]);
                if ($canon !== null) {
                    $field = $canon;
                    $i += strlen($m[0]);
                }
            }
            if ($i < $len && $q[$i] === '"') {
                $end = strpos($q, '"', $i + 1);
                if ($end === false) {
                    $text = substr($q, $i + 1);
                    $i = $len;
                } else {
                    $text = substr($q, $i + 1, $end - $i - 1);
                    $i = $end + 1;
                }
            } else {
                $start = $i;
                while ($i < $len && !ctype_space($q[$i])) {
                    $i++;
                }
                $text = substr($q, $start, $i - $start);
            }
            $text = trim($text);
            if ($text !== '') {
                $terms[] = ['neg' => $neg, 'field' => $field, 'text' => $text];
            }
        }
        return $terms;
    }

    private static function canonicalField(string $name): ?string
    {
        $n = self::fold($name);
        foreach (self::FIELD_ALIASES as $canon => $aliases) {
            if (in_array($n, $aliases, true)) {
                return $canon;
            }
        }
        return null;
    }

    /**
     * Fragments SQL (à joindre par AND) et paramètres pour une requête texte.
     * @return array{0: string[], 1: array<string, string>}
     */
    public static function where(string $q, string $prefix = 'sq'): array
    {
        $where = [];
        $params = [];
        foreach (self::parse($q) as $i => $term) {
            $key = ":{$prefix}{$i}";
            $params[$key] = '%' . strtr(self::fold($term['text']), ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']) . '%';
            $fields = $term['field'] !== null ? [$term['field']] : self::DEFAULT_FIELDS;
            $parts = array_map(fn($f) => self::fieldSql($f, $key), $fields);
            $sql = '(' . implode(' OR ', $parts) . ')';
            $where[] = $term['neg'] ? "NOT $sql" : $sql;
        }
        return [$where, $params];
    }

    private static function fieldSql(string $field, string $key): string
    {
        $like = "LIKE $key ESCAPE '\\'";
        switch ($field) {
            case 'title':
                return "cdx_fold(items.title) $like";
            case 'publisher':
                return "cdx_fold(items.publisher) $like";
            case 'file':
                return "(cdx_fold(items.filename) $like OR cdx_fold(items.path) $like)";
            case 'synopsis':
                return "cdx_fold(items.synopsis) $like";
            case 'series':
                return "items.series_id IN (SELECT id FROM series WHERE cdx_fold(name) $like)";
            case 'tag':
                return "EXISTS (SELECT 1 FROM item_tags it JOIN tags tg ON tg.id = it.tag_id WHERE it.item_id = items.id AND cdx_fold(tg.name) $like)";
            default:
                if (in_array($field, self::COMIC_COLUMNS, true)) {
                    $extra = $field === 'writer'
                        ? " OR EXISTS (SELECT 1 FROM ebook_details e WHERE e.item_id = items.id AND cdx_fold(e.author) $like)"
                        : '';
                    return "(EXISTS (SELECT 1 FROM comic_details d WHERE d.item_id = items.id AND cdx_fold(d.$field) $like)$extra)";
                }
                return '0';
        }
    }
}
