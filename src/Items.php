<?php

declare(strict_types=1);

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/Paths.php';
require_once __DIR__ . '/SearchQuery.php';

final class Items
{
    private const DETAIL_TABLES = [
        'comic' => ['comic_details', [
            'writer', 'penciller', 'inker', 'colorist', 'letterer',
            'cover_artist', 'editor', 'genre', 'characters', 'age_rating',
        ]],
        'ebook' => ['ebook_details', ['author', 'isbn', 'language']],
        'magazine' => ['magazine_details', ['issue_date', 'frequency']],
    ];

    private const BASE_FIELDS = [
        'title', 'path', 'format', 'cover_path', 'publisher',
        'library_id', 'series_id', 'issue_number', 'synopsis', 'metadata_checked_at',
        'file_size', 'file_mtime', 'filename',
    ];

    private const SORTABLE = ['title', 'added_at', 'issue_number', 'filename'];

    /**
     * issue_number is a REAL column, and SQLite keeps whatever it cannot turn into a number as TEXT: an empty string would sit
     * there as text — invisible in the form (it looks exactly like "no number"), yet not NULL, so sorted apart and flagged by the
     * consistency checks. Blank therefore means "no number" (NULL), numeric text becomes a number, and anything else is refused
     * rather than silently stored as text. One place for every write path (the form, the CBZ editor, the scanner).
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private static function normalizeFields(array $fields): array
    {
        if (array_key_exists('issue_number', $fields)) {
            $v = $fields['issue_number'];
            if (is_string($v)) {
                $v = trim($v);
            }
            if ($v === null || $v === '') {
                $fields['issue_number'] = null;
            } elseif ((is_int($v) || is_float($v) || (is_string($v) && is_numeric($v))) && is_finite((float) $v)) {
                $fields['issue_number'] = (float) $v;
            } else {
                throw new InvalidArgumentException('Le numéro doit être un nombre, ou rester vide.');
            }
        }
        return $fields;
    }

    public static function create(string $type, array $fields): int
    {
        $fields = self::normalizeFields($fields);
        if (!in_array($type, ['comic', 'ebook', 'magazine', 'other'], true)) {
            throw new InvalidArgumentException("Type d'item invalide : $type");
        }
        if (trim((string) ($fields['title'] ?? '')) === '') {
            throw new InvalidArgumentException('Le titre est requis');
        }
        if (trim((string) ($fields['path'] ?? '')) === '') {
            throw new InvalidArgumentException('Le chemin du fichier est requis');
        }

        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            $cols = self::BASE_FIELDS;
            $stmt = $pdo->prepare(
                'INSERT INTO items (type, ' . implode(', ', $cols) . ')
                 VALUES (:type, ' . implode(', ', array_map(fn($c) => ":$c", $cols)) . ')'
            );
            $params = [':type' => $type];
            foreach ($cols as $c) {
                $params[":$c"] = $fields[$c] ?? null;
            }
            $stmt->execute($params);
            $id = (int) $pdo->lastInsertId();

            self::upsertDetails($pdo, $type, $id, $fields);

            $pdo->commit();
            return $id;
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    public static function update(int $id, array $fields): void
    {
        $pdo = Database::connection();
        $existing = self::find($id);
        if (!$existing) {
            throw new RuntimeException("Item #$id introuvable");
        }
        $fields = self::normalizeFields($fields);

        $pdo->beginTransaction();
        try {
            $sets = [];
            $params = [':id' => $id];
            foreach (self::BASE_FIELDS as $c) {
                if (array_key_exists($c, $fields)) {
                    $sets[] = "$c = :$c";
                    $params[":$c"] = $fields[$c];
                }
            }
            if ($sets) {
                $stmt = $pdo->prepare('UPDATE items SET ' . implode(', ', $sets) . ' WHERE id = :id');
                $stmt->execute($params);
            }

            self::upsertDetails($pdo, $existing['type'], $id, $fields);

            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /** Also removes this item's own cover file, if it has one — {id}.* in public/assets/covers/, the same glob ItemEnrichment::extractAndSaveCover() already uses when replacing one. Every deletion path (a single item, orphan cleanup, the exclude-pattern/wrong-format cleanups) goes through this one method, so fixing it here covers all of them at once rather than needing the same cleanup repeated at each call site. */
    public static function delete(int $id): void
    {
        $coverDir = realpath(__DIR__ . '/../public/assets/covers');
        if ($coverDir !== false) {
            foreach (glob($coverDir . '/' . $id . '.*') ?: [] as $old) {
                @unlink($old);
            }
        }
        $stmt = Database::connection()->prepare('DELETE FROM items WHERE id = ?');
        $stmt->execute([$id]);
    }

    public static function find(int $id): ?array
    {
        $pdo = Database::connection();
        $stmt = $pdo->prepare(
            'SELECT items.*, libraries.name AS library_name, series.name AS series_name
             FROM items
             LEFT JOIN libraries ON libraries.id = items.library_id
             LEFT JOIN series ON series.id = items.series_id
             WHERE items.id = ?'
        );
        $stmt->execute([$id]);
        $item = $stmt->fetch();
        if (!$item) {
            return null;
        }
        $item['details'] = self::fetchDetails($pdo, $item['type'], $id);
        $item['tags'] = self::tagsFor($pdo, $id);
        // The admin console's item page shows this so an admin can find the
        // file on disk without having to reconstruct it themselves from the
        // library's own mount path + this item's path (relative — see
        // README's "Where the actual files live"). Not returned by
        // Items::search() — only worth computing for the one-item detail
        // view, not every row of a browsing grid.
        $item['absolute_path'] = Paths::resolve((string) $item['path']);
        return $item;
    }

    /**
     * @param array{type?:string,library_id?:int,series_id?:int,tag_id?:int,query?:string,format?:string,no_cover?:bool,no_series?:bool,no_number?:bool,no_synopsis?:bool} $filters
     * @return array{items: array<int, array>, total: int}
     */
    public static function search(
        array $filters = [],
        string $sort = 'title',
        string $dir = 'ASC',
        int $limit = 50,
        int $offset = 0
    ): array {
        $pdo = Database::connection();
        [$where, $params] = self::buildWhere($filters);
        $sortCol = in_array($sort, self::SORTABLE, true) ? "items.$sort" : 'items.title';
        $dirSql = strtoupper($dir) === 'DESC' ? 'DESC' : 'ASC';

        $whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';

        $countStmt = $pdo->prepare("SELECT COUNT(*) FROM items$whereSql");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $stmt = $pdo->prepare(
            "SELECT items.*, libraries.name AS library_name, series.name AS series_name
             FROM items
             LEFT JOIN libraries ON libraries.id = items.library_id
             LEFT JOIN series ON series.id = items.series_id
             $whereSql
             ORDER BY $sortCol $dirSql, items.title ASC LIMIT :limit OFFSET :offset"
        );
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        return ['items' => $stmt->fetchAll(), 'total' => $total];
    }

    public static function setTags(int $itemId, array $tagIds): void
    {
        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            $pdo->prepare('DELETE FROM item_tags WHERE item_id = ?')->execute([$itemId]);
            $stmt = $pdo->prepare('INSERT OR IGNORE INTO item_tags (item_id, tag_id) VALUES (?, ?)');
            foreach (array_unique($tagIds) as $tagId) {
                $stmt->execute([$itemId, $tagId]);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    private static function tagsFor(PDO $pdo, int $itemId): array
    {
        $stmt = $pdo->prepare(
            'SELECT tags.* FROM tags
             JOIN item_tags ON item_tags.tag_id = tags.id
             WHERE item_tags.item_id = ?
             ORDER BY tags.name'
        );
        $stmt->execute([$itemId]);
        return $stmt->fetchAll();
    }

    private static function fetchDetails(PDO $pdo, string $type, int $itemId): ?array
    {
        if (!isset(self::DETAIL_TABLES[$type])) {
            return null;
        }
        [$table] = self::DETAIL_TABLES[$type];
        $stmt = $pdo->prepare("SELECT * FROM $table WHERE item_id = ?");
        $stmt->execute([$itemId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    private static function upsertDetails(PDO $pdo, string $type, int $itemId, array $fields): void
    {
        if (!isset(self::DETAIL_TABLES[$type])) {
            return;
        }
        [$table, $cols] = self::DETAIL_TABLES[$type];
        $present = array_values(array_filter($cols, fn($c) => array_key_exists($c, $fields)));
        if (!$present) {
            return;
        }
        $colList = implode(', ', $present);
        $placeholders = implode(', ', array_map(fn($c) => ":$c", $present));
        $updateList = implode(', ', array_map(fn($c) => "$c = excluded.$c", $present));
        $sql = "INSERT INTO $table (item_id, $colList) VALUES (:item_id, $placeholders)
                ON CONFLICT(item_id) DO UPDATE SET $updateList";
        $stmt = $pdo->prepare($sql);
        $params = [':item_id' => $itemId];
        foreach ($present as $c) {
            $params[":$c"] = $fields[$c];
        }
        $stmt->execute($params);
    }

    private static function buildWhere(array $filters): array
    {
        $where = [];
        $params = [];
        // Unconditional: an item with no library — orphaned by a library
        // deletion (see Libraries::delete()) — has no permission scope to
        // check against, so a restricted reader must never see it just
        // because nothing else filtered it out. The admin's dedicated
        // orphaned-items cleanup queries library_id IS NULL directly and
        // bypasses this method entirely, which is the only legitimate way
        // to still find one.
        $where[] = 'items.library_id IS NOT NULL';
        if (!empty($filters['type'])) {
            $where[] = 'items.type = :type';
            $params[':type'] = $filters['type'];
        }
        if (!empty($filters['library_id'])) {
            $where[] = 'items.library_id = :library_id';
            $params[':library_id'] = $filters['library_id'];
        }
        if (!empty($filters['library_ids']) && is_array($filters['library_ids'])) {
            $placeholders = [];
            foreach (array_values($filters['library_ids']) as $i => $libId) {
                $key = ":lib$i";
                $placeholders[] = $key;
                $params[$key] = (int) $libId;
            }
            $where[] = 'items.library_id IN (' . implode(',', $placeholders) . ')';
        }
        if (!empty($filters['series_id'])) {
            $where[] = 'items.series_id = :series_id';
            $params[':series_id'] = $filters['series_id'];
        }
        if (!empty($filters['tag_id'])) {
            $where[] = 'items.id IN (SELECT item_id FROM item_tags WHERE tag_id = :tag_id)';
            $params[':tag_id'] = $filters['tag_id'];
        }
        if (!empty($filters['favorites_for_user'])) {
            $where[] = 'items.id IN (SELECT item_id FROM favorites WHERE user_id = :fav_user)';
            $params[':fav_user'] = $filters['favorites_for_user'];
        }
        if (!empty($filters['query'])) {
            // Moteur partagé (champ simple, recherche avancée, lecteur) : voir SearchQuery pour la syntaxe.
            SearchQuery::register(Database::connection());
            [$qWhere, $qParams] = SearchQuery::where((string) $filters['query']);
            foreach ($qWhere as $w) {
                $where[] = $w;
            }
            $params += $qParams;
        }
        if (!empty($filters['format'])) {
            $where[] = 'LOWER(items.format) = :format';
            $params[':format'] = strtolower((string) $filters['format']);
        }
        if (!empty($filters['no_cover'])) {
            $where[] = "(items.cover_path IS NULL OR items.cover_path = '')";
        }
        if (!empty($filters['no_series'])) {
            $where[] = 'items.series_id IS NULL';
        }
        if (!empty($filters['no_number'])) {
            $where[] = 'items.issue_number IS NULL';
        }
        if (!empty($filters['no_synopsis'])) {
            $where[] = "(items.synopsis IS NULL OR TRIM(items.synopsis) = '')";
        }
        if (isset($filters['ids']) && is_array($filters['ids'])) {
            if (!$filters['ids']) {
                $where[] = '0 = 1'; // an empty explicit id list means "match nothing", not "no filter"
            } else {
                $placeholders = [];
                foreach (array_values($filters['ids']) as $i => $itemId) {
                    $key = ":iid$i";
                    $placeholders[] = $key;
                    $params[$key] = (int) $itemId;
                }
                $where[] = 'items.id IN (' . implode(',', $placeholders) . ')';
            }
        }
        return [$where, $params];
    }
}
