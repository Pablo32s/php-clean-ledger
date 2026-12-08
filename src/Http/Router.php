<?php

declare(strict_types=1);

namespace App\Http;

use InvalidArgumentException;

final class Router
{
    /**
     * @var list<array{
     *     method: string,
     *     pattern: string,
     *     regex: string,
     *     handler: callable(Request): Response
     * }>
     */
    private array $routes = [];

    /**
     * @param callable(Request): Response $handler
     */
    public function add(string $method, string $pattern, callable $handler): void
    {
        $normalizedMethod = strtoupper(trim($method));
        if ($normalizedMethod === '') {
            throw new InvalidArgumentException('HTTP method must not be empty.');
        }

        $normalizedPattern = self::normalizePattern($pattern);

        $this->routes[] = [
            'method' => $normalizedMethod,
            'pattern' => $normalizedPattern,
            'regex' => self::compilePattern($normalizedPattern),
            'handler' => $handler,
        ];
    }

    /**
     * @param callable(Request): Response $handler
     */
    public function get(string $pattern, callable $handler): void
    {
        $this->add('GET', $pattern, $handler);
    }

    /**
     * @param callable(Request): Response $handler
     */
    public function post(string $pattern, callable $handler): void
    {
        $this->add('POST', $pattern, $handler);
    }

    /**
     * @param callable(Request): Response $handler
     */
    public function put(string $pattern, callable $handler): void
    {
        $this->add('PUT', $pattern, $handler);
    }

    /**
     * @param callable(Request): Response $handler
     */
    public function patch(string $pattern, callable $handler): void
    {
        $this->add('PATCH', $pattern, $handler);
    }

    /**
     * @param callable(Request): Response $handler
     */
    public function delete(string $pattern, callable $handler): void
    {
        $this->add('DELETE', $pattern, $handler);
    }

    /**
     * @return array{status: 'found', handler: callable(Request): Response, params: array<string, string>}
     *        |array{status: 'method_not_allowed', allowed: list<string>}
     *        |array{status: 'not_found'}
     */
    public function match(string $method, string $path): array
    {
        $normalizedMethod = strtoupper(trim($method));
        $normalizedPath = self::normalizePattern($path);
        $allowedMethods = [];

        foreach ($this->routes as $route) {
            if (preg_match($route['regex'], $normalizedPath, $matches) !== 1) {
                continue;
            }

            if ($route['method'] === $normalizedMethod) {
                $params = [];
                foreach ($matches as $key => $value) {
                    if (is_string($key)) {
                        $params[$key] = rawurldecode($value);
                    }
                }

                return [
                    'status' => 'found',
                    'handler' => $route['handler'],
                    'params' => $params,
                ];
            }

            $allowedMethods[$route['method']] = true;
        }

        if ($allowedMethods !== []) {
            $allowed = array_keys($allowedMethods);
            sort($allowed);

            return [
                'status' => 'method_not_allowed',
                'allowed' => $allowed,
            ];
        }

        return ['status' => 'not_found'];
    }

    private static function normalizePattern(string $pattern): string
    {
        $trimmed = '/' . ltrim(trim($pattern), '/');

        if ($trimmed !== '/') {
            $trimmed = rtrim($trimmed, '/');
        }

        return $trimmed === '' ? '/' : $trimmed;
    }

    private static function compilePattern(string $pattern): string
    {
        $parts = preg_split(
            '/(\{[a-zA-Z_][a-zA-Z0-9_]*\})/',
            $pattern,
            -1,
            PREG_SPLIT_DELIM_CAPTURE,
        );

        if ($parts === false) {
            throw new InvalidArgumentException(sprintf('Invalid route pattern: %s', $pattern));
        }

        $regex = '';
        foreach ($parts as $part) {
            if (preg_match('/^\{([a-zA-Z_][a-zA-Z0-9_]*)\}$/', $part, $paramMatch) === 1) {
                $regex .= sprintf('(?P<%s>[^/]+)', $paramMatch[1]);
            } else {
                $regex .= preg_quote($part, '#');
            }
        }

        return '#^' . $regex . '$#';
    }
}
