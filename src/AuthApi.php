<?php

declare(strict_types=1);

require_once __DIR__ . '/Auth.php';

/**
 * Routes /api/auth/* : passkeys (connexion, second facteur, gestion), confirmation des actions sensibles, appareils de confiance.
 * Appelée par api/index.php, qui fournit respond() et bodyJson(). Les routes de connexion sont ouvertes (pas de session
 * authentifiée) mais ne répondent qu'avec les protections de Auth (verrouillage par IP, état « en attente » de 10 minutes).
 */
final class AuthApi
{
    private static function fail(string $code, int $http = 400): void
    {
        respond($http, ['error' => $code, 'code' => $code]);
    }

    private static function landing(): string
    {
        return Auth::isAdmin() ? '/admin.php' : '/library.php';
    }

    public static function handle(?string $route, ?string $third, string $method): void
    {
        $body = $method === 'POST' ? bodyJson() : [];
        switch ($route) {
            // ---- connexion (avant session) ----
            case 'passkey-options':
                if ($method !== 'POST') { self::fail('method', 405); }
                if (!WebAuthn::usableHere()) { self::fail('passkey_unavailable'); }
                $opts = Auth::passkeyLoginOptions();
                $opts === null ? self::fail('locked', 429) : respond(200, $opts);
                // no break: respond() sortit
            case 'passkey-login':
                if ($method !== 'POST') { self::fail('method', 405); }
                if (Auth::loginWithPasskey((array) ($body['credential'] ?? []), !empty($body['remember']))) {
                    respond(200, ['redirect' => self::landing()]);
                }
                self::fail('invalid_credentials', 401);
            case 'mfa-passkey-options':
                if ($method !== 'POST') { self::fail('method', 405); }
                $opts = Auth::pendingPasskeyOptions();
                $opts === null ? self::fail('no_pending_step', 409) : respond(200, $opts);
            case 'mfa-passkey':
                if ($method !== 'POST') { self::fail('method', 405); }
                if (Auth::completePendingWithPasskey((array) ($body['credential'] ?? []))) {
                    respond(200, ['redirect' => self::landing()]);
                }
                self::fail('invalid_credentials', 401);

            // ---- confirmation des actions sensibles (session ouverte) ----
            case 'reauth-options':
                Auth::requireLoginApi();
                $opts = Auth::reauthPasskeyOptions();
                respond(200, ['has_passkeys' => $opts !== null && $opts['allowCredentials'] !== [], 'options' => $opts]);
            case 'reauth':
                Auth::requireLoginApi();
                if ($method !== 'POST') { self::fail('method', 405); }
                $ok = isset($body['credential'])
                    ? Auth::reauthWithPasskey((array) $body['credential'])
                    : Auth::reauthWithPassword((string) ($body['password'] ?? ''));
                $ok ? respond(200, ['ok' => true]) : self::fail('invalid_credentials', 401);

            // ---- gestion des passkeys ----
            case 'passkeys':
                Auth::requireLoginApi();
                $me = Auth::currentUser();
                $uid = (int) $me['id'];
                if ($method === 'GET') {
                    respond(200, ['passkeys' => Passkeys::describe($uid), 'usable' => WebAuthn::usableHere(), 'max' => Passkeys::MAX_PER_USER]);
                }
                Auth::requireStrong();
                if ($method === 'POST') {
                    $user = Database::connection()->prepare('SELECT * FROM users WHERE id = ?');
                    $user->execute([$uid]);
                    $row = $user->fetch();
                    try {
                        if (!WebAuthn::usableHere()) { self::fail('passkey_unavailable'); }
                        if (!isset($body['credential'])) {
                            respond(200, Passkeys::creationOptions($row));
                        }
                        $label = trim((string) ($body['label'] ?? ''));
                        if ($label === '' || mb_strlen($label) > 100 || preg_match('/[\x00-\x1f]/', $label)) { self::fail('invalid_label'); }
                        Passkeys::register($row, $label, (array) $body['credential']);
                        respond(200, ['ok' => true]);
                    } catch (InvalidArgumentException $e) {
                        self::fail($e->getMessage());
                    }
                }
                if ($method === 'DELETE' && ctype_digit((string) $third)) {
                    Passkeys::delete($uid, (int) $third) ? respond(200, ['ok' => true]) : self::fail('not_found', 404);
                }
                self::fail('method', 405);

            // ---- appareils de confiance ----
            case 'devices':
                Auth::requireLoginApi();
                $me = Auth::currentUser();
                $uid = (int) $me['id'];
                if ($method === 'GET') {
                    respond(200, ['devices' => TrustedDevices::list($uid)]);
                }
                Auth::requireStrong();
                if ($method === 'DELETE' && $third !== null && ctype_digit($third)) {
                    TrustedDevices::revoke($uid, (int) $third) ? respond(200, ['ok' => true]) : self::fail('not_found', 404);
                }
                if ($method === 'DELETE' && $third === null) {
                    TrustedDevices::revokeAll($uid);
                    respond(200, ['ok' => true]);
                }
                self::fail('method', 405);
        }
        self::fail('not_found', 404);
    }
}
