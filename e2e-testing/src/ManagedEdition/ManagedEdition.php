<?php

declare(strict_types=1);

/*
 * This file is part of Contao.
 *
 * (c) Leo Feyer
 *
 * @license LGPL-3.0-or-later
 */

namespace Contao\E2eTesting\ManagedEdition;

use Contao\E2eTesting\Application\ApplicationInterface;
use Contao\E2eTesting\Application\ApplicationRuntime;
use Contao\E2eTesting\Application\HttpApplicationTrait;
use Contao\E2eTesting\Browser\BackendBrowser;
use Contao\E2eTesting\Browser\BackendLoginSessionCache;
use Contao\E2eTesting\Browser\BrowserOptions;
use Contao\E2eTesting\Browser\BrowserRuntime;
use Contao\E2eTesting\Browser\BrowserSession;
use Contao\E2eTesting\Browser\BrowserType;
use Contao\E2eTesting\Browser\Session\PhpSessionStorage;
use Contao\E2eTesting\Browser\Session\SessionCache;
use Contao\E2eTesting\Database\DatabaseManager;
use Contao\E2eTesting\Database\DatabaseResetMode;
use Contao\E2eTesting\Http\ServerManager;
use Contao\E2eTesting\Http\ServerProcess;
use Contao\E2eTesting\Mail\Mailbox;
use Contao\InstallationRecipe\Fixture\FixtureResult;
use Contao\InstallationRecipe\Fixture\FixtureSet;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;

final class ManagedEdition implements ApplicationInterface
{
    use HttpApplicationTrait;

    private ServerProcess|null $server = null;

    private Mailbox|null $mailbox = null;

    private string|null $preparedFixtureFingerprint = null;

    /**
     * @var \WeakReference<FixtureResult>|null
     */
    private \WeakReference|null $preparedFixtureResult = null;

    public function __construct(
        private readonly ManagedEditionState $state,
        private readonly ServerManager $serverManager,
        private readonly BrowserRuntime $browserRuntime,
        private readonly ApplicationRuntime $runtime,
    ) {
    }

    public function __destruct()
    {
        $this->release();
    }

    public function runtime(): ApplicationRuntime
    {
        return $this->runtime;
    }

    public function directory(): string
    {
        return $this->state->installation->directory();
    }

    public function mailbox(): Mailbox
    {
        if ($this->mailbox) {
            return $this->mailbox;
        }

        $connection = $this->state->config->mailCaptureConnection();

        if (!$connection) {
            throw new \LogicException('Enable mail capture with ManagedEditionConfig::withMailCapture() before accessing the mailbox.');
        }

        return $this->mailbox = new Mailbox($connection);
    }

    public function resetMailbox(): void
    {
        $this->mailbox?->reset();
    }

    public function database(): DatabaseManager
    {
        return $this->state->installation->database;
    }

    public function resetDatabase(FixtureSet|null $fixtures = null): FixtureResult
    {
        $this->preparedFixtureFingerprint = null;
        $this->preparedFixtureResult = null;
        $this->resetRuntime();
        $fixtures ??= $this->state->config->recipe->fixtures;

        if (DatabaseResetMode::RECREATE_SCHEMA === $this->state->config->resetMode) {
            $this->database()->recreate();
            $this->state->console->migrate($this->directory(), $this->database()->applicationUrl());
        }

        return $this->database()->reset($fixtures);
    }

    public function prepareDatabase(FixtureSet $fixtures): FixtureResult
    {
        $fingerprint = $this->fixtureFingerprint($fixtures);

        if ($fingerprint === $this->preparedFixtureFingerprint && $this->hasPreparedFixtures()) {
            $this->resetRuntime();

            return $this->database()->fixtures();
        }

        $result = $this->resetDatabase($fixtures);
        $this->preparedFixtureFingerprint = $fingerprint;
        $this->preparedFixtureResult = \WeakReference::create($result);

        return $result;
    }

    public function resetState(): void
    {
        $this->resetDatabase();
    }

    public function resetRuntime(): void
    {
        $this->browserRuntime->reset();
        $this->clearMutableRuntime();
    }

    public function synchronizeFile(string $path): string
    {
        $this->synchronizeFiles($path);

        return $this->fileUuid($path);
    }

    public function fileUuid(string $path): string
    {
        $binary = $this->database()->connection()->fetchOne('SELECT uuid FROM tl_files WHERE path = ?', [$path]);

        if (false === $binary) {
            throw new \LogicException(\sprintf('No synchronized file found for "%s".', $path));
        }

        if (!\is_string($binary) || 16 !== \strlen($binary)) {
            throw new \UnexpectedValueException(\sprintf('Expected a 16-byte UUID for "%s".', $path));
        }

        $hex = bin2hex($binary);

        return substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'.substr($hex, 16, 4).'-'.substr($hex, 20);
    }

    public function synchronizeFiles(string ...$paths): void
    {
        $this->state->console->filesync($this->directory(), $this->database()->applicationUrl(), $paths);
    }

    /**
     * @param list<string> $arguments
     */
    public function runConsole(array $arguments): string
    {
        return $this->state->console->run($this->directory(), $this->database()->applicationUrl(), $arguments);
    }

    public function startServer(): self
    {
        if ($this->server) {
            return $this;
        }

        $runtimeDirectory = Path::join(
            $this->state->config->environment->cache->rootDirectory,
            'runtime',
            $this->state->installation->fingerprints->dependency.'-'.$this->state->installation->lease->slot,
        );
        $this->server = $this->serverManager->start($this->directory(), $this->database()->applicationUrl(), $runtimeDirectory);

        return $this;
    }

    public function uri(string $path = '/'): string
    {
        $this->startServer();
        $server = $this->server ?? throw new \LogicException('The E2E web server did not start.');
        $path = str_starts_with($path, '/') ? $path : '/'.$path;

        return 'http://localhost:'.$server->port.$path;
    }

    public function createBrowser(BrowserType $type = BrowserType::Firefox, BrowserOptions|null $options = null): BrowserSession
    {
        return $this->browserRuntime->createBrowser(rtrim($this->uri(), '/'), $type, $options);
    }

    public function createBackendBrowser(BrowserType $type = BrowserType::Firefox, BrowserOptions|null $options = null): BackendBrowser
    {
        return new BackendBrowser($this->createBrowser($type, $options), new BackendLoginSessionCache(
            $this->runtime->cache,
            new SessionCache(
                $this->runtime->cache,
                $this->directory().'#'.$this->state->config->appEnvironment,
                new PhpSessionStorage(Path::join($this->directory(), 'var/sessions')),
            ),
        ));
    }

    public function browserRuntime(): BrowserRuntime
    {
        return $this->browserRuntime;
    }

    public function release(): void
    {
        try {
            try {
                $this->resetMailbox();
            } finally {
                $this->browserRuntime->reset();
            }
        } finally {
            try {
                $this->releaseServer();
            } finally {
                $this->releaseInstallation();
            }
        }
    }

    private function releaseServer(): void
    {
        try {
            $this->server?->stop();
        } finally {
            $this->server = null;
        }
    }

    private function releaseInstallation(): void
    {
        try {
            $this->database()->close();
        } finally {
            $this->state->installation->lease->release();
        }
    }

    private function hasPreparedFixtures(): bool
    {
        return $this->database()->hasFixtures() && $this->preparedFixtureResult?->get() === $this->database()->fixtures();
    }

    private function clearMutableRuntime(): void
    {
        $filesystem = new Filesystem();
        $filesystem->remove([
            Path::join($this->directory(), 'var/sessions'),
            Path::join($this->directory(), 'var/cache/prod/pools'),
        ]);
    }

    private function fixtureFingerprint(FixtureSet $fixtures): string
    {
        $hashes = [];

        foreach ($fixtures->files as $file) {
            $hashes[$file] = hash_file('sha256', $file);
        }

        return hash('sha256', serialize($hashes));
    }
}
