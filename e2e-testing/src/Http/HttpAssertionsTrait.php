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

use PHPUnit\Framework\Assert;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Contracts\HttpClient\ResponseInterface;

trait HttpAssertionsTrait
{
    public function assertResponseStatusCodeSame(int $expected, ResponseInterface $response, bool $showDetails = false): void
    {
        $actual = $response->getStatusCode();
        $message = '';

        if ($actual !== $expected) {
            $description = $this->describeResponseBody($response->getContent(false), $showDetails);
            $message = \sprintf("Expected HTTP %d, received HTTP %d.\n%s", $expected, $actual, $description);
        }

        Assert::assertSame($expected, $actual, $message);
    }

    /**
     * @return array<mixed>
     */
    public function assertJsonResponse(int $expected, ResponseInterface $response, bool $showDetails = false): array
    {
        $this->assertResponseStatusCodeSame($expected, $response, $showDetails);

        // Unbuffered responses can only be read once
        $body = $response->getContent(false);

        try {
            $data = json_decode($body, true, 512, JSON_BIGINT_AS_STRING | JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            $description = $this->describeInvalidJson($body, $exception, $showDetails);
            Assert::fail(\sprintf('Expected a JSON object or array for HTTP %d, received %s', $expected, $description));
        }

        if (!\is_array($data)) {
            Assert::fail(\sprintf('Expected a JSON object or array for HTTP %d, received JSON %s.', $expected, get_debug_type($data)));
        }

        return $data;
    }

    private function describeResponseBody(string $body, bool $showDetails): string
    {
        if (\strlen($body) > 65_536) {
            return \sprintf('body omitted, %d bytes', \strlen($body));
        }

        try {
            $data = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            return $this->describeInvalidJson($body, $exception, $showDetails);
        }

        if (!\is_array($data)) {
            return 'JSON '.get_debug_type($data);
        }

        $type = str_starts_with(ltrim($body), '{') ? 'object' : 'array';
        $summary = \sprintf('JSON %s, %d bytes', $type, \strlen($body));
        $violations = $data['violations'] ?? null;

        if (\is_array($violations)) {
            $summary .= \sprintf(', validation errors: %d', \count($violations));
        }

        if (!$showDetails) {
            return $summary;
        }

        $details = $this->responseFields($data, ['title', 'detail', 'message']);

        if (\is_array($violations)) {
            foreach (\array_slice($violations, 0, 5) as $violation) {
                if (\is_array($violation)) {
                    $details['violations'][] = $this->responseFields($violation, ['propertyPath', 'message']);
                }
            }
        }

        return $details ? $summary."\n".json_encode($details, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) : $summary;
    }

    private function describeInvalidJson(string $body, \JsonException $exception, bool $showDetails): string
    {
        if ('' === $body) {
            return 'an empty body';
        }

        if (!str_starts_with(ltrim($body), '<')) {
            return \sprintf('invalid JSON (%s), %d bytes', $exception->getMessage(), \strlen($body));
        }

        $summary = \sprintf('HTML or XML, %d bytes', \strlen($body));

        if ($showDetails && \strlen($body) <= 65_536) {
            $crawler = new Crawler();
            $crawler->addHtmlContent($body, 'UTF-8');

            foreach (['title', 'h1'] as $tag) {
                $text = $crawler->filterXPath('//'.$tag)->first()->text('');

                if ('' !== $text) {
                    $summary .= "\n".$tag.': '.$this->safeResponseText($text);
                }
            }
        }

        return $summary;
    }

    /**
     * @param array<mixed> $data
     * @param list<string> $fields
     *
     * @return array<string, string>
     */
    private function responseFields(array $data, array $fields): array
    {
        $details = [];

        foreach ($fields as $field) {
            if (\is_string($data[$field] ?? null)) {
                $details[$field] = $this->safeResponseText($data[$field]);
            }
        }

        return $details;
    }

    private function safeResponseText(string $text): string
    {
        // Discard the whole field if it appears to contain credentials or a URL
        if (preg_match('~authorization|bearer|basic\s|password|passwd|secret|token|cookie|api[-_ ]?key|://|[a-z0-9_=-]{32,}|[\x00-\x1f]~i', $text)) {
            return '[redacted]';
        }

        $excerpt = mb_substr($text, 0, 200, 'UTF-8');

        return $excerpt === $text ? $text : $excerpt.'…';
    }
}
