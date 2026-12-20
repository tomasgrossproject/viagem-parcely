<?php

declare(strict_types=1);

namespace Viagem\Http;

final class Response
{
    public function __construct(
        public readonly int $status,
        public readonly string $body,
        public readonly array $headers = [],
    ) {
    }

    public static function json(mixed $data, int $status = 200, int $maxAge = 0): self
    {
        $headers = ['Content-Type' => 'application/json; charset=utf-8'];
        if ($maxAge > 0) {
            $headers['Cache-Control'] = "public, max-age=$maxAge";
        }
        return new self($status, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $headers);
    }

    public static function error(int $status, string $message): self
    {
        return self::json(['chyba' => $message], $status);
    }

    public function send(): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $name => $value) {
            header("$name: $value");
        }
        echo $this->body;
    }
}
