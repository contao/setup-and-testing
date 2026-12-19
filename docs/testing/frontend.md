# Frontend tests and HTTP requests

This page covers frontend testing in a Managed Edition. For an existing project, use its URL as shown in [the application guide](../guides/web-application.md). The same isolated Contao installation can serve frontend and backend tests. Prepare the page structure and content through recipe fixtures, and add project files such as templates and assets through recipe file mappings. Then visit a frontend URL with the generic browser:

```php
$browser = self::managedEdition()->createBrowser();
$browser->visit('/');

$this->assertSelectorTextContains('h1', 'Welcome');
```

## Test HTTP and JSON endpoints

Both Managed Editions and general applications provide `send()` and `createHttpBrowser()`. Use `HttpRequest` to send normal HTTP headers, arbitrary methods and request bodies:

```php
use Contao\E2eTesting\Http\HttpRequest;

$request = HttpRequest::json('POST', '/api/example')
    ->withBearerToken($token)
    ->withJson(['title' => 'Example']);

$response = self::managedEdition()->send($request);

$data = $this->assertJsonResponse(201, $response);
$this->assertSame('Example', $data['title']);
```

`HttpRequest::json()` sets `Accept: application/json`. Without `withJson()`, it sends no body and adds no JSON content type. Symfony HttpClient supplies its default form content type for POST requests without a body. `withJson()` encodes the supplied value and defaults both `Accept` and `Content-Type` to `application/json`, preserving explicitly supplied media types such as `application/ld+json`. Passing `null` to `withJson()` sends the JSON value `null`. Omit that call when there is no body.

For other content, use `HttpRequest::create($method, $path)->withHeaders($headers)->withBody($content)`. `HttpRequest::get($path)` remains available. Header replacement is case-insensitive and all `with…()` methods return new requests.

Responses use Symfony HttpClient's `ResponseInterface`. Call `toArray(false)` or `getContent(false)` to inspect error responses without throwing for their HTTP status. Redirects are not followed automatically.

### Check response status and JSON

Use `assertJsonResponse()` when you expect a JSON object or array. It checks the status and returns the decoded array. For an empty response, check only the status.

```php
$this->assertResponseStatusCodeSame(204, $response);
```

Both assertions accept expected 4xx and 5xx statuses. A successful status check leaves the body unread. The JSON assertion reads it once, so it also works with Symfony’s `buffer` option set to `false`. Keep the returned array if you need the data again. An unbuffered response cannot be read a second time.

By default, failures report the status and describe the response without printing application text, request URLs or headers. For example, a 422 response with a `violations` array reports the number of validation errors. The JSON assertion distinguishes an empty body, an HTML page, a JSON scalar and malformed JSON.

For a trusted test endpoint, opt into more detail on either assertion.

```php
$data = $this->assertJsonResponse(201, $response, showDetails: true);
```

On a status mismatch, this includes selected JSON error fields and up to five validation messages with their property paths. For an HTML error page, it shows the title and first heading. Each field is limited to 200 characters. Responses larger than 64 KiB omit these details.

Fields with recognizable credentials or URLs are redacted. Application messages can still contain private data, so leave `showDetails` disabled when a response might echo sensitive input.

The application test cases include both assertions through `ApplicationTestTrait`. In a standalone PHPUnit test, use `Contao\E2eTesting\Http\HttpAssertionsTrait` directly.

### Send JSON-LD and merge patches

Supply the endpoint and bearer token from your test setup. To test anonymous access, omit `withBearerToken()`. For example, create an article and then check that a different user cannot change its title.

```php
$edition = self::managedEdition();
$create = HttpRequest::jsonLd('POST', '/contao/api/dc/article')
    ->withBearerToken($authorToken)
    ->withJson($article);

$data = $this->assertJsonResponse(201, $edition->send($create));

$patch = HttpRequest::mergePatch($data['@id'])
    ->withBearerToken($readerToken)
    ->withJson(['title' => 'Updated title']);

$this->assertResponseStatusCodeSame(403, $edition->send($patch));
```

`jsonLd()` requests `application/ld+json` and uses it as the default content type for `withJson()`. `mergePatch()` requests the same response format and sends `application/merge-patch+json`. You can override either header. For example, use `HttpRequest::get($path)->withHeader('Accept', 'application/vnd.openapi+json')` to request an OpenAPI document.

### Upload a file

Pass the complete endpoint and a local fixture path to `upload()`. It reads the file and builds a PUT request with an `application/octet-stream` body and a JSON-LD response preference. Send the request separately so the test can check any expected status.

```php
$request = HttpRequest::upload('/contao/api/files/by-path/images/photo.jpg', __DIR__.'/fixtures/photo.jpg')
    ->withBearerToken($token);

$response = self::managedEdition()->send($request);
$file = $this->assertJsonResponse(200, $response);
$this->assertArrayHasKey('uuid', $file['metadata']);
```

If you already have the bytes, use `HttpRequest::jsonLd('PUT', $path)->withBinary($bytes)`. Set an explicit `Content-Type` header to send a different media type.

## Test HTML without JavaScript

For HTTP tests without JavaScript, use Symfony's BrowserKit client:

```php
$browser = self::managedEdition()->createHttpBrowser();
$crawler = $browser->request('GET', '/');

$this->assertSame(200, $browser->getInternalResponse()->getStatusCode());
$this->assertSame('Example', trim($crawler->filterXPath('//head/title')->text()));
```

For a general application, use `self::application()` with the same methods. All requests use the configured application URL.

### Set default request headers

Use `HttpBrowserOptions` when several BrowserKit requests need the same headers. For example, request HTML in Swiss German with German as a fallback, then override the response format for a single request.

```php
use Contao\E2eTesting\Http\HttpBrowserOptions;

$options = HttpBrowserOptions::create()
    ->withAcceptLanguage('de-CH,de;q=0.9')
    ->withHeader('Accept', 'text/html');

$browser = self::managedEdition()->createHttpBrowser($options);
$browser->request('GET', '/');
$browser->request('GET', '/feed', server: ['HTTP_ACCEPT' => 'application/xml']);
$browser->request('GET', '/news');
```

The feed request keeps the language preference. The news request uses `text/html` again. Use standard HTTP header names with `withHeader()` and BrowserKit server parameter names for individual overrides. Header names are case-insensitive, and `withAcceptLanguage()` sets the `Accept-Language` header.

Defaults also apply when you follow a redirect within the configured application. The client does not send these defaults to other servers. To test domain-based routing with the same headers, pass `$options->withSimulatedOrigin('https://example.local')` to `createHttpBrowser()` after enabling simulated origins as described below.

## Simulate a public origin

Use this for HTTP and BrowserKit tests that depend on domain-based routing, HTTPS detection or generated absolute URLs while the application runs on a local HTTP server.

Enable simulated origins on the managed configuration, usually in your [shared test base class](phpunit.md#enable-simulated-origins-in-a-shared-base-class):

```php
$config = ManagedEditionConfig::create($recipe, $projectRoot)->withSimulatedOrigins();
```

This opt-in adds a bundled Symfony configuration fragment to the isolated installation. It trusts only loopback proxies (`127.0.0.1` and `::1`) and the forwarded host, scheme and port headers. Enabling it refreshes cached application configuration without rebuilding Composer dependencies. It is disabled by default.

Choose the public origin independently for each request:

```php
use Contao\E2eTesting\Http\HttpRequest;

$response = self::managedEdition()->send(
    HttpRequest::json('POST', '/api/example')
        ->withSimulatedOrigin('https://example.local')
        ->withJson(['title' => 'Example']),
);
```

Use the same origin format for a BrowserKit client:

```php
use Contao\E2eTesting\Http\HttpBrowserOptions;

$options = HttpBrowserOptions::create()->withSimulatedOrigin('https://example.local');
$browser = self::managedEdition()->createHttpBrowser($options);
$browser->request('GET', '//');
```

Options are immutable and can be reused across clients. Every `with…()` method returns a clone, so changing an origin leaves existing options and clients unchanged.

The helpers construct `X-Forwarded-Host`, `X-Forwarded-Proto` and `X-Forwarded-Port`. Symfony sees the requested public origin while the connection continues to use the local HTTP server. Origins accept HTTP or HTTPS, a hostname and an optional port, for example `https://example.local:8443`. Paths, credentials, queries and fragments do not belong in the origin. Request paths, including `//`, are preserved.

HTTP requests and BrowserKit leave redirects unfollowed by default, so you can assert the public `Location` URL. Calling BrowserKit's `followRedirect()` maps absolute and protocol-relative URLs for that simulated origin back to the local server and preserves their paths and queries. Forwarded headers are scoped to the configured server and are not sent when the client navigates to another server.

Requests and clients without a simulated origin keep using the ordinary application URL. This simulates the origin seen by Symfony while the connection uses the application’s actual transport. The HTTP `Origin` header remains a normal request header that you can set with `withHeader()`.

Playwright uses the application's actual URL for navigation, cookies and cross-origin rules. Tests that need a particular domain or HTTPS in a real browser should configure their test server accordingly and connect through `ApplicationConfig::create($url)`.

The helpers are also available on existing applications. Those applications must supply their own trusted proxy configuration. The framework never installs configuration into an external application. See [Symfony's trusted proxy configuration](https://symfony.com/doc/current/deployment/proxies.html) for how forwarded headers are interpreted.

## Test a page domain

For HTTP tests that need a particular Contao page domain, send the `Host` header:

```php
$response = self::managedEdition()->send(
    HttpRequest::get('/')->withHeader('Host', 'example.test'),
);
```

This changes the hostname received by the application while the connection still uses the local server URL. The HTTP `Origin` header can also be supplied through `withHeader()` when testing cross-origin requests.

For BrowserKit, use an absolute request URL when overriding `Host` so BrowserKit keeps the connection pointed at the local server:

```php
$application = self::managedEdition();
$browser = $application->createHttpBrowser();
$browser->request('GET', $application->uri('/'), server: ['HTTP_HOST' => 'example.test']);
```

Playwright uses the application's actual URL for navigation, cookies and redirects. To test a particular domain or HTTPS in a real browser, configure your test server accordingly and connect through `ApplicationConfig::create($url)`.
