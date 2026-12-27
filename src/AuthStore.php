<?php

declare(strict_types=1);

require_once __DIR__ . '/Database.php';

/**
 * Tables et petits utilitaires partagés par l'authentification forte (appareils de confiance, passkeys).
 * Les tables sont créées à la première utilisation (CREATE TABLE IF NOT EXISTS) : pas de migration à lancer,
 * et une installation qui n'utilise ni l'un ni l'autre n'est pas modifiée.
 */
final class AuthStore
{
    private static bool $ready = false;

    public static function pdo(): PDO
    {
        $pdo = Database::connection();
        if (!self::$ready) {
            $pdo->exec(
                'CREATE TABLE IF NOT EXISTS trusted_devices (
                   id INTEGER PRIMARY KEY,
                   user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                   token_hash TEXT NOT NULL UNIQUE,
                   prev_token_hash TEXT,
                   prev_valid_until INTEGER,
                   label TEXT,
                   user_agent TEXT,
                   ua_family TEXT NOT NULL,
                   pw_fp TEXT NOT NULL,
                   created_at INTEGER NOT NULL,
                   last_used_at INTEGER NOT NULL,
                   expires_at INTEGER NOT NULL,
                   absolute_expires_at INTEGER NOT NULL
                 );
                 CREATE INDEX IF NOT EXISTS idx_trusted_devices_user ON trusted_devices(user_id);
                 CREATE TABLE IF NOT EXISTS webauthn_credentials (
                   id INTEGER PRIMARY KEY,
                   user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                   credential_id TEXT NOT NULL UNIQUE,
                   public_key TEXT NOT NULL,
                   alg INTEGER NOT NULL,
                   sign_count INTEGER NOT NULL DEFAULT 0,
                   transports TEXT,
                   label TEXT NOT NULL,
                   created_at INTEGER NOT NULL,
                   last_used_at INTEGER
                 );
                 CREATE INDEX IF NOT EXISTS idx_webauthn_user ON webauthn_credentials(user_id);'
            );
            self::$ready = true;
        }
        return $pdo;
    }

    public static function b64url(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    /** Décodage strict : une entrée qui n'est pas du base64url valide est refusée. */
    public static function b64d(string $s): string
    {
        if (!preg_match('/^[A-Za-z0-9_-]*$/', $s)) {
            throw new InvalidArgumentException('webauthn_invalid');
        }
        $d = base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4), true);
        if ($d === false) {
            throw new InvalidArgumentException('webauthn_invalid');
        }
        return $d;
    }

    public static function cookieSecure(): bool
    {
        return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    }

    /** Empreinte du mot de passe courant : un changement de mot de passe invalide tous les appareils de confiance. */
    public static function passwordFingerprint(array $user): string
    {
        return hash('sha256', 'codex-pw|' . (string) ($user['password_hash'] ?? ''));
    }
}
