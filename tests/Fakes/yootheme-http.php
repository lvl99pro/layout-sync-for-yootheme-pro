<?php

declare(strict_types=1);

// Minimal stand-ins for YOOtheme's HTTP message classes, for unit tests only (never shipped).
// Same method names and semantics as the parts the controller uses.

namespace YOOtheme\Http;

if (!class_exists(Request::class)) {
    final class Request
    {
        /** @param array<string, mixed> $params */
        public function __construct(private readonly array $params = []) {}

        public function getParam(string $key, mixed $default = null): mixed
        {
            return array_key_exists($key, $this->params) ? $this->params[$key] : $default;
        }
    }
}

if (!class_exists(Response::class)) {
    final class Response
    {
        public mixed $data = null;

        public int $status = 200;

        public function withJson(mixed $data, ?int $status = null, int $options = 0): static
        {
            $response = clone $this;
            $response->data = json_decode((string) json_encode($data), true);
            $response->status = $status ?? $this->status;

            return $response;
        }
    }
}
