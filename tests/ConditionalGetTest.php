<?php

declare(strict_types=1);

/*
 * This file is part of the onyx-rss package.
 *
 * Copyright (c) 2003 Edward R. Swindelles
 * Copyright (c) 2026 dzimet
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Onyx\Rss\Tests;

use Onyx\Rss\DataKey;
use Onyx\Rss\Parser;
use PHPUnit\Framework\TestCase;

/**
 * Exercises the conditional GET (ETag / 304) cycle against a real HTTP
 * server (PHP's built-in web server).
 */
final class ConditionalGetTest extends TestCase
{
    /**
     * @var resource|\Closure|null
     */
    private mixed $server = null;

    private string $tempDir = '';

    private string $markerFile = '';

    private string $hitsFile = '';

    private int $port = 0;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/onyx-rss-http-' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0777, true);

        $this->markerFile = $this->tempDir . '/want-v2';
        $this->hitsFile = $this->tempDir . '/validator-hits';

        $this->port = $this->findPort();

        putenv('ONYX_TEST_HITS=' . $this->hitsFile);
        putenv('ONYX_TEST_MARKER=' . $this->markerFile);

        $command = [
            PHP_BINARY,
            '-S',
            '127.0.0.1:' . $this->port,
            __DIR__ . '/fixtures/http/router.php',
        ];

        $process = proc_open($command, [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', '/dev/null', 'w'],
            2 => ['file', '/dev/null', 'w'],
        ], $pipes);

        $this->server = $process;

        $this->waitForServer();
    }

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }

        putenv('ONYX_TEST_HITS');
        putenv('ONYX_TEST_MARKER');

        foreach ([$this->markerFile, $this->hitsFile] as $file) {
            if ($file !== '' && is_file($file)) {
                unlink($file);
            }
        }

        if ($this->tempDir !== '' && is_dir($this->tempDir)) {
            foreach (scandir($this->tempDir) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    @unlink($this->tempDir . '/' . $entry);
                }
            }

            rmdir($this->tempDir);
        }
    }

    public function testRevalidatesWithCachedEtag(): void
    {
        $parser = new Parser();
        $parser->cachePath = $this->tempDir;
        $parser->expiryMinutes = 0;

        $url = sprintf('http://127.0.0.1:%d/feed.rss', $this->port);

        // First fetch: no validators yet, full response.
        $parser->parse($url, 'feed.json');
        $this->assertSame('Conditional v1', $parser->getData(DataKey::Meta)['title']);

        $cacheFile = $this->tempDir . '/feed.json';
        $payload = json_decode((string) file_get_contents($cacheFile), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('"v1"', $payload['validators']['etag']);

        // Second fetch: expired, but the cached ETag matches -> 304 keeps
        // the previous cache contents.
        $parser->parse($url, 'feed.json');
        $this->assertSame('Conditional v1', $parser->getData(DataKey::Meta)['title']);
        $this->assertSame('1', $this->serverState());

        // Server content changes: cached ETag no longer matches -> v2.
        file_put_contents($this->markerFile, 'v2');

        $parser->parse($url, 'feed.json');
        $this->assertSame('Conditional v2', $parser->getData(DataKey::Meta)['title']);
        $this->assertSame('2', $this->serverState());

        $payload = json_decode((string) file_get_contents($cacheFile), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('"v2"', $payload['validators']['etag']);

        // And the new ETag revalidates again.
        $parser->parse($url, 'feed.json');
        $this->assertSame('Conditional v2', $parser->getData(DataKey::Meta)['title']);
        $this->assertSame('3', $this->serverState());
    }

    private function serverState(): string
    {
        $context = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 5]]);
        $body = @file_get_contents(sprintf('http://127.0.0.1:%d/state', $this->port), false, $context);

        return $body === false ? '' : trim($body);
    }

    private function findPort(): int
    {
        for ($attempt = 0; $attempt < 25; $attempt++) {
            $port = random_int(20000, 60000);
            $probe = @fsockopen('127.0.0.1', $port, $errno, $error, 0.1);

            if ($probe === false) {
                return $port;
            }

            fclose($probe);
        }

        $this->markTestSkipped('Could not find a free port for the test server.');
    }

    private function waitForServer(): void
    {
        for ($i = 0; $i < 100; $i++) {
            $connection = @fsockopen('127.0.0.1', $this->port, $errno, $error, 0.5);

            if ($connection !== false) {
                fclose($connection);

                return;
            }

            usleep(50000);
        }

        $this->markTestSkipped('Test web server did not start.');
    }
}
