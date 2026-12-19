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

use Contao\E2eTesting\Application\ApplicationInterface;
use Contao\E2eTesting\Application\ApplicationRuntime;
use Contao\E2eTesting\Application\LocalApplicationConfig;
use Contao\E2eTesting\Browser\BackendBrowser;
use Contao\E2eTesting\Browser\BackendLoginSessionCache;
use Contao\E2eTesting\Browser\BrowserType;
use Contao\E2eTesting\Browser\Session\CookieSessionStorage;
use Contao\E2eTesting\Browser\Session\PhpSessionStorage;
use Contao\E2eTesting\Browser\Session\SessionCache;
use Contao\E2eTesting\Http\PhpServerConfig;
use Contao\InstallationRecipe\Cache\InMemoryCache;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class BackendLoginIntegrationTest extends TestCase
{
    private const SESSION_COOKIE_NAME = 'contao_test_session';

    private string $directory;

    private ApplicationRuntime $runtime;

    private ApplicationInterface $application;

    private InMemoryCache $cache;

    protected function setUp(): void
    {
        if ('1' !== getenv('CONTAO_E2E_BROWSER_TESTS')) {
            $this->markTestSkipped('Enable CONTAO_E2E_BROWSER_TESTS to run browser integration tests.');
        }

        $this->directory = sys_get_temp_dir().'/backend login '.bin2hex(random_bytes(6));
        (new Filesystem())->mirror(__DIR__.'/Fixtures/backend-login', $this->directory);
        $this->runtime = ApplicationRuntime::create();
        $this->cache = new InMemoryCache();
        $this->application = $this->runtime->createApplication($this->applicationConfig());
    }

    protected function tearDown(): void
    {
        if (isset($this->application)) {
            $this->application->release();
        }

        if (isset($this->runtime)) {
            $this->runtime->close();
        }

        if (isset($this->directory)) {
            (new Filesystem())->remove($this->directory);
        }
    }

    /**
     * @return iterable<string, array{BrowserType}>
     */
    public static function browsers(): iterable
    {
        yield 'Firefox' => [BrowserType::Firefox];
        yield 'Chromium' => [BrowserType::Chromium];
    }

    #[DataProvider('browsers')]
    public function testReusesACleanSessionAfterAResetAndServerRestart(BrowserType $type): void
    {
        $logins = [];
        $afterLogin = function (BackendBrowser $backend) use (&$logins): void {
            $this->assertSame('k.jones', $backend->page()->locator('h1')->textContent());
            $logins[] = $backend;
        };
        $first = $this->backend($type);
        $this->assertSame($first, $first->loginOrReuseSessionAs(afterLogin: $afterLogin));
        $this->assertSame('k.jones', $first->page()->locator('h1')->textContent());
        $first->visit('/mutate');
        $this->application->browserRuntime()->reset();
        (new Filesystem())->remove($this->directory.'/var/sessions');
        $this->application->release();
        $this->application = $this->runtime->createApplication($this->applicationConfig());

        $second = $this->backend($type)->loginOrReuseSessionAs(afterLogin: $afterLogin);
        $this->assertSame('k.jones', $second->page()->locator('h1')->textContent());
        $this->assertSame('clean', $second->page()->locator('#state')->textContent());
        $this->assertSame('1', file_get_contents($this->directory.'/logins'));
        $firstId = $this->sessionId($second);
        $third = $this->backend($type)->loginOrReuseSessionAs('k.jones', afterLogin: $afterLogin);
        $this->assertNotSame($firstId, $this->sessionId($third));
        $second->visit('/mutate');
        $third->visit('/contao');
        $this->assertSame('clean', $third->page()->locator('#state')->textContent());
        $this->assertSame([$first], $logins);
    }

    #[DataProvider('browsers')]
    public function testReusesASessionOnTheRequestedPath(BrowserType $type): void
    {
        $logins = [];
        $afterLogin = function (BackendBrowser $backend) use (&$logins): void {
            $this->assertSame('k.jones', $backend->page()->locator('h1')->textContent());
            $this->assertSame('/contao', parse_url($backend->page()->url(), PHP_URL_PATH));
            $logins[] = $backend;
        };

        $first = $this->backend($type)->loginOrReuseSessionAs(afterLogin: $afterLogin, path: '/custom');
        $this->assertSame('/custom', parse_url($first->page()->url(), PHP_URL_PATH));

        $second = $this->backend($type)->loginOrReuseSessionAs(afterLogin: $afterLogin, path: '/custom');
        $this->assertSame('/custom', parse_url($second->page()->url(), PHP_URL_PATH));
        $this->assertSame('k.jones', $second->page()->locator('h1')->textContent());
        $this->assertSame('1', file_get_contents($this->directory.'/logins'));
        $this->assertSame([$first], $logins);
    }

    public function testInvalidRemoteSessionFallsBackToLoginAndSwitchesUsers(): void
    {
        $cache = new BackendLoginSessionCache($this->cache, new SessionCache($this->cache, 'remote', new CookieSessionStorage()));
        $first = new BackendBrowser($this->application->createBrowser(), $cache);
        $first->loginOrReuseSessionAs('k.jones');
        $first->visit('/contao/logout');

        $second = new BackendBrowser($this->application->createBrowser(), $cache);
        $logins = [];
        $second->loginOrReuseSessionAs('k.jones', afterLogin: function (BackendBrowser $backend) use (&$logins): void {
            $this->assertSame('k.jones', $backend->page()->locator('h1')->textContent());
            $logins[] = $backend;
        });
        $this->assertSame([$second], $logins);
        $this->assertSame('2', file_get_contents($this->directory.'/logins'));
        $second->loginOrReuseSessionAs('other', 'custom');
        $this->assertSame('other', $second->page()->locator('h1')->textContent());
        $second->loginOrReuseSessionAs('k.jones');
        $this->assertSame('k.jones', $second->page()->locator('h1')->textContent());
        $this->assertSame('3', file_get_contents($this->directory.'/logins'));
    }

    #[DataProvider('browsers')]
    public function testRecordMenuTargetsOnlyTheControlledMenu(BrowserType $type): void
    {
        $backend = $this->backend($type);
        $page = $backend->page();
        $page->setContent(<<<'HTML'
            <style>.operations-menu:not(.show) { display: none }</style>
            <div id="other">
                <button data-contao--operations-menu-target="controller" aria-controls="first" aria-expanded="true">Open</button>
                <div id="first" class="operations-menu show"><button title="Copy">Wrong</button></div>
            </div>
            <div id="record">
                <div class="operations">
                    <button data-contao--operations-menu-target="controller" aria-controls="placeholder" aria-expanded="false">Open</button>
                    <div class="operations-menu" id="placeholder"></div>
                </div>
            </div>
            <template id="loaded">
                <div class="operations">
                    <button data-contao--operations-menu-target="controller" aria-controls="target" aria-expanded="true"
                        onclick="document.getElementById('target').classList.remove('show')">Close</button>
                </div>
                <div id="target" class="operations-menu show">
                    <button hidden title="Copy">Hidden</button>
                    <button title="Copy record" onclick="this.textContent='Copied'">Copy</button>
                    <a title='Edit "item" now' href="#" onclick="this.textContent='Edited'">Edit</a>
                    <button title="Different operation">Move</button>
                    <form><button type="submit"><span>Move</span> record</button></form>
                    <a href="#">Duplicate record</a>
                </div>
            </template>
            <script>
                document.querySelector('#record button').onclick = () => requestAnimationFrame(() => {
                    const content = document.querySelector('#loaded').content.cloneNode(true);
                    document.body.append(content.querySelector('#target'));
                    document.querySelector('#record .operations').replaceWith(content);
                });
                document.addEventListener('click', event => {
                    if (!event.target.closest('#target')) return;
                    event.preventDefault();
                    event.target.closest('button, a').setAttribute('data-clicked', 'true');
                    document.dispatchEvent(new Event('turbo:load'));
                });
            </script>
            HTML);
        $record = $page->locator('#record');
        $menu = $backend->openRecordOperations($record);
        $this->assertSame('target', $menu->getAttribute('id'));
        $backend->submitRecordOperation($record, 'Copy');
        $backend->submitRecordOperation($record, 'Edit "item"');
        $backend->submitRecordOperation($record, 'Move');
        $backend->submitRecordOperation($record, 'Duplicate');
        $this->assertSame('Copied', $menu->locator('button[title^="Copy"]:visible')->textContent());
        $this->assertSame('Edited', $menu->locator('a[title]')->textContent());
        $this->assertSame('true', $menu->locator('form button')->getAttribute('data-clicked'));
        $this->assertSame('true', $menu->locator('a:not([title])')->getAttribute('data-clicked'));
        $this->assertSame(0, $page->locator('#other [data-clicked]')->count());
    }

    #[DataProvider('browsers')]
    public function testInlineRecordOperations(BrowserType $type): void
    {
        $backend = $this->backend($type);
        $page = $backend->page();

        foreach (['tl_right', 'tl_right_nowrap', 'tl_content_right', 'operations'] as $class) {
            $page->setContent(<<<HTML
                <div id="record">
                    <a href="#" title="Edit">Unrelated</a>
                    <div class="$class">
                        <a href="#" data-original-title="Edit user ID 1"
                           onclick="document.dispatchEvent(new Event('turbo:load')); this.textContent='Edited'">Edit</a>
                    </div>
                </div>
                HTML);
            $backend->submitRecordOperation($page->locator('#record'), 'Edit user');
            $this->assertSame('Edited', $page->locator('[data-original-title]')->textContent());
        }
    }

    public function testChangingBackendUsersPreservesCookiesForOtherSitesAndPaths(): void
    {
        $backend = $this->backend();
        $hostname = parse_url($this->application->uri(), PHP_URL_HOST);
        $this->assertIsString($hostname);
        $backend->browser()->context()->addCookies([
            ['name' => 'external', 'value' => 'external-state', 'url' => 'https://external.test'],
            ['name' => 'frontend', 'value' => 'frontend-state', 'domain' => $hostname, 'path' => '/frontend'],
        ]);
        $backend->loginOrReuseSessionAs('k.jones');
        $backend->loginOrReuseSessionAs('other', 'custom');
        $backend->loginOrReuseSessionAs('k.jones');

        $cookies = array_column($backend->browser()->context()->cookies(), 'value', 'name');
        $this->assertSame('external-state', $cookies['external'] ?? null);
        $this->assertSame('frontend-state', $cookies['frontend'] ?? null);
        $this->assertSame('k.jones', $backend->page()->locator('h1')->textContent());
    }

    #[DataProvider('browsers')]
    public function testWaitsForTheIntendedInlineEditorAfterKeyboardNavigation(BrowserType $type): void
    {
        $backend = $this->backend($type);
        $page = $backend->page();
        $page->setContent(<<<'HTML'
            <div id="first" contenteditable>First</div>
            <div id="second" tabindex="0">Second</div>
            <script>
                document.querySelector('#first').onkeydown = event => {
                    if (event.key !== 'ArrowDown') return;
                    event.preventDefault();
                    const next = document.querySelector('#second');
                    next.focus();
                    requestAnimationFrame(() => {
                        next.contentEditable = 'true';
                        next.focus();
                        next.ownerDocument.getSelection().selectAllChildren(next);
                    });
                };
            </script>
            HTML);

        $first = $backend->inlineRichTextEditor($page->locator('#first'));
        $second = $backend->inlineRichTextEditor($page->locator('#second'));
        $first->focus();
        $page->keyboard()->press('ArrowDown');
        $second->waitForFocus();
        $second->type('Replacement');

        $this->assertSame('First', $first->body()->textContent());
        $this->assertSame('Replacement', $second->body()->textContent());
    }

    public function testFailedLoginDoesNotPopulateTheCache(): void
    {
        $backend = $this->backend();
        $logins = [];
        $afterLogin = static function (BackendBrowser $browser) use (&$logins): void {
            $logins[] = $browser;
        };

        try {
            $backend->loginOrReuseSessionAs('k.jones', 'wrong', $afterLogin);
            $this->fail('An unsuccessful login must throw.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Could not log into', $exception->getMessage());
        }

        $this->assertSame([], $logins);
        $backend->loginOrReuseSessionAs('k.jones');
        $this->assertSame('k.jones', $backend->page()->locator('h1')->textContent());
        $this->assertSame('1', file_get_contents($this->directory.'/logins'));
    }

    public function testAssertionFailureDoesNotPopulateTheLoginSessionCache(): void
    {
        $backend = $this->backend();

        try {
            $backend->loginOrReuseSessionAs(afterLogin: function (BackendBrowser $browser): void {
                $this->assertSame('unexpected-user', $browser->page()->locator('h1')->textContent(), 'Login assertion failed.');
            });
            $this->fail('An assertion failure must propagate.');
        } catch (\Throwable $exception) {
            $this->assertStringContainsString('Login assertion failed.', $exception->getMessage());
        }

        $backend->loginOrReuseSessionAs();
        $this->assertSame('k.jones', $backend->page()->locator('h1')->textContent());
        $this->assertSame('2', file_get_contents($this->directory.'/logins'));
    }

    private function applicationConfig(): LocalApplicationConfig
    {
        return LocalApplicationConfig::php($this->directory)->withPhpServer(
            (new PhpServerConfig())->withIniSettings(['session.name' => self::SESSION_COOKIE_NAME]),
        );
    }

    private function backend(BrowserType $type = BrowserType::Firefox): BackendBrowser
    {
        return new BackendBrowser($this->application->createBrowser($type), new BackendLoginSessionCache(
            $this->cache,
            new SessionCache($this->cache, $this->directory, new PhpSessionStorage($this->directory.'/var/sessions')),
        ));
    }

    private function sessionId(BackendBrowser $backend): string
    {
        foreach ($backend->browser()->context()->cookies() as $cookie) {
            if (self::SESSION_COOKIE_NAME === $cookie['name']) {
                return $cookie['value'];
            }
        }

        throw new \LogicException('No session cookie was set.');
    }
}
