<?php

declare(strict_types=1);

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/Settings.php';
require_once __DIR__ . '/AppLog.php';

/**
 * Read-only summary for external programs (dashboards such as Hubble, monitoring…):
 *   GET /api/summary?lang=fr     (alias /api/hubble, same answer)
 *   header  X-API-Key: <key>   or   Authorization: Bearer <key>     key = Settings::externalReadToken()
 *
 * Answer format ("Hubble contract", usable by any client):
 *   {"status": "ok|warn|error", "badge": null, "kpis": [{"key", "label", "value", "unit"?, "state"?}]}
 *
 * Aggregates only — no titles, file names, user names or e-mails ever leave
 * through this route. It has its own key (like sync and backup) so a leak
 * only exposes these counters.
 */
final class ExternalSummary
{
    private const LABELS = [
        'fr' => ['items' => 'Éléments', 'libraries' => 'Bibliothèques', 'users' => 'Utilisateurs',
                 'no_meta' => 'Sans métadonnées', 'no_cover' => 'Sans couverture', 'running' => 'Scans en cours',
                 'failed' => 'Scans en erreur', 'db' => 'Base de données'],
        'en' => ['items' => 'Items', 'libraries' => 'Libraries', 'users' => 'Users',
                 'no_meta' => 'Missing metadata', 'no_cover' => 'Missing cover', 'running' => 'Scans running',
                 'failed' => 'Failed scans', 'db' => 'Database'],
    ];

    public static function handle(string $method): never
    {
        $key = (string) ($_SERVER['HTTP_X_API_KEY'] ?? '');
        if ($key === '' && preg_match('/^Bearer\s+(\S+)$/i', (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? ''), $m)) {
            $key = $m[1];
        }
        if ($method !== 'GET') {
            self::out(405, ['error' => 'method_not_allowed']);
        }
        if ($key === '' || !hash_equals(Settings::externalReadToken(), $key)) {
            self::out(403, ['error' => 'forbidden']);
        }
        $lang = ($_GET['lang'] ?? 'fr') === 'en' ? 'en' : 'fr';
        $l = self::LABELS[$lang];

        $pdo = Database::connection();
        $n = static fn(string $sql): int => (int) $pdo->query($sql)->fetchColumn();
        $running = $n("SELECT COUNT(*) FROM library_jobs WHERE status = 'running'");
        $failed = $n("SELECT COUNT(*) FROM library_jobs WHERE status = 'error'");
        $dbPath = realpath(__DIR__ . '/../data/codex.sqlite');

        self::out(200, [
            'status' => $failed > 0 ? 'error' : 'ok',
            'kpis' => [
                ['key' => 'items', 'label' => $l['items'], 'value' => $n('SELECT COUNT(*) FROM items')],
                ['key' => 'libraries', 'label' => $l['libraries'], 'value' => $n('SELECT COUNT(*) FROM libraries')],
                ['key' => 'users', 'label' => $l['users'], 'value' => $n("SELECT COUNT(*) FROM users WHERE status = 'active'")],
                ['key' => 'no_meta', 'label' => $l['no_meta'], 'value' => $n('SELECT COUNT(*) FROM items WHERE metadata_checked_at IS NULL')],
                ['key' => 'no_cover', 'label' => $l['no_cover'], 'value' => $n('SELECT COUNT(*) FROM items WHERE cover_path IS NULL')],
                ['key' => 'running', 'label' => $l['running'], 'value' => $running, 'state' => $running > 0 ? 'ok' : null],
                ['key' => 'failed', 'label' => $l['failed'], 'value' => $failed, 'state' => $failed > 0 ? 'error' : null],
                ['key' => 'db', 'label' => $l['db'], 'value' => $dbPath ? (@filesize($dbPath) ?: 0) : 0, 'unit' => 'bytes'],
            ],
        ]);
    }

    private static function out(int $code, array $data): never
    {
        AppLog::logRequest($_SERVER['REQUEST_METHOD'] ?? '?', $_SERVER['REQUEST_URI'] ?? '?', $code);
        http_response_code($code);
        header('Cache-Control: no-store');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
}
