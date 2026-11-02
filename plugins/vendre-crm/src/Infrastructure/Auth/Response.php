<?php

declare(strict_types=1);

namespace Vendre\Crm\Infrastructure\Auth;

/**
 * HTTP response helper.
 *
 * Katteb: WordPress port can keep this for standalone rendering or
 * replace with WP_Admin/REST responses; business logic never touches
 * this class directly.
 */
class Response
{
    public int $status = 200;
    /** @var array<string, string> */
    public array $headers = [];
    public string $body = '';
    public string $contentType = 'text/html; charset=utf-8';

    public function __construct(string $body = '', int $status = 200, string $contentType = 'text/html; charset=utf-8')
    {
        $this->body = $body;
        $this->status = $status;
        $this->contentType = $contentType;
        $this->headers['Content-Type'] = $contentType;
    }

    public function header(string $name, string $value): self
    {
        $this->headers[$name] = $value;
        return $this;
    }

    public function withJson(mixed $data, int $status = 200): self
    {
        $this->status = $status;
        $this->contentType = 'application/json; charset=utf-8';
        $this->headers['Content-Type'] = $this->contentType;
        $this->body = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        return $this;
    }

    public function redirect(string $url, int $status = 302): self
    {
        $this->status = $status;
        $this->headers['Location'] = $url;
        $this->body = '';
        return $this;
    }

    public function send(): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $name => $value) {
            header(sprintf('%s: %s', $name, $value), true, $this->status);
        }
        echo $this->body;
    }
}
