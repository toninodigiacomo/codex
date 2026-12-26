<?php

declare(strict_types=1);

require_once __DIR__ . '/AuthStore.php';
require_once __DIR__ . '/Cbor.php';
require_once __DIR__ . '/Settings.php';

/**
 * Passkeys / clés de sécurité (WebAuthn) : enregistrement et vérification des connexions.
 * Attestation « none », vérification de l'utilisateur OBLIGATOIRE (empreinte, visage ou code).
 * Algorithmes : ES256 (-7), EdDSA/Ed25519 (-8, si libsodium est présent), RS256 (-257).
 * Porté de Hubble, sans l'extension PRF (Codex ne chiffre rien avec la passkey).
 * Toute erreur de vérification lève une InvalidArgumentException dont le message est un code (« webauthn_invalid »…).
 */
final class WebAuthn
{
    /** @return list<int> */
    public static function algs(): array
    {
        return function_exists('sodium_crypto_sign_verify_detached') ? [-8, -7, -257] : [-7, -257];
    }

    /**
     * Nom de domaine auquel les passkeys sont liées : celui de l'adresse par laquelle on ouvre Codex (en-tête Host,
     * transmis tel quel par le reverse proxy). Réglage facultatif `webauthn_rp_id` pour le forcer. Une passkey enregistrée
     * sur codex.exemple.com ne marche pas sur une autre adresse : c'est voulu, c'est ce qui la protège de l'hameçonnage.
     */
    public static function rpId(): string
    {
        $host = Settings::get('webauthn_rp_id');
        if (!$host) {
            $host = preg_replace('/:\d+$/', '', strtolower((string) ($_SERVER['HTTP_HOST'] ?? '')));
        }
        $host = strtolower((string) $host);
        if (!preg_match('/^[a-z0-9.-]{1,253}$/', $host)) {
            throw new InvalidArgumentException('webauthn_no_rp');
        }
        return $host;
    }

    /** Une passkey ne marche pas sur une adresse IP : le navigateur la refuse. */
    public static function usableHere(): bool
    {
        try {
            $h = self::rpId();
        } catch (InvalidArgumentException) {
            return false;
        }
        return $h === 'localhost' || !filter_var($h, FILTER_VALIDATE_IP);
    }

    /** @return list<string> origines acceptées : celle de la requête courante */
    private static function origins(): array
    {
        $scheme = AuthStore::cookieSecure() ? 'https' : 'http';
        $reqHost = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
        return $reqHost !== '' ? ["$scheme://$reqHost"] : [];
    }

    public static function challenge(string $purpose, array $extra = []): string
    {
        $c = random_bytes(32);
        $_SESSION['webauthn'] = ['purpose' => $purpose, 'challenge' => AuthStore::b64url($c), 'ts' => time()] + $extra;
        return AuthStore::b64url($c);
    }

    /** @return array<string,mixed> la cérémonie en cours, consommée (usage unique, 5 minutes) */
    private static function takeChallenge(string $purpose): array
    {
        $w = $_SESSION['webauthn'] ?? null;
        unset($_SESSION['webauthn']);
        if (!is_array($w) || $w['purpose'] !== $purpose || time() - (int) $w['ts'] > 300) {
            throw new InvalidArgumentException('webauthn_expired');
        }
        return $w;
    }

    private static function clientData(string $json, string $type, string $challenge): void
    {
        $c = json_decode($json, true);
        if (!is_array($c) || ($c['type'] ?? '') !== $type
            || !hash_equals($challenge, (string) ($c['challenge'] ?? ''))
            || !in_array((string) ($c['origin'] ?? ''), self::origins(), true)
            || ($c['crossOrigin'] ?? false) === true) {
            throw new InvalidArgumentException('webauthn_invalid');
        }
    }

    /** @return array{flags:int,count:int,rest:string} */
    private static function authData(string $ad): array
    {
        if (strlen($ad) < 37 || !hash_equals(hash('sha256', self::rpId(), true), substr($ad, 0, 32))) {
            throw new InvalidArgumentException('webauthn_invalid');
        }
        $flags = ord($ad[32]);
        if (!($flags & 0x01) || !($flags & 0x04)) { // utilisateur présent + vérifié
            throw new InvalidArgumentException('webauthn_uv_required');
        }
        return ['flags' => $flags, 'count' => unpack('N', substr($ad, 33, 4))[1], 'rest' => substr($ad, 37)];
    }

    /**
     * Vérifie un enregistrement (navigator.credentials.create) pour la cérémonie en cours.
     * @return array{credential_id:string,public_key:string,alg:int,sign_count:int}
     */
    public static function verifyRegistration(array $in): array
    {
        $w = self::takeChallenge('register');
        $cdj = AuthStore::b64d((string) ($in['clientDataJSON'] ?? ''));
        self::clientData($cdj, 'webauthn.create', $w['challenge']);
        try {
            $pos = 0;
            $att = Cbor::decode(AuthStore::b64d((string) ($in['attestationObject'] ?? '')), $pos);
            $ad = self::authData((string) ($att['authData'] ?? ''));
            if (!($ad['flags'] & 0x40)) {
                throw new InvalidArgumentException('webauthn_invalid');
            }
            $rest = $ad['rest'];
            $idLen = unpack('n', substr($rest, 16, 2))[1];
            $credId = substr($rest, 18, $idLen);
            $p = 18 + $idLen;
            $cose = Cbor::decode($rest, $p);
        } catch (UnexpectedValueException | ValueError | TypeError) {
            throw new InvalidArgumentException('webauthn_invalid');
        }
        if ($idLen < 16 || $idLen > 255 || strlen($credId) !== $idLen || !is_array($cose)) {
            throw new InvalidArgumentException('webauthn_invalid');
        }
        [$alg, $pk] = self::coseToKey($cose);
        return ['credential_id' => $credId, 'public_key' => $pk, 'alg' => $alg, 'sign_count' => $ad['count']];
    }

    /**
     * Vérifie une assertion (navigator.credentials.get) contre une passkey enregistrée ($cred : ligne de la base,
     * avec public_key déjà décodée en binaire/PEM).
     * @return int le nouveau compteur de signatures
     */
    public static function verifyAssertion(string $purpose, array $in, array $cred): int
    {
        $w = self::takeChallenge($purpose);
        $cdj = AuthStore::b64d((string) ($in['clientDataJSON'] ?? ''));
        self::clientData($cdj, 'webauthn.get', $w['challenge']);
        $adRaw = AuthStore::b64d((string) ($in['authenticatorData'] ?? ''));
        $ad = self::authData($adRaw);
        $sig = AuthStore::b64d((string) ($in['signature'] ?? ''));
        $data = $adRaw . hash('sha256', $cdj, true);
        $ok = match ((int) $cred['alg']) {
            -8 => function_exists('sodium_crypto_sign_verify_detached') && strlen($sig) === SODIUM_CRYPTO_SIGN_BYTES
                && sodium_crypto_sign_verify_detached($sig, $data, (string) $cred['public_key']),
            -7, -257 => openssl_verify($data, $sig, (string) $cred['public_key'], OPENSSL_ALGO_SHA256) === 1,
            default => false,
        };
        if (!$ok) {
            throw new InvalidArgumentException('webauthn_invalid');
        }
        $stored = (int) $cred['sign_count'];
        if ($ad['count'] !== 0 && $stored !== 0 && $ad['count'] <= $stored) {
            throw new InvalidArgumentException('webauthn_cloned'); // clé clonée
        }
        return $ad['count'];
    }

    /** @return array{0:int,1:string} alg, clé (PEM, ou 32 octets bruts pour Ed25519) */
    private static function coseToKey(array $k): array
    {
        $kty = $k[1] ?? null;
        $alg = $k[3] ?? null;
        if ($kty === 2 && $alg === -7 && ($k[-1] ?? null) === 1 && strlen((string) ($k[-2] ?? '')) === 32 && strlen((string) ($k[-3] ?? '')) === 32) {
            $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . "\x04" . $k[-2] . $k[-3];
            return [-7, self::pem($der)];
        }
        if ($kty === 1 && $alg === -8 && ($k[-1] ?? null) === 6 && strlen((string) ($k[-2] ?? '')) === 32 && function_exists('sodium_crypto_sign_verify_detached')) {
            return [-8, (string) $k[-2]];
        }
        if ($kty === 3 && $alg === -257 && is_string($k[-1] ?? null) && is_string($k[-2] ?? null) && strlen($k[-1]) >= 256) {
            $rsa = self::der(0x30, self::derInt($k[-1]) . self::derInt($k[-2]));
            $der = self::der(0x30, hex2bin('300d06092a864886f70d0101010500') . self::der(0x03, "\x00" . $rsa));
            return [-257, self::pem($der)];
        }
        throw new InvalidArgumentException('webauthn_unsupported_key');
    }

    private static function derInt(string $b): string
    {
        $b = ltrim($b, "\x00");
        if ($b === '' || ord($b[0]) & 0x80) {
            $b = "\x00" . $b;
        }
        return self::der(0x02, $b);
    }

    private static function der(int $tag, string $body): string
    {
        $n = strlen($body);
        $len = $n < 128 ? chr($n) : (($l = ltrim(pack('N', $n), "\x00")) !== '' ? chr(0x80 | strlen($l)) . $l : '');
        return chr($tag) . $len . $body;
    }

    private static function pem(string $der): string
    {
        $k = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
        if (openssl_pkey_get_public($k) === false) {
            throw new InvalidArgumentException('webauthn_unsupported_key');
        }
        return $k;
    }
}
