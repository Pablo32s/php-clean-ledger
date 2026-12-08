<?php

declare(strict_types=1);

namespace Tests\Security;

use App\Security\Exception\UnauthorizedException;
use App\Security\JwtService;
use App\Security\Role;
use PHPUnit\Framework\TestCase;

final class JwtServiceTest extends TestCase
{
    private const string TEST_SECRET = 'unit-test-super-secret-key-2026';

    public function testIssuesAndVerifiesValidHs256Token(): void
    {
        $jwt = new JwtService(self::TEST_SECRET);
        $now = 1_700_000_000;

        $token = $jwt->issue('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', Role::USER, 3600, $now);
        $auth = $jwt->verify($token, $now + 60);

        self::assertSame('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', $auth->userId);
        self::assertSame(Role::USER, $auth->role);
        self::assertTrue($auth->canAccessOwner('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'));
        self::assertFalse($auth->canAccessOwner('bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb'));
    }

    public function testRejectsTamperedSignature(): void
    {
        $jwt = new JwtService(self::TEST_SECRET);
        $now = 1_700_000_000;

        $token = $jwt->issue('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', Role::USER, 3600, $now);
        [$header, $payload, $signature] = explode('.', $token);
        $tamperedSignature = ($signature[0] === 'A' ? 'B' : 'A') . substr($signature, 1);

        $this->expectException(UnauthorizedException::class);
        $jwt->verify($header . '.' . $payload . '.' . $tamperedSignature, $now + 10);
    }

    public function testRejectsTokenSignedWithDifferentSecret(): void
    {
        $issuer = new JwtService('another-secret');
        $verifier = new JwtService(self::TEST_SECRET);
        $now = 1_700_000_000;

        $token = $issuer->issue('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', Role::ADMIN, 3600, $now);

        $this->expectException(UnauthorizedException::class);
        $verifier->verify($token, $now + 10);
    }

    public function testRejectsExpiredToken(): void
    {
        $jwt = new JwtService(self::TEST_SECRET);
        $now = 1_700_000_000;

        $token = $jwt->issue('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', Role::USER, 60, $now);

        $this->expectException(UnauthorizedException::class);
        $jwt->verify($token, $now + 60);
    }

    public function testRejectsAlgNoneAttack(): void
    {
        $jwt = new JwtService(self::TEST_SECRET);
        $now = 1_700_000_000;

        $header = self::base64UrlEncode(json_encode(['alg' => 'none', 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
        $payload = self::base64UrlEncode(json_encode([
            'sub' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
            'role' => 'admin',
            'iat' => $now,
            'exp' => $now + 3600,
        ], JSON_THROW_ON_ERROR));

        $forgedSignature = self::base64UrlEncode(hash_hmac('sha256', $header . '.' . $payload, self::TEST_SECRET, true));

        $this->expectException(UnauthorizedException::class);
        $jwt->verify($header . '.' . $payload . '.' . $forgedSignature, $now + 10);
    }

    public function testRejectsInvalidRoleClaim(): void
    {
        $jwt = new JwtService(self::TEST_SECRET);
        $now = 1_700_000_000;

        $header = self::base64UrlEncode(json_encode(['alg' => 'HS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
        $payload = self::base64UrlEncode(json_encode([
            'sub' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
            'role' => 'superadmin',
            'iat' => $now,
            'exp' => $now + 3600,
        ], JSON_THROW_ON_ERROR));
        $signature = self::base64UrlEncode(hash_hmac('sha256', $header . '.' . $payload, self::TEST_SECRET, true));

        $this->expectException(UnauthorizedException::class);
        $jwt->verify($header . '.' . $payload . '.' . $signature, $now + 10);
    }

    private static function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
