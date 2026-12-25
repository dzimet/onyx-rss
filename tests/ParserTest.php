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

use InvalidArgumentException;
use Onyx\Rss\Exception\CacheException;
use Onyx\Rss\Exception\FetchException;
use Onyx\Rss\Exception\InvalidItemException;
use Onyx\Rss\Exception\ParseException;
use Onyx\Rss\Parser;
use PHPUnit\Framework\TestCase;

final class ParserTest extends TestCase
{
    private string $fixtureDir;

    private string $tempDir;

    protected function setUp(): void
    {
        $this->fixtureDir = __DIR__ . '/fixtures';
        $this->tempDir = sys_get_temp_dir() . '/onyx-rss-tests-' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
    }

    public function testParsesChannelMetadata(): void
    {
        $parser = new Parser();
        $parser->parse($this->fixture('rss2.xml'));

        $meta = $parser->getData(Parser::DATA_META);

        $this->assertIsArray($meta);
        $this->assertSame('Test Feed', $meta['title']);
        $this->assertSame('https://example.com/', $meta['link']);
        $this->assertSame('A feed used for parser tests', $meta['description']);
        $this->assertSame('en-us', $meta['language']);
    }

    public function testParsesItemsAndCdata(): void
    {
        $parser = new Parser();
        $parser->parse($this->fixture('rss2.xml'));

        $items = $parser->getData(Parser::DATA_ITEMS);

        $this->assertIsArray($items);
        $this->assertCount(3, $items);
        $this->assertSame('First post', $items[0]['title']);
        $this->assertSame('<p>Hello <b>world</b></p>', $items[0]['description']);
        $this->assertSame('Mon, 01 Jan 2024 12:00:00 GMT', $items[0]['pubDate']);
        $this->assertSame('https://example.com/first', $items[0]['guid']);
        $this->assertSame('Second post', $items[1]['title']);
        $this->assertSame('Third post', $items[2]['title']);
    }

    /**
     * Regression: upstream attached channel elements appearing after the last
     * <item> to the previous item instead of the channel.
     */
    public function testChannelElementsAfterItemsBelongToChannel(): void
    {
        $parser = new Parser();
        $parser->parse($this->fixture('rss2.xml'));

        $meta = $parser->getData(Parser::DATA_META);
        $items = $parser->getData(Parser::DATA_ITEMS);

        $this->assertSame('editor@example.com (The Editor)', $meta['managingEditor']);
        $this->assertSame('TestGen 1.0', $meta['generator']);
        $this->assertArrayNotHasKey('managingEditor', $items[2]);
    }

    public function testParsesImageAndTextInput(): void
    {
        $parser = new Parser();
        $parser->parse($this->fixture('rss2.xml'));

        $image = $parser->getData(Parser::DATA_IMAGE);
        $textinput = $parser->getData(Parser::DATA_TEXT_INPUT);

        $this->assertSame('Test Image', $image['title']);
        $this->assertSame('https://example.com/logo.png', $image['url']);
        $this->assertSame('Search', $textinput['title']);
        $this->assertSame('q', $textinput['name']);
    }

    public function testParsesNamespaces(): void
    {
        $parser = new Parser();
        $parser->parse($this->fixture('rss2.xml'));

        $namespaces = $parser->getData(Parser::DATA_NAMESPACES);

        $this->assertSame(['xmlns:atom' => 'http://www.w3.org/2005/Atom'], $namespaces);
    }

    public function testMissingSectionsReturnNull(): void
    {
        $parser = new Parser();
        $parser->parse($this->fixture('rss091.xml'));

        $this->assertNull($parser->getData(Parser::DATA_IMAGE));
        $this->assertNull($parser->getData(Parser::DATA_TEXT_INPUT));
        $this->assertNull($parser->getData(Parser::DATA_NAMESPACES));
        $this->assertNull($parser->getData('bogus'));
    }

    public function testNumItemsAndItemAt(): void
    {
        $parser = new Parser();
        $parser->parse($this->fixture('rss2.xml'));

        $this->assertSame(3, $parser->numItems());
        $this->assertSame('First post', $parser->itemAt(0)['title']);
        $this->assertSame('Third post', $parser->itemAt(2)['title']);
    }

    public function testItemAtThrowsForUnknownIndex(): void
    {
        $parser = new Parser();
        $parser->parse($this->fixture('rss2.xml'));

        $this->expectException(InvalidItemException::class);
        $parser->itemAt(99);
    }

    public function testGetNextItemIteratesInOrder(): void
    {
        $parser = new Parser();
        $parser->parse($this->fixture('rss2.xml'));

        $titles = [];

        while ($item = $parser->getNextItem()) {
            $titles[] = $item['title'];
        }

        $this->assertSame(['First post', 'Second post', 'Third post'], $titles);
        $this->assertNull($parser->getNextItem());
    }

    public function testGetNextItemRespectsMax(): void
    {
        $parser = new Parser();
        $parser->parse($this->fixture('rss2.xml'));

        $this->assertNotNull($parser->getNextItem(2));
        $this->assertNotNull($parser->getNextItem(2));
        $this->assertNull($parser->getNextItem(2));
    }

    public function testFetchModeObject(): void
    {
        $parser = new Parser();
        $parser->setFetchMode(Parser::FETCH_OBJECT);
        $parser->parse($this->fixture('rss2.xml'));

        $meta = $parser->getData(Parser::DATA_META);
        $items = $parser->getData(Parser::DATA_ITEMS);

        $this->assertIsObject($meta);
        $this->assertSame('Test Feed', $meta->title);
        $this->assertIsArray($items);
        $this->assertIsObject($items[0]);
        $this->assertSame('First post', $items[0]->title);
        $this->assertSame('Second post', $parser->itemAt(1)->title);
    }

    public function testSetFetchModeRejectsInvalidMode(): void
    {
        $parser = new Parser();

        $this->expectException(InvalidArgumentException::class);
        $parser->setFetchMode(42);
    }

    public function testGetRawDataMatchesSource(): void
    {
        $parser = new Parser();
        $parser->parse($this->fixture('rss2.xml'));

        $this->assertSame(file_get_contents($this->fixture('rss2.xml')), $parser->getRawData());
    }

    public function testInvalidXmlThrowsParseException(): void
    {
        $parser = new Parser();

        $this->expectException(ParseException::class);
        $this->expectExceptionMessageMatches('/XML error/');
        $parser->parse($this->fixture('invalid.xml'));
    }

    public function testMissingLocalFileThrowsFetchException(): void
    {
        $parser = new Parser();

        $this->expectException(FetchException::class);
        $parser->parse($this->fixture('does-not-exist.xml'));
    }

    public function testParsesRss091(): void
    {
        $parser = new Parser();
        $parser->parse($this->fixture('rss091.xml'));

        $this->assertSame('Legacy Feed', $parser->getData(Parser::DATA_META)['title']);
        $this->assertSame(1, $parser->numItems());
        $this->assertSame('Old item', $parser->itemAt(0)['title']);
    }

    public function testParsesIso88591Feed(): void
    {
        $parser = new Parser();
        $parser->parse($this->fixture('iso-8859-1.xml'));

        $this->assertSame("Gr\xC3\xBC\xC3\x9Fe aus K\xC3\xB6ln", $parser->getData(Parser::DATA_META)['title']);
    }

    public function testUnsupportedTargetEncodingThrows(): void
    {
        $parser = new Parser(null, 'no-such-encoding');

        $this->expectException(InvalidArgumentException::class);
        $parser->parse($this->fixture('rss2.xml'));
    }

    public function testUnsupportedSourceEncodingThrows(): void
    {
        $parser = new Parser('no-such-encoding');

        $this->expectException(InvalidArgumentException::class);
        $parser->parse($this->fixture('rss2.xml'));
    }

    public function testParseWritesJsonCacheFile(): void
    {
        $parser = new Parser();
        $parser->setCachePath($this->tempDir);
        $parser->parse($this->fixture('rss2.xml'), 'feed.json');

        $cacheFile = $this->tempDir . '/feed.json';
        $this->assertFileExists($cacheFile);

        $payload = json_decode((string) file_get_contents($cacheFile), true, 512, JSON_THROW_ON_ERROR);
        $this->assertArrayHasKey('data', $payload);
        $this->assertArrayHasKey('raw', $payload);
        $this->assertSame('Test Feed', $payload['data']['channel']['title']);
        $this->assertSame(0, $parser->cacheAge());
        $this->assertSame(0, $parser->getData(Parser::DATA_CACHE_AGE));
    }

    public function testSecondParseIsServedFromCache(): void
    {
        $feed = $this->tempCopy('rss2.xml');
        $parser = new Parser();
        $parser->setCachePath($this->tempDir)->setExpiryTime(60);

        $parser->parse($feed, 'feed.json');

        // Make the source "older" than the cache, then destroy it: a cache
        // miss now cannot silently re-read the (now broken) source file.
        file_put_contents($feed, 'this is not xml at all');
        touch($feed, time() - 3600);

        $parser->parse($feed, 'feed.json');

        $this->assertSame('Test Feed', $parser->getData(Parser::DATA_META)['title']);
        $this->assertSame(3, $parser->numItems());
        $this->assertStringContainsString('<rss', $parser->getRawData());
    }

    public function testExpiredCacheIsRefetched(): void
    {
        $feed = $this->tempCopy('rss2.xml');
        $parser = new Parser();
        $parser->setCachePath($this->tempDir)->setExpiryTime(0);

        $parser->parse($feed, 'feed.json');

        touch($feed, time() - 3600);
        file_put_contents($feed, 'this is not xml at all');

        $this->expectException(ParseException::class);
        $parser->parse($feed, 'feed.json');
    }

    public function testCorruptCacheThrowsCacheException(): void
    {
        file_put_contents($this->tempDir . '/feed.json', 'not json {{{');

        $feed = $this->tempCopy('rss2.xml');
        touch($feed, time() - 3600);

        $parser = new Parser();
        $parser->setCachePath($this->tempDir);

        $this->expectException(CacheException::class);
        $parser->parse($feed, 'feed.json');
    }

    public function testUnwritableCachePathThrowsCacheException(): void
    {
        $parser = new Parser();
        $parser->setCachePath($this->tempDir . '/does-not-exist');

        $this->expectException(CacheException::class);
        $parser->parse($this->fixture('rss2.xml'), 'feed.json');
    }

    public function testCacheFileNameIsStrippedToBasename(): void
    {
        $parser = new Parser();
        $parser->setCachePath($this->tempDir);
        $parser->parse($this->fixture('rss2.xml'), '../../../../evil.json');

        $this->assertFileExists($this->tempDir . '/evil.json');
        $this->assertFileDoesNotExist('/evil.json');
    }

    private function fixture(string $name): string
    {
        return $this->fixtureDir . '/' . $name;
    }

    private function tempCopy(string $name): string
    {
        $target = $this->tempDir . '/' . $name;
        copy($this->fixture($name), $target);

        return $target;
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $dir . '/' . $entry;

            if (is_dir($path)) {
                $this->removeDirectory($path);
            } else {
                unlink($path);
            }
        }

        rmdir($dir);
    }
}
