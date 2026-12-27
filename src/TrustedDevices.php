<?php

declare(strict_types=1);

require_once __DIR__ . '/AuthStore.php';

/**
 * Appareils de confiance : sur un navigateur de confiance, plus de mot de passe ni de second facteur pendant 30 jours
 * glissants, 90 jours au maximum (ensuite, tout est redemandé). Même principe que Hubble.
 *
 * Le cookie contient un jeton aléatoire (256 bits) renouvelé à chaque utilisation ; la base ne garde que son empreinte
 * SHA-256. La « famille » du navigateur et du système (Chrome/macOS…) sert de signal d'anomalie : si elle change,
 * l'appareil est révoqué ; une simple mise à jour de version ne déclenche rien. Un changement de mot de passe révoque
 * tous les appareils du compte. Une session ouverte ainsi n'est PAS « forte » : les actions sensibles redemandent
 * le mot de passe ou une passkey.
 */
final class TrustedDevices
{
    public const COOKIE = 'codex_td';
    private const SLIDING = 30 * 86400;
    private const ABSOLUTE = 90 * 86400;
    private const GRACE = 60; // l'ancien jeton reste valable une minute : onglets et requêtes parallèles

    public static function uaFamily(string $ua): string
    {
        $browser = match (true) {
            str_contains($ua, 'Firefox/') || str_contains($ua, 'FxiOS/') => 'Firefox',
            str_contains($ua, 'Edg/') || str_contains($ua, 'EdgA/') || str_contains($ua, 'EdgiOS/') => 'Edge',
            str_contains($ua, 'OPR/') => 'Opera',
            str_contains($ua, 'Chrome/') || str_contains($ua, 'CriOS/') => 'Chrome',
            str_contains($ua, 'Safari/') => 'Safari',
            default => 'Other',
        };
        $os = match (true) {
            str_contains($ua, 'iPhone') || str_contains($ua, 'iPad') => 'iOS',
            str_contains($ua, 'Android') => 'Android',
            str_contains($ua, 'Windows') => 'Windows',
            str_contains($ua, 'Mac OS X') || str_contains($ua, 'Macintosh') => 'macOS',
            str_contains($ua, 'Linux') => 'Linux',
            default => 'Other',
        };
        return "$browser/$os";
    }

    private static function ua(): string
    {
        return substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 300);
    }

    private static function setCookie(string $value, int $expires): void
    {
        setcookie(self::COOKIE, $value, [
            'expires' => $expires,
            'path' => '/',
            'httponly' => true,
            'samesite' => 'Strict',
            'secure' => AuthStore::cookieSecure(),
        ]);
        if ($value === '') {
            unset($_COOKIE[self::COOKIE]);
        } else {
            $_COOKIE[self::COOKIE] = $value;
        }
    }

    public static function create(array $user): void
    {
        $token = random_bytes(32);
        $now = time();
        $ua = self::ua();
        $family = self::uaFamily($ua);
        AuthStore::pdo()->prepare(
            'INSERT INTO trusted_devices (user_id, token_hash, label, user_agent, ua_family, pw_fp, created_at, last_used_at, expires_at, absolute_expires_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            (int) $user['id'], hash('sha256', $token), str_replace('/', ' — ', $family), $ua, $family,
            AuthStore::passwordFingerprint($user), $now, $now, $now + self::SLIDING, $now + self::ABSOLUTE,
        ]);
        self::setCookie(AuthStore::b64url($token), $now + self::ABSOLUTE);
    }

    private static function parseCookie(): ?string
    {
        $raw = $_COOKIE[self::COOKIE] ?? '';
        if (!is_string($raw) || preg_match('/^[A-Za-z0-9_-]{43}$/', $raw) !== 1) {
            return null;
        }
        $bin = base64_decode(strtr($raw, '-_', '+/') . '=', true);
        return $bin === false ? null : $bin;
    }

    /**
     * Ligne valide de l'appareil du cookie (éventuellement pour un utilisateur précis), sinon null.
     * Révoque l'appareil si le mot de passe a changé ou si la famille de navigateur n'est plus la même.
     * @return array<string,mixed>|null
     */
    private static function findRow(?int $uid): ?array
    {
        $token = self::parseCookie();
        if ($token === null) {
            return null;
        }
        $h = hash('sha256', $token);
        $now = time();
        $pdo = AuthStore::pdo();
        $stmt = $pdo->prepare(
            'SELECT d.*, u.password_hash, u.status AS user_status, u.username, u.role
             FROM trusted_devices d JOIN users u ON u.id = d.user_id
             WHERE d.expires_at > ? AND d.absolute_expires_at > ?
               AND (d.token_hash = ? OR (d.prev_token_hash = ? AND d.prev_valid_until > ?))'
            . ($uid !== null ? ' AND d.user_id = ?' : '')
        );
        $stmt->execute($uid !== null ? [$now, $now, $h, $h, $now, $uid] : [$now, $now, $h, $h, $now]);
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }
        if ($row['user_status'] !== 'active'
            || !hash_equals((string) $row['pw_fp'], AuthStore::passwordFingerprint($row))
            || $row['ua_family'] !== self::uaFamily(self::ua())) {
            $pdo->prepare('DELETE FROM trusted_devices WHERE id = ?')->execute([$row['id']]);
            return null;
        }
        $row['_token_hash'] = $h;
        return $row;
    }

    /** Renouvelle le jeton d'un appareil utilisé (fenêtre glissante, plafonnée à l'échéance absolue). */
    private static function rotate(array $row): void
    {
        if (!hash_equals((string) $row['token_hash'], (string) $row['_token_hash'])) {
            return; // ancien jeton dans le délai de grâce : un autre onglet l'a déjà renouvelé
        }
        $new = random_bytes(32);
        $now = time();
        $absolute = (int) $row['absolute_expires_at'];
        AuthStore::pdo()->prepare(
            'UPDATE trusted_devices SET token_hash = ?, prev_token_hash = ?, prev_valid_until = ?, last_used_at = ?, expires_at = ?, user_agent = ? WHERE id = ?'
        )->execute([hash('sha256', $new), $row['_token_hash'], $now + self::GRACE, $now, min($now + self::SLIDING, $absolute), self::ua(), $row['id']]);
        self::setCookie(AuthStore::b64url($new), $absolute);
    }

    /**
     * Ouvre une session à partir du seul cookie.
     * @return array<string,mixed>|null la ligne de l'utilisateur
     */
    public static function resume(): ?array
    {
        $row = self::findRow(null);
        if ($row === null) {
            return null;
        }
        $stmt = AuthStore::pdo()->prepare('SELECT * FROM users WHERE id = ?');
        $stmt->execute([$row['user_id']]);
        $user = $stmt->fetch();
        if (!$user || $user['status'] !== 'active') {
            return null;
        }
        self::rotate($row);
        return $user;
    }

    /** Connexion par mot de passe sur un appareil de confiance : le second facteur est sauté. */
    public static function validateAndRotate(array $user): bool
    {
        $row = self::findRow((int) $user['id']);
        if ($row === null) {
            return false;
        }
        self::rotate($row);
        return true;
    }

    /** Déconnexion : l'appareil est oublié, mot de passe et second facteur seront redemandés. */
    public static function forgetCurrent(): void
    {
        $token = self::parseCookie();
        if ($token !== null) {
            $h = hash('sha256', $token);
            AuthStore::pdo()->prepare('DELETE FROM trusted_devices WHERE token_hash = ? OR prev_token_hash = ?')->execute([$h, $h]);
        }
        self::setCookie('', time() - 42000);
    }

    /** @return list<array<string,mixed>> */
    public static function list(int $uid): array
    {
        $token = self::parseCookie();
        $ch = $token !== null ? hash('sha256', $token) : '';
        $stmt = AuthStore::pdo()->prepare(
            'SELECT id, token_hash, label, created_at, last_used_at, expires_at, absolute_expires_at
             FROM trusted_devices WHERE user_id = ? AND absolute_expires_at > ? ORDER BY last_used_at DESC'
        );
        $stmt->execute([$uid, time()]);
        return array_map(static fn($r) => [
            'id' => (int) $r['id'],
            'label' => $r['label'],
            'created_at' => gmdate('c', (int) $r['created_at']),
            'last_used_at' => gmdate('c', (int) $r['last_used_at']),
            'expires_at' => gmdate('c', min((int) $r['expires_at'], (int) $r['absolute_expires_at'])),
            'current' => $ch !== '' && hash_equals((string) $r['token_hash'], $ch),
        ], $stmt->fetchAll());
    }

    public static function revoke(int $uid, int $id): bool
    {
        $stmt = AuthStore::pdo()->prepare('DELETE FROM trusted_devices WHERE id = ? AND user_id = ?');
        $stmt->execute([$id, $uid]);
        return $stmt->rowCount() === 1;
    }

    public static function revokeAll(int $uid): void
    {
        AuthStore::pdo()->prepare('DELETE FROM trusted_devices WHERE user_id = ?')->execute([$uid]);
    }

    public static function hasCookie(): bool
    {
        return self::parseCookie() !== null;
    }
}
