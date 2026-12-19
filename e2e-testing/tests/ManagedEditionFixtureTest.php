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

use Contao\E2eTesting\Application\ApplicationRuntime;
use Contao\E2eTesting\Browser\BrowserRuntime;
use Contao\E2eTesting\Browser\BrowserSession;
use Contao\E2eTesting\Browser\BrowserSessionFactoryInterface;
use Contao\E2eTesting\Cache\FingerprintSet;
use Contao\E2eTesting\Database\DatabaseManager;
use Contao\E2eTesting\Database\DatabaseResetter;
use Contao\E2eTesting\Database\DatabaseServerConfig;
use Contao\E2eTesting\Http\ServerManager;
use Contao\E2eTesting\Installation\InstallationLease;
use Contao\E2eTesting\Installation\PreparedInstallation;
use Contao\E2eTesting\Mail\Mailbox;
use Contao\E2eTesting\Mail\MailCaptureConfig;
use Contao\E2eTesting\Mail\MessageQuery;
use Contao\E2eTesting\ManagedEdition\ManagedEdition;
use Contao\E2eTesting\ManagedEdition\ManagedEditionConfig;
use Contao\E2eTesting\ManagedEdition\ManagedEditionState;
use Contao\E2eTesting\Process\ContaoConsole;
use Contao\E2eTesting\Process\ProcessRunner;
use Contao\InstallationRecipe\Cache\InMemoryCache;
use Contao\InstallationRecipe\Composer\ComposerConfig;
use Contao\InstallationRecipe\Exception\InvalidRecipeException;
use Contao\InstallationRecipe\Fixture\FixtureLoader;
use Contao\InstallationRecipe\Fixture\FixtureParser;
use Contao\InstallationRecipe\Fixture\FixtureSet;
use Contao\InstallationRecipe\Fixture\FixtureValueResolver;
use Contao\InstallationRecipe\Recipe\InstallationRecipe;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Playwright\Browser\BrowserContextInterface;
use Playwright\Page\PageInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ManagedEditionFixtureTest extends TestCase
{
    private string $directory;

    private string $fixture;

    private DatabaseManager $database;

    private ManagedEdition $application;

    private int $databaseOperations = 0;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/managed-fixtures-'.bin2hex(random_bytes(6));
        $this->fixture = $this->directory.'/fixtures.yaml';
        (new Filesystem())->dumpFile($this->fixture, "example:\n  article: {title: Initial}\n");
        $this->database = $this->database();
        $this->application = $this->application();
    }

    protected function tearDown(): void
    {
        $this->application->release();
        (new Filesystem())->remove($this->directory);
    }

    public function testResettingAnUnusedMailboxDoesNotCreateIt(): void
    {
        $this->application->resetMailbox();

        $this->assertNull((new \ReflectionProperty(ManagedEdition::class, 'mailbox'))->getValue($this->application));
    }

    public function testReleaseClearsObservedMailFromDirectMailboxReads(): void
    {
        $client = new MockHttpClient([
            new MockResponse('{"messages":[{"ID":"observed"}],"messages_count":1}'),
            new MockResponse('{"ID":"observed","Subject":"Confirm","Text":"Body","HTML":"","To":[{"Address":"test@example.test"}]}'),
            new MockResponse('OK'),
        ]);
        $mailbox = new Mailbox(new MailCaptureConfig('http://mail-capture', 'smtp://localhost'), $client);
        (new \ReflectionProperty(ManagedEdition::class, 'mailbox'))->setValue($this->application, $mailbox);
        $this->assertSame($mailbox, $this->application->mailbox());
        $this->application->mailbox()->messages(MessageQuery::to('test@example.test'));
        $this->application->release();
        $this->application->resetMailbox();

        $this->assertSame(3, $client->getRequestsCount());
    }

    public function testSynchronizesAndLooksUpOneFile(): void
    {
        $path = "files/editor's image.jpg";
        $connection = $this->database->connection();
        $connection->executeStatement('CREATE TABLE tl_files (path TEXT, uuid BLOB)');
        $connection->insert('tl_files', ['path' => $path, 'uuid' => hex2bin('00112233445546778899aabbccddeeff')]);
        (new Filesystem())->dumpFile($this->application->directory().'/vendor/bin/contao-console', <<<'PHP'
            <?php
            file_put_contents('arguments', json_encode(array_slice($argv, 1)));
            PHP);
        $uuid = $this->application->synchronizeFile($path);
        $this->assertSame('00112233-4455-4677-8899-aabbccddeeff', $uuid);
        $this->assertSame(json_encode(['contao:filesync', $path, '--no-interaction']), file_get_contents($this->application->directory().'/arguments'));
        $this->assertSame($uuid, $this->application->fileUuid($path));
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('missing.jpg');
        $this->application->fileUuid('missing.jpg');
    }

    public function testRejectsMalformedFileUuid(): void
    {
        $connection = $this->database->connection();
        $connection->executeStatement('CREATE TABLE tl_files (path TEXT, uuid BLOB)');
        $connection->insert('tl_files', ['path' => 'broken.jpg', 'uuid' => 'short']);
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('broken.jpg');
        $this->application->fileUuid('broken.jpg');
    }

    public function testConsoleRunsInTheInstallationWithItsDatabase(): void
    {
        (new Filesystem())->dumpFile($this->application->directory().'/vendor/bin/contao-console', <<<'PHP'
            <?php
            echo json_encode([
                'arguments' => array_slice($argv, 1),
                // Windows may report the working directory using an 8.3 alias.
                'directory' => realpath(getcwd()),
                'environment' => getenv('APP_ENV'),
                'database' => getenv('DATABASE_URL'),
            ], JSON_THROW_ON_ERROR);
            PHP);

        $output = $this->application->runConsole(['app:example', '--option=value']);

        $this->assertSame(
            [
                'arguments' => ['app:example', '--option=value', '--no-interaction'],
                'directory' => realpath($this->application->directory()),
                'environment' => 'prod',
                'database' => $this->database->applicationUrl(),
            ],
            json_decode($output, true, flags: JSON_THROW_ON_ERROR),
        );
    }

    public function testReleaseClosesDatabaseAndLeaseWhenContextCleanupFails(): void
    {
        $lock = fopen($this->directory.'/lease.lock', 'c+');
        $this->assertIsResource($lock);
        $installation = new PreparedInstallation(new InstallationLease($this->directory.'/installation', 0, $lock), $this->database, new FingerprintSet('fixtures', 'fixtures', 'fixtures'));
        $context = $this->createStub(BrowserContextInterface::class);
        $failure = new \RuntimeException('Context cleanup failed');
        $context
            ->method('close')
            ->willThrowException($failure)
        ;
        $factory = $this->createStub(BrowserSessionFactoryInterface::class);
        $factory
            ->method('create')
            ->willReturn(new BrowserSession('https://example.test', $context, $this->createStub(PageInterface::class)))
        ;
        $runtime = new ApplicationRuntime(new InMemoryCache(), $factory);
        $browserRuntime = $runtime->createBrowserRuntime($this->directory.'/traces');
        $application = $this->createApplication($installation, $runtime, $browserRuntime);
        $browserRuntime->createBrowser('https://example.test');

        try {
            try {
                $application->release();
                $this->fail('Expected context cleanup to fail.');
            } catch (\RuntimeException $exception) {
                $this->assertSame($failure, $exception);
            }

            $this->assertFalse(\is_resource($lock));
            $this->assertNull((new \ReflectionProperty(DatabaseManager::class, 'connection'))->getValue($this->database));
        } finally {
            $application->release();
            $runtime->close();
        }
    }

    public function testExposesTheInitialInstallationLoadWithoutDatabaseAccess(): void
    {
        $initial = $this->database->reset(new FixtureSet([$this->fixture]));
        $operations = $this->databaseOperations;

        $this->assertSame($initial, $this->application->database()->fixtures());
        $this->assertSame('1', $this->application->database()->fixtures()->value('article'));
        $this->assertSame('/articles/1/Initial', $this->application->database()->fixtures()->interpolate('/articles/{article}/{article->title}'));
        $this->assertSame($operations, $this->databaseOperations);
    }

    public function testDatabaseResetsReplaceTheCurrentResult(): void
    {
        $initial = $this->application->resetDatabase();
        $current = $this->application->resetDatabase();

        $this->assertNotSame($initial, $current);
        $this->assertSame($current, $this->application->database()->fixtures());
        $this->assertSame('1', $current->value('article'));
    }

    public function testPreparedFixturesRemainCurrentDuringReuseAndRuntimeResets(): void
    {
        $fixtures = new FixtureSet([$this->fixture]);
        $initial = $this->application->prepareDatabase($fixtures);
        $operations = $this->databaseOperations;
        $this->application->resetRuntime();

        $this->assertSame($initial, $this->application->database()->fixtures());
        $this->assertSame($initial, $this->application->prepareDatabase($fixtures));
        $this->assertSame($initial, $this->application->database()->fixtures());
        $this->assertSame($operations, $this->databaseOperations);
        (new Filesystem())->dumpFile($this->fixture, "example:\n  article: {title: Changed}\n");
        $changed = $this->application->prepareDatabase($fixtures);

        $this->assertNotSame($initial, $changed);
        $this->assertSame($changed, $this->application->database()->fixtures());
        $this->assertSame('Changed', $changed->value('article', 'title'));
    }

    public function testDirectDatabaseResetCannotReuseThePreviousPreparedResult(): void
    {
        $fixtures = new FixtureSet([$this->fixture]);
        $initial = $this->application->prepareDatabase($fixtures);
        $direct = $this->database->reset($fixtures);
        $this->assertSame($direct, $this->database->fixtures());
        $prepared = $this->application->prepareDatabase($fixtures);

        $this->assertNotSame($initial, $prepared);
        $this->assertNotSame($direct, $prepared);
        $this->assertSame($prepared, $this->database->fixtures());
        $this->assertSame('1', $prepared->value('article'));
    }

    public function testDirectLoadingOfDifferentFixturesRestoresTheRequestedSet(): void
    {
        $fixtures = new FixtureSet([$this->fixture]);
        $initial = $this->application->prepareDatabase($fixtures);
        $custom = $this->directory.'/custom.yaml';
        (new Filesystem())->dumpFile($custom, "example:\n  custom: {title: Custom}\n");
        $this->database->reset(new FixtureSet([$custom]));
        $operations = $this->databaseOperations;
        $prepared = $this->application->prepareDatabase($fixtures);

        $this->assertNotSame($initial, $prepared);
        $this->assertSame($prepared, $this->database->fixtures());
        $this->assertSame('Initial', $prepared->value('article', 'title'));
        $this->assertGreaterThan($operations, $this->databaseOperations);
    }

    public function testFailedDirectDatabaseResetCannotReuseThePreviousResult(): void
    {
        $fixtures = new FixtureSet([$this->fixture]);
        $initial = $this->application->prepareDatabase($fixtures);
        $invalid = $this->directory.'/invalid.yaml';
        (new Filesystem())->dumpFile($invalid, "example:\n  article: {title: '@missing'}\n");

        try {
            $this->database->reset(new FixtureSet([$invalid]));
            $this->fail('Expected unresolved fixture references to fail.');
        } catch (InvalidRecipeException $exception) {
            $this->assertStringContainsString('missing', $exception->getMessage());
        }

        $this->assertFalse($this->database->hasFixtures());
        $prepared = $this->application->prepareDatabase($fixtures);

        $this->assertNotSame($initial, $prepared);
        $this->assertSame($prepared, $this->database->fixtures());
        $this->assertSame('Initial', $prepared->value('article', 'title'));
    }

    public function testResetStateRestoresTheConfiguredFixtures(): void
    {
        $custom = $this->directory.'/custom.yaml';
        (new Filesystem())->dumpFile($custom, "example:\n  custom: {title: Custom}\n");
        $result = $this->application->prepareDatabase(new FixtureSet([$custom]));
        $this->assertSame('Custom', $this->application->database()->fixtures()->value('custom', 'title'));
        $this->application->resetState();

        $this->assertNotSame($result, $this->application->database()->fixtures());
        $this->assertSame('Initial', $this->application->database()->fixtures()->value('article', 'title'));
    }

    public function testEmptyFixtureLoadsHaveAnAvailableResult(): void
    {
        $result = $this->application->resetDatabase(FixtureSet::empty());

        $this->assertSame($result, $this->application->database()->fixtures());
        $this->assertSame('/articles', $result->interpolate('/articles'));
    }

    public function testResultIsUnavailableBeforeFixturesHaveBeenLoaded(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('No fixtures have been loaded');
        $this->application->database()->fixtures();
    }

    public function testFailedFixtureLoadDiscardsThePreviousResult(): void
    {
        $this->application->resetDatabase();
        (new Filesystem())->dumpFile($this->fixture, "example:\n  article: {title: '@missing'}\n");

        try {
            $this->application->resetDatabase();
            $this->fail('Expected unresolved fixture references to fail.');
        } catch (InvalidRecipeException $exception) {
            $this->assertStringContainsString('missing', $exception->getMessage());
        }

        $this->expectException(\LogicException::class);
        $this->application->database()->fixtures();
    }

    private function database(): DatabaseManager
    {
        $sqlite = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $sqlite->executeStatement('CREATE TABLE example (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT)');

        $connection = $this->fixtureConnection($sqlite);
        $this->configureReset($connection, $sqlite);
        $cache = new InMemoryCache();
        $loader = new FixtureLoader(new FixtureParser($cache), new FixtureValueResolver(), $cache);
        $database = new DatabaseManager(new DatabaseServerConfig('mysql://localhost'), 'unused', $loader, new DatabaseResetter());
        (new \ReflectionProperty(DatabaseManager::class, 'connection'))->setValue($database, $connection);

        return $database;
    }

    private function fixtureConnection(Connection $sqlite): Connection&Stub
    {
        $connection = $this->createStub(Connection::class);
        $connection
            ->method('isAutoCommit')
            ->willReturnCallback($sqlite->isAutoCommit(...))
        ;

        $connection
            ->method('getDatabasePlatform')
            ->willReturn($sqlite->getDatabasePlatform())
        ;

        $connection
            ->method('createSchemaManager')
            ->willReturn($sqlite->createSchemaManager())
        ;

        $connection
            ->method('fetchOne')
            ->willReturnCallback($sqlite->fetchOne(...))
        ;

        $connection
            ->method('insert')
            ->willReturnCallback($sqlite->insert(...))
        ;

        $connection
            ->method('lastInsertId')
            ->willReturnCallback($sqlite->lastInsertId(...))
        ;

        return $connection;
    }

    private function configureReset(Connection&Stub $connection, Connection $sqlite): void
    {
        $connection
            ->method('executeStatement')
            ->willReturnCallback(
                function (string $sql, array $params = []) use ($sqlite): int|string {
                    ++$this->databaseOperations;

                    return $sqlite->executeStatement($sql, $params);
                },
            )
        ;
        $connection
            ->method('transactional')
            ->willReturnCallback(
                function (callable $operation) use ($sqlite): mixed {
                    ++$this->databaseOperations;

                    return $sqlite->transactional(static fn (): mixed => $operation());
                },
            )
        ;
    }

    private function application(): ManagedEdition
    {
        $installation = new PreparedInstallation(
            new InstallationLease($this->directory.'/installation', 0, null),
            $this->database,
            new FingerprintSet('fixtures', 'fixtures', 'fixtures'),
        );
        $runtime = ApplicationRuntime::create();

        return $this->createApplication($installation, $runtime, $runtime->createBrowserRuntime($this->directory.'/traces'));
    }

    private function createApplication(PreparedInstallation $installation, ApplicationRuntime $runtime, BrowserRuntime $browserRuntime): ManagedEdition
    {
        $recipe = InstallationRecipe::create(ComposerConfig::managedEdition('^5.7'))->withFixtureFile($this->fixture);

        return new ManagedEdition(
            new ManagedEditionState($installation, ManagedEditionConfig::create($recipe, $this->directory), new ContaoConsole(new ProcessRunner())),
            new ServerManager(),
            $browserRuntime,
            $runtime,
        );
    }
}
