<?php

declare(strict_types=1);

namespace App\Services;

use JsonException;

/**
 * Verifies Google OpenID Connect ID tokens without any external library.
 *
 * The token is only trusted after its RS256 signature has been checked against
 * a Google JWK. Claims are then validated (issuer, audience, expiry, nonce and
 * verified email) before a minimal identity is returned.
 *
 * Tokens passed to this class are never logged and never persisted.
 */
final class GoogleIdToken
{
    private const GOOGLE_ISSUERS = [
        'https://accounts.google.com',
        'accounts.google.com',
    ];

    /**
     * @param array<int, array<string, mixed>> $jwks
     * @param array{issuers?: array<int, string>, now?: int, leeway?: int} $options
     * @return array{ok: true, identity: array<string, mixed>}|array{ok: false, reason: string}
     */
    public static function verify(
        string $idToken,
        array $jwks,
        string $clientId,
        string $nonce,
        array $options = []
    ): array {
        $parts = explode('.', $idToken);
        if (count($parts) !== 3 || $parts[0] === '' || $parts[1] === '' || $parts[2] === '') {
            return ['ok' => false, 'reason' => 'malformed'];
        }

        $headerJson = self::base64UrlDecode($parts[0]);
        $payloadJson = self::base64UrlDecode($parts[1]);
        $signature = self::base64UrlDecode($parts[2]);

        if ($headerJson === null || $payloadJson === null || $signature === null) {
            return ['ok' => false, 'reason' => 'malformed'];
        }

        try {
            $header = json_decode($headerJson, true, 8, JSON_THROW_ON_ERROR);
            $claims = json_decode($payloadJson, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            return ['ok' => false, 'reason' => 'malformed'];
        }

        if (!is_array($header) || !is_array($claims)) {
            return ['ok' => false, 'reason' => 'malformed'];
        }

        // Reject "none" and every algorithm other than the one Google uses.
        if (($header['alg'] ?? null) !== 'RS256') {
            return ['ok' => false, 'reason' => 'unsupported_alg'];
        }

        $kid = $header['kid'] ?? null;
        if (!is_string($kid) || $kid === '') {
            return ['ok' => false, 'reason' => 'key_not_found'];
        }

        $jwk = null;
        foreach ($jwks as $candidate) {
            if (is_array($candidate)
                && ($candidate['kid'] ?? null) === $kid
                && ($candidate['kty'] ?? null) === 'RSA'
            ) {
                $jwk = $candidate;
                break;
            }
        }

        if ($jwk === null) {
            return ['ok' => false, 'reason' => 'key_not_found'];
        }

        $publicKey = self::rsaPublicKeyFromJwk($jwk);
        if ($publicKey === null) {
            return ['ok' => false, 'reason' => 'key_invalid'];
        }

        try {
            $valid = openssl_verify(
                $parts[0] . '.' . $parts[1],
                $signature,
                $publicKey,
                OPENSSL_ALGO_SHA256
            );
        } catch (\Throwable $exception) {
            $valid = 0;
        }

        if ($valid !== 1) {
            return ['ok' => false, 'reason' => 'signature'];
        }

        $now = $options['now'] ?? time();
        $leeway = max(0, (int) ($options['leeway'] ?? 60));
        $issuers = $options['issuers'] ?? self::GOOGLE_ISSUERS;

        $issuer = $claims['iss'] ?? null;
        if (!is_string($issuer) || !in_array($issuer, $issuers, true)) {
            return ['ok' => false, 'reason' => 'issuer'];
        }

        $aud = $claims['aud'] ?? null;
        $audiences = is_array($aud) ? $aud : [$aud];
        if (!in_array($clientId, $audiences, true)) {
            return ['ok' => false, 'reason' => 'audience'];
        }

        $authorizedParty = $claims['azp'] ?? null;
        if ($authorizedParty !== null && $authorizedParty !== $clientId) {
            return ['ok' => false, 'reason' => 'audience'];
        }

        $expiresAt = $claims['exp'] ?? null;
        if (!is_int($expiresAt) && !is_float($expiresAt)) {
            return ['ok' => false, 'reason' => 'expired'];
        }

        if ($now - $leeway >= (int) $expiresAt) {
            return ['ok' => false, 'reason' => 'expired'];
        }

        $issuedAt = $claims['iat'] ?? null;
        if ($issuedAt !== null) {
            if (!is_int($issuedAt) && !is_float($issuedAt)) {
                return ['ok' => false, 'reason' => 'issued_at'];
            }

            if ((int) $issuedAt > $now + $leeway) {
                return ['ok' => false, 'reason' => 'issued_at'];
            }
        }

        $tokenNonce = $claims['nonce'] ?? null;
        if (!is_string($tokenNonce) || $nonce === '' || !hash_equals($nonce, $tokenNonce)) {
            return ['ok' => false, 'reason' => 'nonce'];
        }

        $verified = $claims['email_verified'] ?? null;
        if ($verified !== true && $verified !== 'true') {
            return ['ok' => false, 'reason' => 'email_unverified'];
        }

        $email = $claims['email'] ?? null;
        if (!is_string($email) || $email === '' || mb_strlen($email) > 191
            || filter_var($email, FILTER_VALIDATE_EMAIL) === false
        ) {
            return ['ok' => false, 'reason' => 'email_missing'];
        }

        $subject = $claims['sub'] ?? null;
        if (!is_string($subject) || trim($subject) === '' || mb_strlen($subject) > 191) {
            return ['ok' => false, 'reason' => 'subject_missing'];
        }

        return [
            'ok'       => true,
            'identity' => [
                'provider'         => 'google',
                'subject'          => trim($subject),
                'email'            => mb_strtolower($email, 'UTF-8'),
                'email_verified'   => true,
                'name'             => self::optionalString($claims, 'name', 120),
                'given_name'       => self::optionalString($claims, 'given_name', 60),
                'family_name'      => self::optionalString($claims, 'family_name', 60),
            ],
        ];
    }

    /**
     * @param array<string, mixed> $claims
     */
    private static function optionalString(array $claims, string $key, int $maxLength): ?string
    {
        $value = $claims[$key] ?? null;

        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : mb_substr($value, 0, $maxLength);
    }

    private static function base64UrlDecode(string $value): ?string
    {
        if (preg_match('/^[A-Za-z0-9_-]+$/', $value) !== 1) {
            return null;
        }

        $remainder = strlen($value) % 4;
        if ($remainder !== 0) {
            $value .= str_repeat('=', 4 - $remainder);
        }

        $decoded = base64_decode(strtr($value, '-_', '+/'), true);

        return $decoded === false ? null : $decoded;
    }

    /**
     * Convert a Google RSA JWK (n, e) into a PEM public key.
     *
     * @param array<string, mixed> $jwk
     */
    private static function rsaPublicKeyFromJwk(array $jwk): ?string
    {
        $modulusB64 = $jwk['n'] ?? null;
        $exponentB64 = $jwk['e'] ?? null;

        if (!is_string($modulusB64) || !is_string($exponentB64)) {
            return null;
        }

        $modulus = self::base64UrlDecode($modulusB64);
        $exponent = self::base64UrlDecode($exponentB64);

        if ($modulus === null || $exponent === null || $modulus === '' || $exponent === '') {
            return null;
        }

        $rsaPublicKey = self::derSequence(
            self::derInteger($modulus) . self::derInteger($exponent)
        );

        $algorithm = self::derSequence(
            "\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01" . "\x05\x00"
        );

        $subjectPublicKey = self::derSequence(
            $algorithm . self::derBitString($rsaPublicKey)
        );

        $pem = "-----BEGIN PUBLIC KEY-----\n"
            . chunk_split(base64_encode($subjectPublicKey), 64, "\n")
            . "-----END PUBLIC KEY-----\n";

        try {
            return openssl_pkey_get_public($pem) === false ? null : $pem;
        } catch (\Throwable $exception) {
            return null;
        }
    }

    private static function derInteger(string $value): string
    {
        // DER integers are signed; prepend 0x00 when the high bit is set.
        if (ord($value[0]) > 0x7f) {
            $value = "\x00" . $value;
        }

        return "\x02" . self::derLength(strlen($value)) . $value;
    }

    private static function derBitString(string $value): string
    {
        return "\x03" . self::derLength(strlen($value) + 1) . "\x00" . $value;
    }

    private static function derSequence(string $value): string
    {
        return "\x30" . self::derLength(strlen($value)) . $value;
    }

    private static function derLength(int $length): string
    {
        if ($length < 0x80) {
            return chr($length);
        }

        $bytes = ltrim(pack('N', $length), "\x00");

        return chr(0x80 | strlen($bytes)) . $bytes;
    }
}
