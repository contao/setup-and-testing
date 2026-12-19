<?php

declare(strict_types=1);

/*
 * This file is part of Contao.
 *
 * (c) Leo Feyer
 *
 * @license LGPL-3.0-or-later
 */

namespace Contao\E2eTesting\Http;

final readonly class HttpRequest
{
    /**
     * @param array<string, string> $headers
     */
    private function __construct(
        public string $method,
        public string $path,
        public array $headers = [],
        public string|null $body = null,
        private string $jsonContentType = 'application/json',
    ) {
    }

    public static function create(string $method, string $path): self
    {
        return new self(strtoupper($method), $path);
    }

    public static function get(string $path): self
    {
        return self::create('GET', $path);
    }

    public static function json(string $method, string $path): self
    {
        return self::create($method, $path)->withHeader('Accept', 'application/json');
    }

    public static function jsonLd(string $method, string $path): self
    {
        return new self(strtoupper($method), $path, ['Accept' => 'application/ld+json'], jsonContentType: 'application/ld+json');
    }

    public static function mergePatch(string $path): self
    {
        return self::jsonLd('PATCH', $path)->withHeader('Content-Type', 'application/merge-patch+json');
    }

    public static function upload(string $path, string $file): self
    {
        $contents = is_file($file) ? @file_get_contents($file) : false;

        if (false === $contents) {
            throw new \RuntimeException(\sprintf('Could not read upload file "%s".', $file));
        }

        return self::jsonLd('PUT', $path)->withBinary($contents);
    }

    public function withBearerToken(#[\SensitiveParameter] string $token): self
    {
        return $this->withHeader('Authorization', 'Bearer '.$token);
    }

    public function withBinary(string $contents): self
    {
        $request = $this->withBody($contents);

        return $this->hasHeader('Content-Type') ? $request : $request->withHeader('Content-Type', 'application/octet-stream');
    }

    public function withSimulatedOrigin(string $origin): self
    {
        return $this->withHeaders(SimulatedOrigin::fromUri($origin)->headers());
    }

    public function withHeader(string $name, string $value): self
    {
        return $this->withHeaders([$name => $value]);
    }

    /**
     * @param array<string, string> $headers
     */
    public function withHeaders(array $headers): self
    {
        $merged = $this->headers;

        foreach ($headers as $name => $value) {
            foreach (array_keys($merged) as $existing) {
                if (0 === strcasecmp($name, $existing)) {
                    unset($merged[$existing]);
                }
            }

            $merged[$name] = $value;
        }

        return new self($this->method, $this->path, $merged, $this->body, $this->jsonContentType);
    }

    public function withBody(string|null $body): self
    {
        return new self($this->method, $this->path, $this->headers, $body, $this->jsonContentType);
    }

    public function withJson(mixed $body): self
    {
        $request = $this->withBody(json_encode($body, JSON_THROW_ON_ERROR));

        foreach (['Accept' => 'application/json', 'Content-Type' => $this->jsonContentType] as $name => $type) {
            if (!$request->hasHeader($name)) {
                $request = $request->withHeader($name, $type);
            }
        }

        return $request;
    }

    private function hasHeader(string $name): bool
    {
        foreach (array_keys($this->headers) as $existing) {
            if (0 === strcasecmp($name, $existing)) {
                return true;
            }
        }

        return false;
    }
}
