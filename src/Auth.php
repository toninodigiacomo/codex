<?php

declare(strict_types=1);

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/Totp.php';
require_once __DIR__ . '/Settings.php';
require_once __DIR__ . '/AuthStore.php';
require_once __DIR__ . '/TrustedDevices.php';
require_once __DIR__ . '/Passkeys.php';

final class Auth
{
    private const MAX_ATTEMPTS = 5;
    private const LOCKOUT_SECONDS = 900; // 15 minutes
    private const SESSION_TTL = 3600; // 1 hour of inactivity
    private const REMEMBER_COOKIE = 'codex_remember'; // ancien cookie « se souvenir de moi » : lu une dernière fois pour migrer vers un appareil de confiance
    /** Les actions sensibles (administration, sécurité du compte) exigent un mot de passe ou une passkey donné depuis moins de 30 minutes (fenêtre glissante). */
    private const STRONG_WINDOW = 1800;
    private const PENDING_TTL = 600; // temps laissé pour le second écran

    public static function bootSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'httponly' => true,
            'samesite' => 'Strict',
            'secure' => self::cookieSecure(),
        ]);
        session_name('codex_session');
        session_start();

        // idle timeout — clears the PHP session only; a valid "remember me"
        // cookie must still be able to silently re-authenticate afterward.
        if (isset($_SESSION['last_seen']) && (time() - $_SESSION['last_seen']) > self::SESSION_TTL) {
            $_SESSION = [];
            session_regenerate_id(true);
        }
        $_SESSION['last_seen'] = time();

        if (isset($_SESSION['pending_login']) && time() - (int) $_SESSION['pending_login']['ts'] > self::PENDING_TTL) {
            unset($_SESSION['pending_login']);
        }

        if (!self::isLoggedIn()) {
            self::tryTrustedLogin();
        }
    }

    private static function cookieSecure(): bool
    {
        return AuthStore::cookieSecure();
    }

    public static function isSetupComplete(): bool
    {
        $stmt = Database::connection()->query('SELECT COUNT(*) FROM users');
        return ((int) $stmt->fetchColumn()) > 0;
    }

    public static function completeSetup(string $username, string $password, string $totpSecret): void
    {
        $stmt = Database::connection()->prepare(
            "INSERT INTO users (username, password_hash, role, status, totp_secret) VALUES (?, ?, 'admin', 'active', ?)"
        );
        $stmt->execute([$username, password_hash($password, PASSWORD_DEFAULT), $totpSecret]);
    }

    private static function loadUserByUsername(string $username): ?array
    {
        // Case-insensitive on purpose: "Admin" vs "admin" is a classic
        // login footgun, not a security boundary worth enforcing here.
        $stmt = Database::connection()->prepare('SELECT * FROM users WHERE username = ? COLLATE NOCASE');
        $stmt->execute([$username]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    private static function loadUserById(int $id): ?array
    {
        $stmt = Database::connection()->prepare('SELECT * FROM users WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public static function isLoggedIn(): bool
    {
        return !empty($_SESSION['authenticated']);
    }

    public static function requireLogin(): void
    {
        if (!self::isLoggedIn()) {
            header('Location: /login.php');
            exit;
        }
    }

    /**
     * For the reader-facing pages (library, item detail): admins don't
     * browse the collection, they administer it — send them to the admin
     * console instead of the catalog rather than letting them in.
     */
    public static function requireReaderPage(): void
    {
        self::requireLogin();
        if (self::isAdmin()) {
            header('Location: /admin.php');
            exit;
        }
    }

    public static function isAdmin(): bool
    {
        return self::isLoggedIn() && ($_SESSION['role'] ?? null) === 'admin';
    }

    public static function requireAdmin(): void
    {
        self::requireLogin();
        if (!self::isAdmin()) {
            http_response_code(403);
            echo 'Accès réservé aux administrateurs.';
            exit;
        }
    }

    public static function requireAdminApi(): void
    {
        self::requireLoginApi();
        if (!self::isAdmin()) {
            http_response_code(403);
            header('Content-Type: application/json');
            echo json_encode(['error' => 'Accès réservé aux administrateurs']);
            exit;
        }
        self::requireStrong();
    }

    // ---------- session « forte » (confirmation des actions sensibles) ----------

    /** Ouverte avec le mot de passe ou une passkey depuis moins de 30 minutes (et non par le seul cookie d'appareil de confiance). */
    public static function isStrong(): bool
    {
        return self::isLoggedIn() && time() - (int) ($_SESSION['strong_at'] ?? 0) <= self::STRONG_WINDOW;
    }

    public static function markStrong(): void
    {
        $_SESSION['strong_at'] = time();
    }

    /**
     * Pour une API sensible : répond 403 « reauth_required » si la session n'est pas forte — le navigateur ouvre alors
     * « Confirme que c'est bien toi » (mot de passe ou passkey) et rejoue la requête. Fenêtre glissante tant qu'on s'en sert.
     */
    public static function requireStrong(): void
    {
        if (!self::isStrong()) {
            http_response_code(403);
            header('Content-Type: application/json');
            echo json_encode(['error' => 'Confirmation requise', 'code' => 'reauth_required']);
            exit;
        }
        self::markStrong();
    }

    /**
     * For endpoints an external scheduler needs to call without a browser
     * session (a host crontab entry, for instance) — accepts either a
     * logged-in admin session, or the shared sync token as an
     * X-Sync-Token header.
     */
    public static function requireAdminOrSyncTokenApi(): void
    {
        $header = $_SERVER['HTTP_X_SYNC_TOKEN'] ?? '';
        if ($header !== '' && hash_equals(Settings::syncToken(), $header)) {
            return;
        }
        self::requireAdminApi();
    }

    /** @return array{id:int,username:string,role:string}|null */
    public static function currentUser(): ?array
    {
        if (!self::isLoggedIn()) {
            return null;
        }
        return [
            'id' => (int) $_SESSION['user_id'],
            'username' => (string) $_SESSION['username'],
            'role' => (string) $_SESSION['role'],
        ];
    }

    public static function requireLoginApi(): void
    {
        if (!self::isLoggedIn()) {
            http_response_code(401);
            header('Content-Type: application/json');
            echo json_encode(['error' => 'Authentification requise']);
            exit;
        }
    }

    /** Same split as requireReaderPage(), for the /api/items|tags|series endpoints. */
    public static function requireReaderApi(): void
    {
        self::requireLoginApi();
        if (self::isAdmin()) {
            http_response_code(403);
            header('Content-Type: application/json');
            echo json_encode(['error' => "Les comptes administrateurs n'accèdent pas au catalogue — utilise un compte lecteur"]);
            exit;
        }
    }

    // ---------- brute-force protection ----------

    /**
     * The real visitor's IP, not the reverse proxy's — safe to trust
     * X-Forwarded-For here specifically because this container's port is
     * confirmed never reachable except through nginx-proxy-manager, which
     * always sets this header itself; if that ever changed (the port
     * became directly reachable too), a client could freely spoof this
     * header to frame another IP or dodge their own lockout, and this
     * would need to go back to REMOTE_ADDR alone. Takes the leftmost
     * address in the list (the original client, per convention) — a
     * single well-behaved proxy in front means there's only ever one
     * entry anyway, but the convention holds even if that changes later.
     */
    private static function clientKey(): string
    {
        $forwarded = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '';
        if ($forwarded !== '') {
            $first = trim(explode(',', $forwarded)[0]);
            if ($first !== '') {
                return $first;
            }
        }
        return $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    }

    public static function isLockedOut(): bool
    {
        $stmt = Database::connection()->prepare('SELECT count, last_at FROM login_attempts WHERE ip = ?');
        $stmt->execute([self::clientKey()]);
        $row = $stmt->fetch();
        if (!$row) {
            return false;
        }
        $lastAt = strtotime($row['last_at']);
        return $row['count'] >= self::MAX_ATTEMPTS && (time() - $lastAt) < self::LOCKOUT_SECONDS;
    }

    public static function secondsUntilUnlock(): int
    {
        $stmt = Database::connection()->prepare('SELECT last_at FROM login_attempts WHERE ip = ?');
        $stmt->execute([self::clientKey()]);
        $row = $stmt->fetch();
        if (!$row) {
            return 0;
        }
        $remaining = self::LOCKOUT_SECONDS - (time() - strtotime($row['last_at']));
        return max(0, $remaining);
    }

    private static function recordFailure(): void
    {
        $pdo = Database::connection();
        $now = date('c');
        $stmt = $pdo->prepare(
            'INSERT INTO login_attempts (ip, count, last_at) VALUES (:ip, 1, :now)
             ON CONFLICT(ip) DO UPDATE SET count = count + 1, last_at = :now'
        );
        $stmt->execute([':ip' => self::clientKey(), ':now' => $now]);
    }

    private static function clearFailures(): void
    {
        $stmt = Database::connection()->prepare('DELETE FROM login_attempts WHERE ip = ?');
        $stmt->execute([self::clientKey()]);
    }

    /**
     * The admin console's "Tentatives de connexion" card reads this —
     * every IP with a recorded failure, not just the ones currently
     * locked out, so an admin can also see who's been failing without
     * yet tripping the threshold.
     * @return list<array{ip: string, count: int, last_at: string, locked: bool, seconds_remaining: int}>
     */
    public static function loginAttempts(): array
    {
        $rows = Database::connection()->query('SELECT ip, count, last_at FROM login_attempts ORDER BY last_at DESC')->fetchAll();
        $now = time();
        $result = [];
        foreach ($rows as $row) {
            $lastAt = strtotime($row['last_at']) ?: 0;
            $locked = (int) $row['count'] >= self::MAX_ATTEMPTS && ($now - $lastAt) < self::LOCKOUT_SECONDS;
            $result[] = [
                'ip' => $row['ip'],
                'count' => (int) $row['count'],
                'last_at' => $row['last_at'],
                'locked' => $locked,
                'seconds_remaining' => $locked ? max(0, self::LOCKOUT_SECONDS - ($now - $lastAt)) : 0,
            ];
        }
        return $result;
    }

    /** Lets an admin unlock an IP (including their own, if they're the one locked out) without touching the database by hand. */
    public static function clearLoginAttemptsFor(string $ip): void
    {
        $stmt = Database::connection()->prepare('DELETE FROM login_attempts WHERE ip = ?');
        $stmt->execute([$ip]);
    }

    /**
     * Premier écran : identifiant + mot de passe. Le second facteur (TOTP ou passkey) se donne sur un second écran.
     * @return string 'ok' | 'mfa' | 'invalid' | 'mfa_setup_required'
     *  - 'ok' : connecté (compte sans second facteur, ou appareil de confiance reconnu) ;
     *  - 'mfa' : mot de passe correct, il reste le second facteur (état « en attente » dans la session, 10 minutes) ;
     *  - 'mfa_setup_required' : un administrateur impose le MFA et ce compte n'en a pas encore : enrôlement forcé.
     */
    public static function attemptLogin(string $username, string $password, bool $remember = false): string
    {
        if (self::isLockedOut()) {
            return 'invalid';
        }
        $user = self::loadUserByUsername($username);
        if (!$user || $user['status'] !== 'active' || $user['password_hash'] === null) {
            self::recordFailure();
            return 'invalid';
        }
        if (!password_verify($password, $user['password_hash'])) {
            self::recordFailure();
            return 'invalid';
        }
        self::clearFailures();

        $hasTotp = $user['totp_secret'] !== null;
        $hasPasskey = Passkeys::count((int) $user['id']) > 0;
        if (!$hasTotp && !$hasPasskey) {
            if ((int) $user['mfa_required'] === 1) {
                session_regenerate_id(true);
                $_SESSION['pending_mfa_user_id'] = (int) $user['id'];
                $_SESSION['pending_mfa_remember'] = $remember;
                return 'mfa_setup_required';
            }
            self::completeLogin($user, $remember); // MFA ni activé ni imposé : connexion simple
            return 'ok';
        }
        // Appareil de confiance reconnu : le second facteur est sauté (la session reste « forte », le mot de passe vient d'être donné).
        if (TrustedDevices::validateAndRotate($user)) {
            self::completeLogin($user, false);
            return 'ok';
        }
        session_regenerate_id(true);
        $_SESSION['pending_login'] = ['uid' => (int) $user['id'], 'remember' => $remember, 'ts' => time(), 'fails' => 0];
        return 'mfa';
    }

    /** @return array{uid:int,remember:bool,username:string,has_totp:bool,passkeys:int}|null l'utilisateur qui attend le second écran */
    public static function pendingLogin(): ?array
    {
        $p = $_SESSION['pending_login'] ?? null;
        if (!is_array($p) || time() - (int) $p['ts'] > self::PENDING_TTL) {
            unset($_SESSION['pending_login']);
            return null;
        }
        $user = self::loadUserById((int) $p['uid']);
        if (!$user || $user['status'] !== 'active') {
            unset($_SESSION['pending_login']);
            return null;
        }
        return [
            'uid' => (int) $user['id'],
            'remember' => (bool) $p['remember'],
            'username' => (string) $user['username'],
            'has_totp' => $user['totp_secret'] !== null,
            'passkeys' => Passkeys::count((int) $user['id']),
        ];
    }

    public static function cancelPendingLogin(): void
    {
        unset($_SESSION['pending_login'], $_SESSION['webauthn']);
    }

    /** Un second facteur raté : compté comme un échec de connexion, et au bout de 5 on repart du premier écran. */
    private static function pendingFailure(): void
    {
        self::recordFailure();
        $_SESSION['pending_login']['fails'] = (int) ($_SESSION['pending_login']['fails'] ?? 0) + 1;
        if ($_SESSION['pending_login']['fails'] >= self::MAX_ATTEMPTS) {
            unset($_SESSION['pending_login']);
        }
    }

    /** Second écran, code TOTP. */
    public static function completePendingWithTotp(string $code): bool
    {
        $pending = self::pendingLogin();
        if ($pending === null || self::isLockedOut()) {
            return false;
        }
        $user = self::loadUserById($pending['uid']);
        if (!$user || $user['totp_secret'] === null || !Totp::verify((string) $user['totp_secret'], $code)) {
            self::pendingFailure();
            return false;
        }
        self::clearFailures();
        unset($_SESSION['pending_login']);
        self::completeLogin($user, $pending['remember']);
        return true;
    }

    /** Options (défi) pour utiliser une passkey du compte en attente comme second facteur. */
    public static function pendingPasskeyOptions(): ?array
    {
        $pending = self::pendingLogin();
        if ($pending === null || $pending['passkeys'] === 0 || self::isLockedOut()) {
            return null;
        }
        return Passkeys::requestOptions('mfa', Passkeys::forUser($pending['uid']));
    }

    /** Second écran, passkey. */
    public static function completePendingWithPasskey(array $credential): bool
    {
        $pending = self::pendingLogin();
        if ($pending === null || self::isLockedOut()) {
            return false;
        }
        try {
            Passkeys::assertUse('mfa', $credential, $pending['uid']);
        } catch (InvalidArgumentException) {
            self::pendingFailure();
            return false;
        }
        $user = self::loadUserById($pending['uid']);
        if (!$user) {
            return false;
        }
        self::clearFailures();
        unset($_SESSION['pending_login']);
        self::completeLogin($user, $pending['remember']);
        return true;
    }

    /** Options pour « Se connecter avec une passkey » (clé résidente : aucun identifiant à saisir). */
    public static function passkeyLoginOptions(): ?array
    {
        if (self::isLockedOut()) {
            return null;
        }
        return Passkeys::requestOptions('login', []);
    }

    /** Connexion par passkey seule : la vérification de l'utilisateur (empreinte, visage, code) remplace mot de passe et TOTP. */
    public static function loginWithPasskey(array $credential, bool $remember): bool
    {
        if (self::isLockedOut()) {
            return false;
        }
        try {
            $row = Passkeys::assertUse('login', $credential, null);
        } catch (InvalidArgumentException) {
            self::recordFailure();
            return false;
        }
        $user = self::loadUserById((int) $row['user_id']);
        if (!$user || $user['status'] !== 'active') {
            self::recordFailure();
            return false;
        }
        self::clearFailures();
        unset($_SESSION['pending_login']);
        self::completeLogin($user, $remember);
        return true;
    }

    /** Confirmation d'une action sensible par le mot de passe. */
    public static function reauthWithPassword(string $password): bool
    {
        $user = self::isLoggedIn() ? self::loadUserById((int) $_SESSION['user_id']) : null;
        if (!$user || self::isLockedOut()) {
            return false;
        }
        if ($user['password_hash'] === null || !password_verify($password, $user['password_hash'])) {
            self::recordFailure();
            return false;
        }
        self::clearFailures();
        self::markStrong();
        return true;
    }

    public static function reauthPasskeyOptions(): ?array
    {
        if (!self::isLoggedIn()) {
            return null;
        }
        return Passkeys::requestOptions('reauth', Passkeys::forUser((int) $_SESSION['user_id']));
    }

    public static function reauthWithPasskey(array $credential): bool
    {
        if (!self::isLoggedIn() || self::isLockedOut()) {
            return false;
        }
        try {
            Passkeys::assertUse('reauth', $credential, (int) $_SESSION['user_id']);
        } catch (InvalidArgumentException) {
            self::recordFailure();
            return false;
        }
        self::clearFailures();
        self::markStrong();
        return true;
    }

    /** @return int|null the user id waiting to finish a forced MFA enrollment, if any, in this session */
    public static function pendingMfaSetupUserId(): ?int
    {
        return isset($_SESSION['pending_mfa_user_id']) ? (int) $_SESSION['pending_mfa_user_id'] : null;
    }

    /** Verifies the code against $secret, and if correct, saves it as the user's TOTP secret and completes login. */
    public static function completeForcedMfaEnrollment(string $secret, string $code): bool
    {
        $userId = self::pendingMfaSetupUserId();
        if ($userId === null || !Totp::verify($secret, $code)) {
            return false;
        }
        $user = self::loadUserById($userId);
        if (!$user) {
            return false;
        }
        $stmt = Database::connection()->prepare('UPDATE users SET totp_secret = ? WHERE id = ?');
        $stmt->execute([$secret, $userId]);

        $remember = !empty($_SESSION['pending_mfa_remember']);
        unset($_SESSION['pending_mfa_user_id'], $_SESSION['pending_mfa_remember']);
        self::completeLogin($user, $remember);
        return true;
    }

    private static function completeLogin(array $user, bool $remember, bool $strong = true): void
    {
        session_regenerate_id(true);
        $_SESSION['authenticated'] = true;
        $_SESSION['user_id'] = (int) $user['id'];
        $_SESSION['username'] = $user['username'];
        $_SESSION['role'] = $user['role'];
        $_SESSION['last_seen'] = time();
        $_SESSION['strong_at'] = $strong ? time() : 0;
        if ($remember) {
            TrustedDevices::create($user);
        }
    }

    /** Efface l'ancien cookie « se souvenir de moi » (et le jeton unique qui lui correspondait). */
    private static function clearLegacyRemember(?int $userId): void
    {
        if ($userId !== null) {
            $stmt = Database::connection()->prepare(
                'UPDATE users SET remember_token_hash = NULL, remember_token_expires = NULL WHERE id = ?'
            );
            $stmt->execute([$userId]);
        }
        if (isset($_COOKIE[self::REMEMBER_COOKIE])) {
            setcookie(self::REMEMBER_COOKIE, '', [
                'expires' => time() - 42000,
                'path' => '/',
                'httponly' => true,
                'samesite' => 'Strict',
                'secure' => self::cookieSecure(),
            ]);
            unset($_COOKIE[self::REMEMBER_COOKIE]);
        }
    }

    /**
     * Rouvre une session sans rien demander à partir du cookie d'appareil de confiance. Cette session n'est pas « forte ».
     * Un ancien cookie « se souvenir de moi » (un seul jeton par compte, écrasé à chaque autre connexion — d'où les
     * reconnexions fréquentes) est converti une dernière fois en appareil de confiance.
     */
    private static function tryTrustedLogin(): void
    {
        $user = TrustedDevices::resume();
        if ($user === null) {
            $legacy = $_COOKIE[self::REMEMBER_COOKIE] ?? null;
            if (is_string($legacy) && $legacy !== '') {
                $stmt = Database::connection()->prepare('SELECT * FROM users WHERE remember_token_hash = ? AND remember_token_expires > ?');
                $stmt->execute([hash('sha256', $legacy), date('c')]);
                $found = $stmt->fetch();
                if ($found && $found['status'] === 'active') {
                    $user = $found;
                    TrustedDevices::create($found);
                    self::clearLegacyRemember((int) $found['id']);
                }
            }
        }
        if ($user === null) {
            return;
        }
        session_regenerate_id(true);
        $_SESSION['authenticated'] = true;
        $_SESSION['user_id'] = (int) $user['id'];
        $_SESSION['username'] = $user['username'];
        $_SESSION['role'] = $user['role'];
        $_SESSION['last_seen'] = time();
        $_SESSION['strong_at'] = 0;
    }

    public static function logout(): void
    {
        TrustedDevices::forgetCurrent();
        self::clearLegacyRemember($_SESSION['user_id'] ?? null);
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
        }
        session_destroy();
    }
}
