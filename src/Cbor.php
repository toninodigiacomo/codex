<?php
declare(strict_types=1);

/** Minimal CBOR decoder (RFC 8949), enough for WebAuthn attestation objects and COSE keys. */
final class Cbor
{
    /** Decodes one item starting at $pos; $pos is advanced past it. */
    public static function decode(string $b, int &$pos = 0, int $depth = 0): mixed
    {
        if ($depth > 16) {
            throw new \UnexpectedValueException('cbor: too deep');
        }
        $ib = ord(self::take($b, $pos, 1));
        $major = $ib >> 5;
        $info = $ib & 0x1f;
        if ($major === 7) {
            return match ($info) {
                20 => false, 21 => true, 22, 23 => null,
                25 => self::half(self::take($b, $pos, 2)),
                26 => unpack('G', self::take($b, $pos, 4))[1],
                27 => unpack('E', self::take($b, $pos, 8))[1],
                default => throw new \UnexpectedValueException('cbor: unsupported simple value'),
            };
        }
        $len = self::length($b, $pos, $info);
        return match ($major) {
            0 => $len,
            1 => -1 - $len,
            2 => self::take($b, $pos, $len),
            3 => self::take($b, $pos, $len),
            4 => self::items($b, $pos, $len, $depth),
            5 => self::map($b, $pos, $len, $depth),
            6 => self::decode($b, $pos, $depth + 1),            // tag: ignored, value kept
        };
    }

    private static function length(string $b, int &$pos, int $info): int
    {
        return match (true) {
            $info < 24 => $info,
            $info === 24 => ord(self::take($b, $pos, 1)),
            $info === 25 => unpack('n', self::take($b, $pos, 2))[1],
            $info === 26 => unpack('N', self::take($b, $pos, 4))[1],
            $info === 27 => (function () use ($b, &$pos): int {
                $v = unpack('J', self::take($b, $pos, 8))[1];
                if ($v < 0 || $v > 1 << 31) {
                    throw new \UnexpectedValueException('cbor: length too large');
                }
                return $v;
            })(),
            default => throw new \UnexpectedValueException('cbor: indefinite lengths not supported'),
        };
    }

    private static function items(string $b, int &$pos, int $n, int $depth): array
    {
        if ($n > 1024) {
            throw new \UnexpectedValueException('cbor: array too large');
        }
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $out[] = self::decode($b, $pos, $depth + 1);
        }
        return $out;
    }

    private static function map(string $b, int &$pos, int $n, int $depth): array
    {
        if ($n > 256) {
            throw new \UnexpectedValueException('cbor: map too large');
        }
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $k = self::decode($b, $pos, $depth + 1);
            if (!is_int($k) && !is_string($k)) {
                throw new \UnexpectedValueException('cbor: unsupported map key');
            }
            $out[$k] = self::decode($b, $pos, $depth + 1);
        }
        return $out;
    }

    private static function take(string $b, int &$pos, int $n): string
    {
        if ($n < 0 || $pos + $n > strlen($b)) {
            throw new \UnexpectedValueException('cbor: truncated');
        }
        $s = substr($b, $pos, $n);
        $pos += $n;
        return $s;
    }

    private static function half(string $s): float
    {
        $h = unpack('n', $s)[1];
        $exp = ($h >> 10) & 0x1f;
        $mant = $h & 0x3ff;
        $v = $exp === 0 ? $mant * 2 ** -24 : ($exp === 31 ? INF : (1 + $mant / 1024) * 2 ** ($exp - 15));
        return ($h & 0x8000) ? -$v : $v;
    }
}
