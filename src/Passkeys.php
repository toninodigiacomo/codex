<?php

declare(strict_types=1);

require_once __DIR__ . '/AuthStore.php';
require_once __DIR__ . '/WebAuthn.php';

/** Passkeys d'un compte : stockage, options envoyées au navigateur, vérification d'une utilisation. */
final class Passkeys
{
    public const MAX_PER_USER = 10;

    /** @return list<array<string,mixed>> */
    public static function forUser(int $uid): array
    {
        $stmt = AuthStore::pdo()->prepare('SELECT * FROM webauthn_credentials WHERE user_id = ? ORDER BY id');
        $stmt->execute([$uid]);
        return $stmt->fetchAll();
    }

    public static function count(int $uid): int
    {
        $stmt = AuthStore::pdo()->prepare('SELECT COUNT(*) FROM webauthn_credentials WHERE user_id = ?');
        $stmt->execute([$uid]);
        return (int) $stmt->fetchColumn();
    }

    /** @return list<array<string,mixed>> */
    public static function describe(int $uid): array
    {
        return array_map(static fn($r) => [
            'id' => (int) $r['id'],
            'label' => $r['label'],
            'created_at' => gmdate('c', (int) $r['created_at']),
            'last_used_at' => $r['last_used_at'] !== null ? gmdate('c', (int) $r['last_used_at']) : null,
        ], self::forUser($uid));
    }

    /** Options de lecture (connexion, second facteur, confirmation) telles que le navigateur les attend. */
    public static function requestOptions(string $purpose, array $credentials): array
    {
        return [
            'challenge' => WebAuthn::challenge($purpose),
            'rpId' => WebAuthn::rpId(),
            'timeout' => 120000,
            'userVerification' => 'required',
            'allowCredentials' => array_map(static fn($c) => [
                'type' => 'public-key',
                'id' => $c['credential_id'],
                'transports' => $c['transports'] ? explode(',', (string) $c['transports']) : [],
            ], $credentials),
        ];
    }

    public static function creationOptions(array $user): array
    {
        $existing = self::forUser((int) $user['id']);
        if (count($existing) >= self::MAX_PER_USER) {
            throw new InvalidArgumentException('too_many_passkeys');
        }
        return [
            'challenge' => WebAuthn::challenge('register'),
            'rp' => ['id' => WebAuthn::rpId(), 'name' => 'Codex'],
            'user' => [
                'id' => AuthStore::b64url('codex-user-' . (int) $user['id']),
                'name' => (string) $user['username'],
                'displayName' => (string) $user['username'],
            ],
            'pubKeyCredParams' => array_map(static fn($a) => ['type' => 'public-key', 'alg' => $a], WebAuthn::algs()),
            'timeout' => 120000,
            'attestation' => 'none',
            'authenticatorSelection' => ['residentKey' => 'required', 'requireResidentKey' => true, 'userVerification' => 'required'],
            'excludeCredentials' => array_map(static fn($c) => ['type' => 'public-key', 'id' => $c['credential_id']], $existing),
        ];
    }

    public static function register(array $user, string $label, array $credential): void
    {
        $reg = WebAuthn::verifyRegistration((array) ($credential['response'] ?? []));
        $credId = AuthStore::b64url($reg['credential_id']);
        $pdo = AuthStore::pdo();
        $stmt = $pdo->prepare('SELECT id FROM webauthn_credentials WHERE credential_id = ?');
        $stmt->execute([$credId]);
        if ($stmt->fetch()) {
            throw new InvalidArgumentException('webauthn_exists');
        }
        $transports = array_values(array_intersect((array) ($credential['response']['transports'] ?? []), ['usb', 'nfc', 'ble', 'internal', 'hybrid', 'smart-card']));
        $pdo->prepare(
            'INSERT INTO webauthn_credentials (user_id, credential_id, public_key, alg, sign_count, transports, label, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([(int) $user['id'], $credId, base64_encode($reg['public_key']), $reg['alg'], $reg['sign_count'], implode(',', $transports) ?: null, $label, time()]);
    }

    public static function delete(int $uid, int $id): bool
    {
        $stmt = AuthStore::pdo()->prepare('DELETE FROM webauthn_credentials WHERE id = ? AND user_id = ?');
        $stmt->execute([$id, $uid]);
        return $stmt->rowCount() === 1;
    }

    /**
     * Vérifie une assertion pour une cérémonie donnée et enregistre l'utilisation.
     * @param ?int $uid limite la recherche aux passkeys de cet utilisateur (second facteur, confirmation) ; null = connexion sans identifiant
     * @return array<string,mixed> la ligne de la passkey utilisée
     */
    public static function assertUse(string $purpose, array $credential, ?int $uid): array
    {
        $rawId = AuthStore::b64url(AuthStore::b64d((string) ($credential['rawId'] ?? '')));
        $pdo = AuthStore::pdo();
        $stmt = $pdo->prepare('SELECT * FROM webauthn_credentials WHERE credential_id = ?' . ($uid !== null ? ' AND user_id = ?' : ''));
        $stmt->execute($uid !== null ? [$rawId, $uid] : [$rawId]);
        $row = $stmt->fetch();
        if (!$row) {
            unset($_SESSION['webauthn']);
            throw new InvalidArgumentException('webauthn_unknown');
        }
        $row['public_key'] = (string) base64_decode((string) $row['public_key'], true);
        $count = WebAuthn::verifyAssertion($purpose, (array) ($credential['response'] ?? []), $row);
        $pdo->prepare('UPDATE webauthn_credentials SET sign_count = ?, last_used_at = ? WHERE id = ?')->execute([$count, time(), $row['id']]);
        return $row;
    }
}
