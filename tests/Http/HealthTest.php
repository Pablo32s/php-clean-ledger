<?php

declare(strict_types=1);

namespace Tests\Http;

use App\Http\Kernel;
use App\Http\Request;
use App\Http\Response;
use App\Http\Router;
use App\Observability\JsonLogger;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class HealthTest extends TestCase
{
    public function testHealthEndpointReturnsOkWithGeneratedRequestIdAndStructuredLog(): void
    {
        $stream = $this->createMemoryStream();
        $kernel = $this->createKernel($stream);

        $response = $kernel->handle(new Request('GET', '/health'));

        self::assertSame(200, $response->status);
        self::assertSame('application/json; charset=utf-8', $response->header('Content-Type'));

        $requestId = $response->header('X-Request-ID');
        self::assertNotNull($requestId);
        self::assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            $requestId,
        );

        $payload = $this->decodeJson($response->body);
        self::assertSame('ok', $payload['status'] ?? null);
        self::assertSame('php-clean-ledger', $payload['service'] ?? null);
        self::assertIsString($payload['timestamp'] ?? null);

        $logs = $this->readLogRecords($stream);
        self::assertCount(1, $logs);
        self::assertSame('info', $logs[0]['level'] ?? null);
        self::assertSame('http.request.completed', $logs[0]['message'] ?? null);
        self::assertIsArray($logs[0]['context'] ?? null);
        self::assertSame($requestId, $logs[0]['context']['request_id'] ?? null);
        self::assertSame(200, $logs[0]['context']['status'] ?? null);
    }

    public function testIncomingValidRequestIdIsPropagated(): void
    {
        $stream = $this->createMemoryStream();
        $kernel = $this->createKernel($stream);

        $response = $kernel->handle(new Request(
            method: 'GET',
            path: '/health',
            headers: ['X-Request-ID' => 'req-trace-2026_01'],
        ));

        self::assertSame(200, $response->status);
        self::assertSame('req-trace-2026_01', $response->header('X-Request-ID'));

        $logs = $this->readLogRecords($stream);
        self::assertCount(1, $logs);
        self::assertIsArray($logs[0]['context'] ?? null);
        self::assertSame('req-trace-2026_01', $logs[0]['context']['request_id'] ?? null);
    }

    public function testInvalidIncomingRequestIdIsReplacedWithSafeUuid(): void
    {
        $stream = $this->createMemoryStream();
        $kernel = $this->createKernel($stream);

        $response = $kernel->handle(new Request(
            method: 'GET',
            path: '/health',
            headers: ['X-Request-ID' => "bad\r\nX-Injected: yes"],
        ));

        $requestId = $response->header('X-Request-ID');
        self::assertNotNull($requestId);
        self::assertDoesNotMatchRegularExpression('/[\r\n\s]/', $requestId);
        self::assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            $requestId,
        );
    }

    public function testRouterExtractsNamedPathParameters(): void
    {
        $stream = $this->createMemoryStream();
        $router = new Router();
        $router->get('/accounts/{id}', static fn (Request $request): Response => Response::json([
            'account_id' => $request->param('id'),
        ]));

        $kernel = new Kernel($router, new JsonLogger($stream));
        $response = $kernel->handle(new Request('GET', '/accounts/acc-42?verbose=1'));

        self::assertSame(200, $response->status);
        $payload = $this->decodeJson($response->body);
        self::assertSame('acc-42', $payload['account_id'] ?? null);
    }

    public function testUnknownRouteReturnsJsonNotFoundWithRequestId(): void
    {
        $stream = $this->createMemoryStream();
        $kernel = $this->createKernel($stream);

        $response = $kernel->handle(new Request('GET', '/does-not-exist', ['X-Request-ID' => 'req-404']));

        self::assertSame(404, $response->status);
        self::assertSame('req-404', $response->header('X-Request-ID'));

        $payload = $this->decodeJson($response->body);
        self::assertIsArray($payload['error'] ?? null);
        self::assertSame('not_found', $payload['error']['code'] ?? null);
        self::assertSame('req-404', $payload['error']['request_id'] ?? null);
    }

    public function testDisallowedMethodReturnsJsonMethodNotAllowedWithAllowHeader(): void
    {
        $stream = $this->createMemoryStream();
        $kernel = $this->createKernel($stream);

        $response = $kernel->handle(new Request('POST', '/health', ['X-Request-ID' => 'req-405']));

        self::assertSame(405, $response->status);
        self::assertSame('GET', $response->header('Allow'));
        self::assertSame('req-405', $response->header('X-Request-ID'));

        $payload = $this->decodeJson($response->body);
        self::assertIsArray($payload['error'] ?? null);
        self::assertSame('method_not_allowed', $payload['error']['code'] ?? null);
        self::assertSame('req-405', $payload['error']['request_id'] ?? null);
    }

    public function testUnhandledExceptionReturnsSafeJson500WithoutLeakingInternalDetails(): void
    {
        $stream = $this->createMemoryStream();
        $router = new Router();
        $router->get('/boom', static function (Request $request): Response {
            throw new RuntimeException('SQLSTATE[28P01]: secret_db_password leaked');
        });

        $kernel = new Kernel($router, new JsonLogger($stream));
        $response = $kernel->handle(new Request('GET', '/boom', ['X-Request-ID' => 'req-500']));

        self::assertSame(500, $response->status);
        self::assertSame('req-500', $response->header('X-Request-ID'));
        self::assertStringNotContainsString('SQLSTATE', $response->body);
        self::assertStringNotContainsString('secret_db_password', $response->body);

        $payload = $this->decodeJson($response->body);
        self::assertIsArray($payload['error'] ?? null);
        self::assertSame('internal_error', $payload['error']['code'] ?? null);
        self::assertSame('Internal server error', $payload['error']['message'] ?? null);
        self::assertSame('req-500', $payload['error']['request_id'] ?? null);

        $logs = $this->readLogRecords($stream);
        self::assertCount(2, $logs);
        self::assertSame('error', $logs[0]['level'] ?? null);
        self::assertSame('http.request.unhandled_exception', $logs[0]['message'] ?? null);
        self::assertIsArray($logs[0]['context'] ?? null);
        self::assertSame(RuntimeException::class, $logs[0]['context']['exception'] ?? null);
        self::assertSame('req-500', $logs[0]['context']['request_id'] ?? null);
    }

    /**
     * @param resource $stream
     */
    private function createKernel(mixed $stream): Kernel
    {
        $router = new Router();
        $router->get('/health', static fn (Request $request): Response => Response::json([
            'status' => 'ok',
            'service' => 'php-clean-ledger',
            'timestamp' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(DateTimeInterface::ATOM),
        ]));

        return new Kernel($router, new JsonLogger($stream));
    }

    /**
     * @return resource
     */
    private function createMemoryStream(): mixed
    {
        $stream = fopen('php://memory', 'r+');
        self::assertNotFalse($stream);

        return $stream;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJson(string $json): array
    {
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * @param resource $stream
     * @return list<array<string, mixed>>
     */
    private function readLogRecords(mixed $stream): array
    {
        rewind($stream);
        $raw = stream_get_contents($stream);
        self::assertIsString($raw);

        $lines = array_values(array_filter(explode(PHP_EOL, trim($raw)), static fn (string $line): bool => $line !== ''));
        $records = [];

        foreach ($lines as $line) {
            $records[] = $this->decodeJson($line);
        }

        return $records;
    }
}
