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
use Onyx\Rss\DataKey;
use Onyx\Rss\Exception\CacheException;
use Onyx\Rss\Exception\FetchException;
use Onyx\Rss\Exception\InvalidItemException;
use Onyx\Rss\Exception\ParseException;
use Onyx\Rss\Exception\UnsupportedFormatException;
use Onyx\Rss\FetchMode;
use Onyx\Rss\FeedFormat;
use Onyx\Rss\Parser;
use PHPUnit\Framework\TestCase;
use TypeError;
use ValueError;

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

        $meta = $parser->getData(DataKey::Meta);

        $this->assertIsArray($meta);
        $this->assertSame('Test Feed', $meta['title']);
        $this->assertSame('https://example.com/', $meta['link']);
        $this->assertSame('A feed used for parser tests', $meta['description']);
        $this->assertSame('en-us', $meta['language']);
    }

    public function testDetectsRssFormat(): void
    {
        $parser = new Parser();
        $this->assertNull($parser->format);
        $parser->parse($this->fixture('rss2.xml'));

        $this->assertSame(FeedFormat::Rss, $parser->format);
        $this->assertSame('2.0', $parser->formatVersion);
    }

    public function testParsesItemsAndCdata(): void
    {
        $parser = new Parser();
        $parser->parse($this->fixture('rss2.xml'));

        $items = $parser->getData(DataKey::Items);

        $this->assertIsArray($items);
        $this->assertCount(3, $items);
        $this->assertSame(3, $parser->numItems);
        $this->assertSame('First post', $items[0]['title']);
        $this->assertSame('<p>Hello <b>world</b></p>', $items[0]['description']);
        $this->assertSame('Mon, 01 Jan 2024 12:00:00 GMT', $items[0]['pubDate']);
        $this->assertSame('https://example.com/first', $items[0]['guid']['value']);
        $this->assertSame('true', $items[0]['guid']['@attributes']['isPermaLink']);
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

        $meta = $parser->getData(DataKey::Meta);
        $items = $parser->getData(DataKey::Items);

        $this->assertSame('editor@example.com (The Editor)', $meta['managingEditor']);
        $this->assertSame('TestGen 1.0', $meta['generator']);
        $this->assertArrayNotHasKey('managingEditor', $items[2]);
    }

    /**
     * Regression: whitespace between a container tag and its first child was
     * stored under a junk key named after the container.
     */
    public function testNoWhitespaceJunkKeys(): void
    {
        $parser = new Parser();
        $parser->parse($this->fixture('rss2.xml'));

        $meta = $parser->getData(DataKey::Meta);
        $image = $parser->getData(DataKey::Image);

        $this->assertArrayNotHasKey('channel', $meta);
        $this->assertArrayNotHasKey('image', $image);
    }

    public function testParsesImageAndTextInput(): void
    {
        $parser = new Parser();
        $parser->parse($this->fixture('rss2.xml'));

        $image = $parser->getData(DataKey::Image);
        $textinput = $parser->getData(DataKey::TextInput);

        $this->assertSame('Test Image', $image['title']);
        $this->assertSame('https://example.com/logo.png', $image['url']);
        $this->assertSame('Search', $textinput['title']);
        $this->assertSame('q', $textinput['name']);
    }

    public function testParsesNamespaces(): void
    {
        $parser = new Parser();
        $parser->parse($this->fixture('rss2.xml'));

        $namespaces = $parser->getData(DataKey::Namespaces);

        $this->assertSame(['xmlns:atom' => 'http://www.w3.org/2005/Atom'], $namespaces);
    }

    public function testMissingSectionsReturnNull(): void
    {
        $parser = new Parser();
        $parser->parse($this->fixture('rss091.xml'));

        $this->assertNull($parser->getData(DataKey::Image));
        $this->assertNull($parser->getData(DataKey::TextInput));
        $this->assertNull($parser->getData(DataKey::Namespaces));
    }

    public function testNumItemsAndItemAt(): void
    {
        $parser = new Parser();
        $parser->parse($this->fixture('rss2.xml'));

        $this->assertSame(3, $parser->numItems);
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
        $parser->fetchMode = FetchMode::Object;
        $parser->parse($this->fixture('rss2.xml'));

        $meta = $parser->getData(DataKey::Meta);
        $items = $parser->getData(DataKey::Items);

        $this->assertIsObject($meta);
        $this->assertSame('Test Feed', $meta->title);
        $this->assertIsArray($items);
        $this->assertIsObject($items[0]);
        $this->assertSame('First post', $items[0]->title);
        $this->assertSame('Second post', $parser->itemAt(1)->title);
    }

    public function testFetchModeRejectsNonEnum(): void
    {
        $parser = new Parser();

        $this->expectException(TypeError::class);
        $parser->fetchMode = 42;
    }

    public function testExpiryRejectsNegativeValues(): void
    {
        $parser = new Parser();

        $this->expectException(ValueError::class);
        $parser->expiryMinutes = -1;
    }

    public function testGetRawDataMatchesSource(): void
    {
        $parser = new Parser();
        $parser->parse($this->fixture('rss2.xml'));

        $this->assertSame(file_get_contents($this->fixture('rss2.xml')), $parser->rawData);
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

        $this->assertSame(FeedFormat::Rss, $parser->format);
        $this->assertSame('0.91', $parser->formatVersion);
        $this->assertSame('Legacy Feed', $parser->getData(DataKey::Meta)['title']);
        $this->assertSame(1, $parser->numItems);
        $this->assertSame('Old item', $parser->itemAt(0)['title']);
    }

    public function testParsesIso88591Feed(): void
    {
        $parser = new Parser();
        $parser->parse($this->fixture('iso-8859-1.xml'));

        $this->assertSame("Gr\xC3\xBC\xC3\x9Fe aus K\xC3\xB6ln", $parser->getData(DataKey::Meta)['title']);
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

    public function testNonFeedDocumentThrowsUnsupportedFormatException(): void
    {
        $parser = new Parser();

        $this->expectException(UnsupportedFormatException::class);
        $this->expectExceptionMessageMatches('/<html>/');
        $parser->parse($this->fixture('html.xml'));
    }

    public function testParsesAtom10(): void
    {
        $parser = new Parser();
        $parser->parse($this->fixture('atom10.xml'));

        $this->assertSame(FeedFormat::Atom, $parser->format);
        $this->assertSame('1.0', $parser->formatVersion);

        $meta = $parser->getData(DataKey::Meta);
        $this->assertSame('Atom Example', $meta['title']);
        $this->assertSame('https://example.org/', $meta['link']);
        $this->assertSame('The subtitle', $meta['description']);
        $this->assertSame('2026-01-01T00:00:00Z', $meta['date']);
        $this->assertSame('Jane Doe', $meta['author']);
        $this->assertSame(
            ['name' => 'Jane Doe', 'email' => 'jane@example.org'],
            $meta['authors'][0]
        );
        $this->assertCount(2, $meta['links']);
    }

    public function testParsesAtomEntries(): void
    {
        $parser = new Parser();
        $parser->parse($this->fixture('atom10.xml'));

        $items = $parser->getData(DataKey::Items);
        $this->assertCount(2, $items);

        $first = $items[0];
        $this->assertSame('First entry', $first['title']);
        $this->assertSame('https://example.org/entry1', $first['link']);
        $this->assertSame('<p>Full content</p>', $first['description']);
        $this->assertSame('<p>Full content</p>', $first['content']['value']);
        $this->assertSame('html', $first['content']['@attributes']['type']);
        $this->assertSame('urn:uuid:entry-1', $first['id']);
        $this->assertSame('2026-01-01T09:00:00Z', $first['date']);
        $this->assertSame('Johnny Author', $first['author']);
        $this->assertSame(['tech', 'php'], $first['categories']);
        $this->assertCount(2, $first['links']);
        $this->assertSame(
            'https://example.org/entry1.mp3',
            $first['links'][1]['@attributes']['href']
        );

        $second = $items[1];
        $this->assertSame('Only summary', $second['description']);
        $this->assertSame('2026-01-03T09:00:00Z', $second['date']);
        $this->assertSame('https://example.org/entry2', $second['link']);
    }

    public function testParsesAtom03WithAliases(): void
    {
        $parser = new Parser();
        $parser->parse($this->fixture('atom03.xml'));

        $this->assertSame(FeedFormat::Atom, $parser->format);
        $this->assertSame('0.3', $parser->formatVersion);

        $meta = $parser->getData(DataKey::Meta);
        $this->assertSame('Atom 0.3 Example', $meta['title']);
        $this->assertSame('Old subtitle', $meta['description']);
        $this->assertSame('2004-06-01T00:00:00Z', $meta['date']);

        $entry = $parser->itemAt(0);
        $this->assertSame('Legacy entry', $entry['title']);
        $this->assertSame('https://example.org/legacy', $entry['link']);
        $this->assertSame('Old summary', $entry['description']);
        $this->assertSame('2004-04-01T09:00:00Z', $entry['date']);
        $this->assertSame('2004-04-01T09:00:00Z', $entry['published']);
    }

    public function testParsesRdfAndOrdersItems(): void
    {
        $parser = new Parser();
        $parser->parse($this->fixture('rdf.xml'));

        $this->assertSame(FeedFormat::Rdf, $parser->format);
        $this->assertSame('1.0', $parser->formatVersion);

        $meta = $parser->getData(DataKey::Meta);
        $this->assertSame('RDF Feed', $meta['title']);
        $this->assertSame('RSS 1.0 feed', $meta['description']);

        $items = $parser->getData(DataKey::Items);
        $this->assertCount(2, $items);
        $this->assertSame('First item', $items[0]['title']);
        $this->assertSame('https://example.org/a', $items[0]['id']);
        $this->assertSame('2026-01-01T00:00:00Z', $items[0]['date']);
        $this->assertSame('Alice', $items[0]['author']);
        $this->assertSame('Second item', $items[1]['title']);
        $this->assertSame('Bob', $items[1]['author']);

        $image = $parser->getData(DataKey::Image);
        $this->assertSame('Logo', $image['title']);
    }

    public function testRepeatedElementsBecomeLists(): void
    {
        $parser = new Parser();
        $parser->parse($this->fixture('rich.xml'));

        $item = $parser->itemAt(0);

        $this->assertSame(['news', 'tech'], $item['category']);
        $this->assertSame(['news', 'tech'], $item['categories']);
    }

    public function testAttributesAreStored(): void
    {
        $parser = new Parser();
        $parser->parse($this->fixture('rich.xml'));

        $item = $parser->itemAt(0);

        $this->assertSame([
            '@attributes' => [
                'url' => 'https://example.net/audio.mp3',
                'type' => 'audio/mpeg',
                'length' => '1024',
            ],
        ], $item['enclosure']);

        $this->assertSame([
            'value' => 'urn:x:rich:1',
            '@attributes' => ['isPermaLink' => 'false'],
        ], $item['guid']);
    }

    public function testNormalizedKeysFromExtensions(): void
    {
        $parser = new Parser();
        $parser->parse($this->fixture('rich.xml'));

        $item = $parser->itemAt(0);

        $this->assertSame('Some Creator', $item['author']);
        $this->assertSame('<p>Fuller body</p>', $item['description']);
        $this->assertSame('Wed, 03 Dec 2025 08:00:00 GMT', $item['date']);
        $this->assertSame('urn:x:rich:1', $item['id']);
        $this->assertSame(
            [
                'xmlns:dc' => 'http://purl.org/dc/elements/1.1/',
                'xmlns:content' => 'http://purl.org/rss/1.0/modules/content/',
            ],
            $parser->getData(DataKey::Namespaces)
        );
    }

    public function testParseWritesJsonCacheFile(): void
    {
        $parser = new Parser();
        $parser->cachePath = $this->tempDir;
        $parser->parse($this->fixture('rss2.xml'), 'feed.json');

        $cacheFile = $this->tempDir . '/feed.json';
        $this->assertFileExists($cacheFile);

        $payload = json_decode((string) file_get_contents($cacheFile), true, 512, JSON_THROW_ON_ERROR);

        $this->assertArrayHasKey('data', $payload);
        $this->assertArrayHasKey('raw', $payload);
        $this->assertSame('Test Feed', $payload['data']['channel']['title']);
        $this->assertSame('rss', $payload['format']);
        $this->assertSame('2.0', $payload['format_version']);
        $this->assertSame([], $payload['validators']);
        $this->assertEqualsWithDelta(time(), $payload['fetched_at'], 5);
        $this->assertSame(0, $parser->cacheAge);
    }

    public function testSecondParseIsServedFromCache(): void
    {
        $feed = $this->tempCopy('rss2.xml');
        $parser = new Parser();
        $parser->cachePath = $this->tempDir;
        $parser->expiryMinutes = 60;

        $parser->parse($feed, 'feed.json');

        // Make the source "older" than the cache, then destroy it: a cache
        // miss now cannot silently re-read the (now broken) source file.
        file_put_contents($feed, 'this is not xml at all');
        touch($feed, time() - 3600);

        $parser->parse($feed, 'feed.json');

        $this->assertSame('Test Feed', $parser->getData(DataKey::Meta)['title']);
        $this->assertSame(3, $parser->numItems);
        $this->assertStringContainsString('<rss', $parser->rawData);
        $this->assertSame(FeedFormat::Rss, $parser->format);
        $this->assertSame('2.0', $parser->formatVersion);
    }

    public function testExpiredCacheIsRefetched(): void
    {
        $feed = $this->tempCopy('rss2.xml');
        $parser = new Parser();
        $parser->cachePath = $this->tempDir;
        $parser->expiryMinutes = 0;

        $parser->parse($feed, 'feed.json');

        file_put_contents($feed, 'this is not xml at all');
        touch($feed, time() - 3600);

        $this->expectException(ParseException::class);
        $parser->parse($feed, 'feed.json');
    }

    public function testV2CachePayloadRemainsReadable(): void
    {
        $payload = [
            'data' => ['channel' => ['title' => 'Old cache'], 'items' => []],
            'raw' => '<rss>...</rss>',
        ];
        file_put_contents($this->tempDir . '/feed.json', json_encode($payload, JSON_THROW_ON_ERROR));

        $parser = new Parser();
        $parser->cachePath = $this->tempDir;
        $parser->parse($this->fixture('rss2.xml'), 'feed.json');

        $this->assertSame('Old cache', $parser->getData(DataKey::Meta)['title']);
        $this->assertNull($parser->format);
        $this->assertSame(0, $parser->cacheAge);
    }

    public function testCorruptCacheThrowsCacheException(): void
    {
        file_put_contents($this->tempDir . '/feed.json', 'not json {{{');

        $feed = $this->tempCopy('rss2.xml');
        touch($feed, time() - 3600);

        $parser = new Parser();
        $parser->cachePath = $this->tempDir;

        $this->expectException(CacheException::class);
        $parser->parse($feed, 'feed.json');
    }

    public function testUnwritableCachePathThrowsCacheException(): void
    {
        $parser = new Parser();
        $parser->cachePath = $this->tempDir . '/does-not-exist';

        $this->expectException(CacheException::class);
        $parser->parse($this->fixture('rss2.xml'), 'feed.json');
    }

    public function testCacheFileNameIsStrippedToBasename(): void
    {
        $parser = new Parser();
        $parser->cachePath = $this->tempDir;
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
