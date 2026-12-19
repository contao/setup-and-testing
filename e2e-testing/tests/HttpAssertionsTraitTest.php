<?php

declare(strict_types=1);

/*
 * This file is part of Contao.
 *
 * (c) Leo Feyer
 *
 * @license LGPL-3.0-or-later
 */

namespace Contao\E2eTesting\Tests;

use Contao\E2eTesting\Http\HttpAssertionsTrait;
use PHPUnit\Exception;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class HttpAssertionsTraitTest extends TestCase
{
    use HttpAssertionsTrait;

    public function testHandlesErrorsAndEmptyResponses(): void
    {
        $client = new MockHttpClient([
            new MockResponse('{"error":true}', ['http_code' => 403]),
            new MockResponse('[]', ['http_code' => 500]),
            new MockResponse('', ['http_code' => 204]),
        ]);
        $response = $client->request('GET', '/');
        $this->assertSame(['error' => true], $this->assertJsonResponse(403, $response));
        $this->assertSame('{"error":true}', $response->getContent(false));
        $this->assertSame([], $this->assertJsonResponse(500, $client->request('GET', '/')));
        $this->assertResponseStatusCodeSame(204, $client->request('GET', '/'));
    }

    public static function failures(): iterable
    {
        yield [500, '<html>Bearer secret</html>', "HTTP 500.\nHTML"];
        yield [200, '<html>secret</html>', 'HTML'];
        yield [200, '{"token":"secret"', 'invalid JSON'];
        yield [200, '', 'empty body'];
        yield [200, '"secret"', 'JSON string'];
        yield [401, '{"password":"secret"}', 'HTTP 401'];
    }

    #[DataProvider('failures')]
    public function testSafeDiagnostics(int $status, string $body, string $expected): void
    {
        $message = $this->failureMessage($status, $body);
        $this->assertStringContainsString($expected, $message);
        $this->assertStringNotContainsString('secret', $message);
    }

    public function testSuccessfulStatusLeavesUnbufferedBodyAvailable(): void
    {
        $client = new MockHttpClient(new MockResponse('{"id":123456789012345678901}', ['http_code' => 422]));
        $response = $client->request('GET', '/', ['buffer' => false]);
        $this->assertResponseStatusCodeSame(422, $response);
        $this->assertSame(['id' => '123456789012345678901'], $this->assertJsonResponse(422, $response));
    }

    public function testValidationDiagnosticsLimitDetailsAndExcludeCredentials(): void
    {
        $body = json_encode(
            [
                'title' => 'Validation failed',
                'detail' => 'Bearer abc123',
                'message' => 'https://user:pass@example.com/',
                'password' => 'private',
                'violations' => [
                    ['propertyPath' => 'title', 'message' => 'Required', 'invalidValue' => 'private'],
                    ['message' => 'Authorization: Basic xyz'],
                    ['message' => 'Cookie: session=xyz'],
                    ['message' => 'api_key=xyz'],
                    ['message' => str_repeat('é ', 101).'end'],
                    ['message' => 'sixth'],
                ],
            ],
            JSON_THROW_ON_ERROR,
        );

        $summary = $this->failureMessage(422, $body);
        $this->assertStringContainsString('JSON object', $summary);
        $this->assertStringContainsString('validation errors: 6', $summary);
        $this->assertStringNotContainsString('Validation failed', $summary);
        $this->assertStringNotContainsString('Required', $summary);

        $details = $this->failureMessage(422, $body, true);
        $this->assertStringContainsString('"title": "Validation failed"', $details);
        $this->assertStringContainsString('"propertyPath": "title"', $details);
        $this->assertStringContainsString('"message": "Required"', $details);
        $this->assertStringContainsString('[redacted]', $details);
        $this->assertStringContainsString('…', $details);

        foreach (['secret', 'abc123', 'xyz', 'private', 'sixth', 'end', 'user:pass'] as $sensitive) {
            $this->assertStringNotContainsString($sensitive, $details);
        }
    }

    public function testHtmlDetailsShowOnlyTheTitleAndHeading(): void
    {
        $body = '<title>Server &amp; application</title><h1>Unexpected error</h1><p>private</p>';
        $this->assertStringNotContainsString('Server', $this->failureMessage(500, $body));

        $message = $this->failureMessage(200, $body, true);
        $this->assertStringContainsString('Server & application', $message);
        $this->assertStringContainsString('Unexpected error', $message);
        $this->assertStringNotContainsString('private', $message);
        $this->assertStringNotContainsString('abc123', $this->failureMessage(500, '<title>Bearer abc123</title>', true));
    }

    public function testMalformedAndOversizedResponsesNeverIncludeRawContent(): void
    {
        $message = $this->failureMessage(200, '{"detail":"private"', true);
        $this->assertStringContainsString('Syntax error', $message);
        $this->assertStringNotContainsString('private', $message);
        $this->assertStringContainsString('body omitted', $this->failureMessage(500, str_repeat('x', 65537), true));
    }

    private function failureMessage(int $status, string $body, bool $showDetails = false): string
    {
        $client = new MockHttpClient(new MockResponse($body, ['http_code' => $status]));
        $response = $client->request('GET', 'https://user:secret@example.test/', ['buffer' => false, 'headers' => ['Authorization' => 'Bearer secret']]);

        try {
            $this->assertJsonResponse(200, $response, $showDetails);
        } catch (Exception $error) {
            return $error->getMessage();
        }

        $this->fail('Expected an assertion failure.');
    }
}
