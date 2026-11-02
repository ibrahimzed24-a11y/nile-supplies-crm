<?php

declare(strict_types=1);

namespace Vendre\Crm\Infrastructure\Auth;

/**
 * Immutable HTTP request representation.
 *
 * Keeps HTTP details out of the domain layer so Katteb can swap the
 * request source (standalone PHP vs WordPress) without touching business
 * logic.
 */
class Request
{
    /** @var array<string, mixed> */
    private array $query;
    /** @var array<string, mixed> */
    private array $body;
    /** @var array<string, mixed> */
    private array $files;
    /** @var array<string, string> */
    private array $headers;

    public string $method;
    public string $uri;
    public string $path;
    public ?string $scheme;
    public ?string $host;

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $body
     * @param array<string, mixed> $files
     * @param array<string, string> $headers
     */
    public function __construct(
        string $method,
        string $uri,
        array $query = [],
        array $body = [],
        array $files = [],
        array $headers = [],
    ) {
        $this->method = strtoupper($method);
        $this->uri = $uri;
        $this->path = parse_url($uri, PHP_URL_PATH) ?? '/';
        $this->query = $query;
        $this->body = $body;
        $this->files = $files;
        $this->headers = $headers;
        $this->scheme = parse_url($uri, PHP_URL_SCHEME) ?? null;
        $this->host = parse_url($uri, PHP_URL_HOST) ?? null;
    }

    /**
     * Build a Request from the PHP superglobals.
     */
    public static function fromGlobals(): self
    {
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $uri = $_SERVER['REQUEST_URI'] ?? '/';
        $query = $_GET ?? [];
        $body = [];

        if ($method === 'POST' || $method === 'PUT' || $method === 'PATCH' || $method === 'DELETE') {
            $input = file_get_contents('php://input');
            if ($input !== false && $input !== '') {
                $decoded = json_decode($input, true);
                if (is_array($decoded)) {
                    $body = $decoded;
                } else {
                    parse_str($input, $parsed);
                    $body = $parsed;
                }
            }
            foreach ($_POST as $key => $value) {
                $body[$key] = $value;
            }
        }

        $files = $_FILES ?? [];
        $headers = [];

        foreach ($_SERVER as $key => $value) {
            if (str_starts_with($key, 'HTTP_')) {
                $name = str_replace(' ', '-', ucwords(strtolower(str_replace('_', ' ', substr($key, 5)))));
                $headers[$name] = (string) $value;
            }
        }
        if (isset($_SERVER['CONTENT_TYPE'])) {
            $headers['Content-Type'] = (string) $_SERVER['CONTENT_TYPE'];
        }
        if (isset($_SERVER['CONTENT_LENGTH'])) {
            $headers['Content-Length'] = (string) $_SERVER['CONTENT_LENGTH'];
        }

        return new self($method, $uri, $query, $body, $files, $headers);
    }

    /**
     * @param array<string, mixed> $default
     * @return mixed
     */
    public function query(string $key, mixed $default = null): mixed
    {
        return $this->query[$key] ?? $default;
    }

    /**
     * @param array<string, mixed> $default
     * @return mixed
     */
    public function input(string $key, mixed $default = null): mixed
    {
        return $this->body[$key] ?? $default;
    }

    public function all(): array
    {
        return array_merge($this->query, $this->body);
    }

    public function header(string $key, string $default = ''): string
    {
        $keyLower = strtolower($key);
        foreach ($this->headers as $name => $value) {
            if (strtolower($name) === $keyLower) {
                return $value;
            }
        }
        return $default;
    }

    public function file(string $key): ?array
    {
        return $this->files[$key] ?? null;
    }

    public function isPost(): bool
    {
        return $this->method === 'POST';
    }

    public function isGet(): bool
    {
        return $this->method === 'GET';
    }

    public function isAjax(): bool
    {
        return str_contains($this->header('X-Requested-With'), 'XMLHttpRequest');
    }
}
