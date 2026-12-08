<?php

declare(strict_types=1);

namespace App\Security;

use App\Security\Exception\UnauthorizedException;
use InvalidArgumentException;

final readonly class JwtService
{
    /**
     * Fallback secret for local development and tests ONLY when JWT_SECRET is unset.
     */
    private const string DEV_DEFAULT_SECRET = 'dev-only-insecure-jwt-secret-change-me';

    private string $secret;

    public function __construct(string $secret)
    {
        if (trim($secret) === '') {
            throw new InvalidArgumentException('JWT secret must not be empty.');
        }

        $this->secret = $secret;
    }

    public static function fromEnvironment(): self
    {
        $envSecret = $_SERVER['JWT_SECRET'] ?? $_ENV['JWT_SECRET'] ?? getenv('JWT_SECRET');
        if (is_string($envSecret) && trim($envSecret) !== '') {
            return new self($envSecret);
        }

        return new self(self::DEV_DEFAULT_SECRET);
    }

    public function issue(string $userId, Role $role, int $ttlSeconds = 3600, ?int $now = null): string
    {
        $cleanUserId = trim($userId);
        if ($cleanUserId === '') {
            throw new InvalidArgumentException('JWT subject (userId) must not be empty.');
        }

        if ($ttlSeconds <= 0) {
            throw new InvalidArgumentException('JWT TTL must be greater than zero.');
        }

        $issuedAt = $now ?? time();

        $header = [
            'alg' => 'HS256',
            'typ' => 'JWT',
        ];

        $payload = [
            'sub' => $cleanUserId,
            'role' => $role->value,
            'iat' => $issuedAt,
            'exp' => $issuedAt + $ttlSeconds,
        ];

        $encodedHeader = self::base64UrlEncode(json_encode($header, JSON_THROW_ON_ERROR));
        $encodedPayload = self::base64UrlEncode(json_encode($payload, JSON_THROW_ON_ERROR));
        $signingInput = $encodedHeader . '.' . $encodedPayload;
        $signature = hash_hmac('sha256', $signingInput, $this->secret, true);

        return $signingInput . '.' . self::base64UrlEncode($signature);
    }

    public function verify(string $token, ?int $now = null): AuthContext
    {
        $parts = explode('.', trim($token));
        if (count($parts) !== 3 || $parts[0] === '' || $parts[1] === '' || $parts[2] === '') {
            throw new UnauthorizedException('Malformed JWT.');
        }

        [$encodedHeader, $encodedPayload, $encodedSignature] = $parts;

        $headerJson = self::base64UrlDecode($encodedHeader);
        $payloadJson = self::base64UrlDecode($encodedPayload);
        $providedSignature = self::base64UrlDecode($encodedSignature);

        $header = json_decode($headerJson, true);
        $payload = json_decode($payloadJson, true);

        if (!is_array($header) || !is_array($payload)) {
            throw new UnauthorizedException('Invalid JWT JSON structure.');
        }

        if (($header['alg'] ?? null) !== 'HS256') {
            throw new UnauthorizedException('Unsupported or invalid JWT algorithm.');
        }

        if (isset($header['typ']) && (!is_string($header['typ']) || strtoupper($header['typ']) !== 'JWT')) {
            throw new UnauthorizedException('Invalid JWT type header.');
        }

        $expectedSignature = hash_hmac('sha256', $encodedHeader . '.' . $encodedPayload, $this->secret, true);
        if (!hash_equals($expectedSignature, $providedSignature)) {
            throw new UnauthorizedException('Invalid JWT signature.');
        }

        $currentTime = $now ?? time();
        $exp = $payload['exp'] ?? null;
        if (!is_int($exp) || $exp <= $currentTime) {
            throw new UnauthorizedException('JWT has expired.');
        }

        if (isset($payload['nbf']) && (!is_int($payload['nbf']) || $payload['nbf'] > $currentTime)) {
            throw new UnauthorizedException('JWT is not yet valid.');
        }

        $sub = $payload['sub'] ?? null;
        if (!is_string($sub) || trim($sub) === '') {
            throw new UnauthorizedException('Invalid JWT subject claim.');
        }

        $roleClaim = $payload['role'] ?? null;
        if (!is_string($roleClaim)) {
            throw new UnauthorizedException('Invalid JWT role claim.');
        }

        $role = Role::tryFrom($roleClaim);
        if ($role === null) {
            throw new UnauthorizedException('Unknown JWT role claim.');
        }

        return new AuthContext($sub, $role);
    }

    private static function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $data): string
    {
        if (preg_match('/^[A-Za-z0-9_-]+$/', $data) !== 1) {
            throw new UnauthorizedException('Invalid Base64URL encoding.');
        }

        $remainder = strlen($data) % 4;
        if ($remainder === 1) {
            throw new UnauthorizedException('Invalid Base64URL length.');
        }

        $padded = $remainder === 0 ? $data : $data . str_repeat('=', 4 - $remainder);
        $decoded = base64_decode(strtr($padded, '-_', '+/'), true);
        if ($decoded === false) {
            throw new UnauthorizedException('Unable to decode Base64URL payload.');
        }

        return $decoded;
    }
}
