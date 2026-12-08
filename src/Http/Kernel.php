<?php

declare(strict_types=1);

namespace App\Http;

use App\Domain\Exception\AccountNotFoundException;
use App\Domain\Exception\ConcurrencyConflictException;
use App\Domain\Exception\DomainValidationException;
use App\Domain\Exception\InsufficientFundsException;
use App\Observability\LoggerInterface;
use App\Security\Exception\ForbiddenException;
use App\Security\Exception\UnauthorizedException;
use Throwable;

final readonly class Kernel
{
    public function __construct(
        private Router $router,
        private LoggerInterface $logger,
    ) {}

    public function handle(Request $request): Response
    {
        $startedAt = hrtime(true);

        try {
            $match = $this->router->match($request->method, $request->path);

            $response = match ($match['status']) {
                'found' => ($match['handler'])($request->withRouteParams($match['params'])),
                'method_not_allowed' => Response::json(
                    data: [
                        'error' => [
                            'code' => 'method_not_allowed',
                            'message' => 'Method not allowed',
                            'request_id' => $request->requestId,
                        ],
                    ],
                    status: 405,
                    headers: ['Allow' => implode(', ', $match['allowed'])],
                ),
                'not_found' => Response::json(
                    data: [
                        'error' => [
                            'code' => 'not_found',
                            'message' => 'Route not found',
                            'request_id' => $request->requestId,
                        ],
                    ],
                    status: 404,
                ),
            };
        } catch (UnauthorizedException) {
            $response = Response::json(['error' => 'unauthorized'], 401);
        } catch (ForbiddenException) {
            $response = Response::json(['error' => 'forbidden'], 403);
        } catch (AccountNotFoundException $exception) {
            $response = $this->errorResponse(404, 'account_not_found', $exception->getMessage(), $request->requestId);
        } catch (ConcurrencyConflictException $exception) {
            $response = $this->errorResponse(409, 'concurrency_conflict', $exception->getMessage(), $request->requestId);
        } catch (InsufficientFundsException $exception) {
            $response = $this->errorResponse(422, 'insufficient_funds', $exception->getMessage(), $request->requestId);
        } catch (DomainValidationException $exception) {
            $response = $this->errorResponse(422, 'validation_error', $exception->getMessage(), $request->requestId);
        } catch (Throwable $exception) {
            $this->logger->error('http.request.unhandled_exception', [
                'request_id' => $request->requestId,
                'method' => $request->method,
                'path' => $request->path,
                'exception' => $exception::class,
                'error_message' => $exception->getMessage(),
                'file' => $exception->getFile(),
                'line' => $exception->getLine(),
            ]);

            $response = $this->errorResponse(500, 'internal_error', 'Internal server error', $request->requestId);
        }

        $response = $response->withHeader('X-Request-ID', $request->requestId);

        $durationMs = round((hrtime(true) - $startedAt) / 1_000_000, 2);
        $logContext = [
            'request_id' => $request->requestId,
            'method' => $request->method,
            'path' => $request->path,
            'status' => $response->status,
            'duration_ms' => $durationMs,
        ];

        if ($response->status >= 500) {
            $this->logger->error('http.request.completed', $logContext);
        } elseif ($response->status >= 400) {
            $this->logger->warning('http.request.completed', $logContext);
        } else {
            $this->logger->info('http.request.completed', $logContext);
        }

        return $response;
    }

    private function errorResponse(int $status, string $code, string $message, string $requestId): Response
    {
        return Response::json(
            data: [
                'error' => [
                    'code' => $code,
                    'message' => $message,
                    'request_id' => $requestId,
                ],
            ],
            status: $status,
        );
    }
}
