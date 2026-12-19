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

final class HttpBrowserOptions
{
    /**
     * @var array<string, string>
     */
    private array $headers = [];

    private SimulatedOrigin|null $simulatedOrigin = null;

    private function __construct()
    {
    }

    public static function create(): self
    {
        return new self();
    }

    public function withHeader(string $name, string $value): self
    {
        $clone = clone $this;
        $clone->headers[strtolower($name)] = $value;

        return $clone;
    }

    public function withAcceptLanguage(string $value): self
    {
        return $this->withHeader('Accept-Language', $value);
    }

    /**
     * @return array<string, string>
     */
    public function headers(): array
    {
        return array_change_key_case($this->simulatedOrigin?->headers() ?? []) + $this->headers;
    }

    public function withSimulatedOrigin(string $origin): self
    {
        $clone = clone $this;
        $clone->simulatedOrigin = SimulatedOrigin::fromUri($origin);

        return $clone;
    }

    public function simulatedOrigin(): SimulatedOrigin|null
    {
        return $this->simulatedOrigin;
    }
}
