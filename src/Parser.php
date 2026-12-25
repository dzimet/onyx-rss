<?php

declare(strict_types=1);

/*
 * This file is part of the onyx-rss package.
 *
 * Modernized port of the ONYX RSS parser (v1.3) by Edward R. Swindelles,
 * originally published at http://www.readinged.com/onyx/rss/ (now defunct).
 *
 * Copyright (c) 2003 Edward R. Swindelles
 * Copyright (c) 2026 dzimet
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Onyx\Rss;

use InvalidArgumentException;
use Onyx\Rss\Exception\CacheException;
use Onyx\Rss\Exception\FetchException;
use Onyx\Rss\Exception\InvalidItemException;
use Onyx\Rss\Exception\ParseException;
use Onyx\Rss\Exception\UnsupportedFormatException;
use Onyx\Rss\Handler\AtomHandler;
use Onyx\Rss\Handler\HandlerInterface;
use Onyx\Rss\Handler\RdfHandler;
use Onyx\Rss\Handler\RssHandler;
use RuntimeException;
use ValueError;

/**
 * Parser for RSS 0.9x/2.0, RSS 1.0 (RDF) and Atom feeds.
 *
 * Feeds are fetched over HTTP(S) with cURL or read from the local filesystem,
 * parsed into feed metadata and items, and optionally cached to disk as a
 * single JSON file. Expired caches are refreshed with conditional GETs
 * (ETag / Last-Modified), so unchanged feeds cost a 304 instead of a full
 * transfer.
 *
 * Data shapes: plain strings for leaf elements; leaves that carry attributes
 * become ['value' => ?, '@attributes' => [...]]; repeated sibling elements
 * become lists. Items additionally get normalized keys (id, link,
 * description, author, date, categories) where derivable.
 *
 * Errors are reported by throwing exceptions implementing
 * {@see \Onyx\Rss\Exception\ExceptionInterface}.
 */
final class Parser
{
    public const VERSION = '3.0.0';

    /** Default cache expiry, in minutes. */
    public const DEFAULT_EXPIRY_MINUTES = 180;

    private const HTTP_TIMEOUT_SECONDS = 30;
    private const HTTP_CONNECT_TIMEOUT_SECONDS = 10;
    private const MAX_REDIRECTS = 5;

    /** Directory in which cache files are stored. */
    public string $cachePath;

    /** Default cache lifetime, in minutes. */
    public int $expiryMinutes = self::DEFAULT_EXPIRY_MINUTES {
        set (int $minutes) {
            if ($minutes < 0) {
                throw new ValueError('Expiry minutes must not be negative.');
            }

            $this->expiryMinutes = $minutes;
        }
    }

    /** Whether getData() returns associative arrays or objects. */
    public FetchMode $fetchMode = FetchMode::Assoc;

    /** Number of parsed items/entries. */
    public int $numItems {
        get {
            return isset($this->data['items']) ? count($this->data['items']) : 0;
        }
    }

    /** Minutes elapsed since the feed content was last actually fetched. */
    public int $cacheAge {
        get {
            return $this->fetchedAt === 0 ? 0 : (int) ceil((time() - $this->fetchedAt) / 60);
        }
    }

    /** Raw, unparsed feed content from the last parse. */
    public private(set) string $rawData = '';

    /** Feed format detected by the last parse, if any. */
    public private(set) ?FeedFormat $format = null;

    /** Feed version reported by the format (e.g. "2.0", "1.0", "0.3"). */
    public private(set) ?string $formatVersion = null;

    private ?\XMLParser $parser = null;

    private ?HandlerInterface $handler = null;

    /**
     * @var array<string, mixed>
     */
    private array $data = [];

    private int $fetchedAt = 0;

    private int $outputIndex = -1;

    /**
     * @var array<string, string>
     */
    private array $validators = [];

    public function __construct(
        private readonly ?string $sourceEncoding = null,
        private readonly ?string $targetEncoding = null,
    ) {
        $this->cachePath = sys_get_temp_dir();
    }

    /**
     * Fetch, parse and (optionally) cache a feed.
     *
     * @param string    $uri           HTTP(S) URL or local path of the feed.
     * @param string|null $cache       Cache file name (basename only); null disables caching.
     * @param int|null  $expiryMinutes Cache lifetime in minutes; null uses $expiryMinutes.
     *
     * @throws FetchException             If the feed could not be fetched.
     * @throws ParseException             If the feed is not well-formed XML.
     * @throws UnsupportedFormatException If the document is not a recognized feed format.
     * @throws CacheException             If a cache file could not be read or written.
     * @throws InvalidArgumentException   If an encoding is not supported.
     */
    public function parse(string $uri, ?string $cache = null, ?int $expiryMinutes = null): void
    {
        $this->initParser();
        $this->resetVars();

        $cacheFile = $cache !== null
            ? rtrim($this->cachePath, '/\\') . DIRECTORY_SEPARATOR . basename($cache)
            : null;

        $hasCache = $cacheFile !== null && is_readable($cacheFile);

        if ($hasCache && !$this->cacheNeedsUpdating($uri, $cacheFile, $expiryMinutes)) {
            $this->readCache($cacheFile);

            return;
        }

        $validators = $hasCache ? $this->peekValidators($cacheFile) : null;
        $fetched = $this->fetch($uri, $validators);

        if ($fetched === null) {
            if ($cacheFile === null) {
                throw new FetchException('Conditional GET returned 304 but no cache file was requested.');
            }

            $this->readCache($cacheFile);
            clearstatcache(true, $cacheFile);
            touch($cacheFile);

            return;
        }

        $this->rawData = $fetched['body'];
        $this->validators = $fetched['validators'];

        if (!xml_parse($this->parser, $this->rawData, true)) {
            throw new ParseException(sprintf(
                'XML error in "%s": %s (at line %d)',
                $uri,
                xml_error_string(xml_get_error_code($this->parser)),
                xml_get_current_line_number($this->parser)
            ));
        }

        $this->data = $this->handler->result();
        $this->fetchedAt = time();

        if ($cacheFile !== null) {
            $this->writeCache($cacheFile);
        }
    }

    /**
     * Return parsed data of the requested type, or null when not available.
     */
    public function getData(DataKey $key): mixed
    {
        return match ($key) {
            DataKey::Meta => $this->section('channel'),
            DataKey::Image => $this->section('image'),
            DataKey::TextInput => $this->section('textinput'),
            DataKey::Namespaces => $this->section('namespaces'),
            DataKey::Items => $this->items(),
        };
    }

    /**
     * Return the next item, or null when exhausted or past $max items.
     */
    public function getNextItem(?int $max = null): array|object|null
    {
        $this->outputIndex++;

        if (($max !== null && $this->outputIndex >= $max) || !isset($this->data['items'][$this->outputIndex])) {
            return null;
        }

        return $this->convert($this->data['items'][$this->outputIndex]);
    }

    /**
     * Return the item at $index.
     *
     * @throws InvalidItemException If no item exists at that index.
     */
    public function itemAt(int $index): array|object
    {
        if (!isset($this->data['items'][$index])) {
            throw new InvalidItemException(sprintf('No item exists at index %d.', $index));
        }

        return $this->convert($this->data['items'][$index]);
    }

    private function tagOpen(\XMLParser $parser, string $tag, array $attrs): void
    {
        if ($this->handler === null) {
            $this->handler = $this->createHandler($tag, $attrs);
        }

        $this->handler->tagOpen($tag, $attrs);
    }

    private function tagClose(\XMLParser $parser, string $tag): void
    {
        $this->handler?->tagClose($tag);
    }

    private function cdata(\XMLParser $parser, string $data): void
    {
        $this->handler?->cdata($data);
    }

    /**
     * @param array<string, string> $rootAttrs
     */
    private function createHandler(string $rootTag, array $rootAttrs): HandlerInterface
    {
        return match (strtolower($rootTag)) {
            'rss' => $this->startRss($rootAttrs),
            'feed' => $this->startAtom($rootAttrs),
            'rdf:rdf' => $this->startRdf(),
            default => throw new UnsupportedFormatException(sprintf(
                'Root element <%s> is not a recognized feed format (RSS 2.0/0.9x, RSS 1.0/RDF or Atom).',
                $rootTag
            )),
        };
    }

    /**
     * @param array<string, string> $attrs
     */
    private function startRss(array $attrs): RssHandler
    {
        $this->format = FeedFormat::Rss;
        $this->formatVersion = isset($attrs['version']) ? (string) $attrs['version'] : null;

        return new RssHandler();
    }

    /**
     * @param array<string, string> $attrs
     */
    private function startAtom(array $attrs): AtomHandler
    {
        $namespace = (string) ($attrs['xmlns'] ?? '');
        $version = $namespace === 'http://purl.org/atom/ns#' || ($attrs['version'] ?? null) === '0.3' ? '0.3' : '1.0';

        $this->format = FeedFormat::Atom;
        $this->formatVersion = $version;

        return new AtomHandler();
    }

    private function startRdf(): RdfHandler
    {
        $this->format = FeedFormat::Rdf;
        $this->formatVersion = '1.0';

        return new RdfHandler();
    }

    private function initParser(): void
    {
        if (!function_exists('xml_parser_create')) {
            throw new RuntimeException('PHP\'s XML extension is not available.');
        }

        if ($this->parser !== null) {
            xml_parser_free($this->parser);
            $this->parser = null;
        }

        if ($this->sourceEncoding !== null) {
            try {
                $parser = @xml_parser_create($this->sourceEncoding);
            } catch (ValueError $exception) {
                throw new InvalidArgumentException(
                    sprintf('Unsupported source encoding "%s".', $this->sourceEncoding),
                    0,
                    $exception
                );
            }

            if ($parser === false) {
                throw new InvalidArgumentException(
                    sprintf('Unsupported source encoding "%s".', $this->sourceEncoding)
                );
            }
        } else {
            $parser = xml_parser_create();
        }

        if ($this->targetEncoding !== null) {
            try {
                $targetEncodingAccepted = @xml_parser_set_option(
                    $parser,
                    XML_OPTION_TARGET_ENCODING,
                    $this->targetEncoding
                );
            } catch (ValueError $exception) {
                xml_parser_free($parser);

                throw new InvalidArgumentException(
                    sprintf('Unsupported target encoding "%s".', $this->targetEncoding),
                    0,
                    $exception
                );
            }

            if (!$targetEncodingAccepted) {
                xml_parser_free($parser);

                throw new InvalidArgumentException(
                    sprintf('Unsupported target encoding "%s".', $this->targetEncoding)
                );
            }
        }

        xml_parser_set_option($parser, XML_OPTION_CASE_FOLDING, 0);
        xml_set_element_handler(
            $parser,
            function (\XMLParser $parser, string $tag, array $attrs): void {
                $this->tagOpen($parser, $tag, $attrs);
            },
            function (\XMLParser $parser, string $tag): void {
                $this->tagClose($parser, $tag);
            }
        );
        xml_set_character_data_handler(
            $parser,
            function (\XMLParser $parser, string $data): void {
                $this->cdata($parser, $data);
            }
        );

        $this->parser = $parser;
    }

    private function resetVars(): void
    {
        $this->rawData = '';
        $this->data = [];
        $this->fetchedAt = 0;
        $this->outputIndex = -1;
        $this->validators = [];
        $this->format = null;
        $this->formatVersion = null;
        $this->handler = null;
    }

    /**
     * Fetch feed contents via cURL (http/https) or the filesystem. Returns
     * null when a conditional GET gets a 304 Not Modified.
     *
     * @param array<string, string>|null $validators Validators to revalidate with.
     *
     * @return array{body: string, validators: array<string, string>}|null
     */
    private function fetch(string $uri, ?array $validators = null): ?array
    {
        if ($this->isRemote($uri)) {
            return $this->httpRequest($uri, $validators);
        }

        $data = @file_get_contents($uri);

        if ($data === false) {
            throw new FetchException(sprintf('Could not read "%s". Check the path and permissions.', $uri));
        }

        return ['body' => $data, 'validators' => []];
    }

    /**
     * @param array<string, string>|null $validators
     *
     * @return array{body: string, validators: array<string, string>}|null
     */
    private function httpRequest(string $uri, ?array $validators): ?array
    {
        $ch = curl_init($uri);

        if ($ch === false) {
            throw new FetchException(sprintf('Could not initialize cURL for "%s".', $uri));
        }

        $responseHeaders = [];

        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => self::MAX_REDIRECTS,
            CURLOPT_CONNECTTIMEOUT => self::HTTP_CONNECT_TIMEOUT_SECONDS,
            CURLOPT_TIMEOUT => self::HTTP_TIMEOUT_SECONDS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_ENCODING => '',
            CURLOPT_USERAGENT => 'onyx-rss/' . self::VERSION,
        ];

        if ($validators !== null && $validators !== []) {
            $requestHeaders = [];

            if (isset($validators['etag'])) {
                $requestHeaders[] = 'If-None-Match: ' . $validators['etag'];
            }

            if (isset($validators['last_modified'])) {
                $requestHeaders[] = 'If-Modified-Since: ' . $validators['last_modified'];
            }

            if ($requestHeaders !== []) {
                $options[CURLOPT_HTTPHEADER] = $requestHeaders;
            }
        }

        $options[CURLOPT_HEADERFUNCTION] =
            static function (\CurlHandle $ch, string $line) use (&$responseHeaders): int {
                $responseHeaders[] = $line;

                return strlen($line);
            };

        curl_setopt_array($ch, $options);

        $body = curl_exec($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($errno !== 0 || !is_string($body)) {
            throw new FetchException(sprintf('Could not fetch "%s": %s', $uri, $error));
        }

        if ($status === 304) {
            return null;
        }

        if ($status >= 400) {
            throw new FetchException(sprintf('Fetching "%s" failed with HTTP status %d.', $uri, $status));
        }

        return ['body' => $body, 'validators' => $this->extractValidators($responseHeaders)];
    }

    /**
     * @param list<string> $headers
     *
     * @return array<string, string>
     */
    private function extractValidators(array $headers): array
    {
        $validators = [];

        foreach ($headers as $line) {
            $lower = strtolower($line);

            if (str_starts_with($lower, 'etag:')) {
                $validators['etag'] = trim(substr($line, 5));
            } elseif (str_starts_with($lower, 'last-modified:')) {
                $validators['last_modified'] = trim(substr($line, 14));
            }
        }

        return $validators;
    }

    private function isRemote(string $uri): bool
    {
        return preg_match('#^https?://#i', $uri) === 1;
    }

    private function cacheNeedsUpdating(string $uri, string $cacheFile, ?int $expiryMinutes): bool
    {
        $cacheMod = (int) @filemtime($cacheFile);
        $uriMod = $this->isRemote($uri) ? 0 : (int) (@filemtime($uri) ?: 0);

        $expiry = $expiryMinutes ?? $this->expiryMinutes;

        return (int) ceil((time() - $cacheMod) / 60) >= $expiry || $uriMod >= $cacheMod;
    }

    /**
     * Silently peek at cached validators (for conditional GETs). Null when
     * the cache cannot be used as a validator source.
     *
     * @return array<string, string>|null
     */
    private function peekValidators(string $cacheFile): ?array
    {
        $json = @file_get_contents($cacheFile);

        if ($json === false) {
            return null;
        }

        try {
            $payload = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        if (!is_array($payload)) {
            return null;
        }

        $validators = $payload['validators'] ?? [];

        return is_array($validators) ? array_filter($validators, 'is_string') : [];
    }

    private function readCache(string $cacheFile): void
    {
        $json = @file_get_contents($cacheFile);

        if ($json === false) {
            throw new CacheException(sprintf('Unable to read cache file "%s".', $cacheFile));
        }

        try {
            $payload = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new CacheException(
                sprintf('Cache file "%s" is not valid JSON.', $cacheFile),
                0,
                $exception
            );
        }

        if (
            !is_array($payload)
            || !array_key_exists('data', $payload)
            || !is_array($payload['data'])
            || !array_key_exists('raw', $payload)
            || !is_string($payload['raw'])
        ) {
            throw new CacheException(sprintf('Cache file "%s" has an unexpected format.', $cacheFile));
        }

        $this->data = $payload['data'];
        $this->rawData = $payload['raw'];
        $this->validators = isset($payload['validators']) && is_array($payload['validators'])
            ? array_filter($payload['validators'], 'is_string')
            : [];
        $this->fetchedAt = isset($payload['fetched_at']) ? (int) $payload['fetched_at'] : (int) filemtime($cacheFile);

        $format = $payload['format'] ?? null;
        $this->format = is_string($format) ? FeedFormat::tryFrom($format) : null;
        $this->formatVersion = isset($payload['format_version']) && is_string($payload['format_version'])
            ? $payload['format_version']
            : null;
    }

    private function writeCache(string $cacheFile): void
    {
        $payload = json_encode(
            [
                'data' => $this->data,
                'raw' => $this->rawData,
                'format' => $this->format?->value,
                'format_version' => $this->formatVersion,
                'validators' => $this->validators,
                'fetched_at' => $this->fetchedAt,
            ],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );

        $tempFile = $cacheFile . '.' . bin2hex(random_bytes(6)) . '.tmp';

        if (@file_put_contents($tempFile, $payload) === false) {
            throw new CacheException(sprintf(
                'Unable to write cache file "%s". Check that the cache directory exists and is writeable.',
                $cacheFile
            ));
        }

        if (!rename($tempFile, $cacheFile)) {
            @unlink($tempFile);

            throw new CacheException(sprintf('Unable to move cache file into place at "%s".', $cacheFile));
        }
    }

    private function section(string $name): array|object|null
    {
        if (!isset($this->data[$name])) {
            return null;
        }

        return $this->fetchMode === FetchMode::Assoc ? $this->data[$name] : (object) $this->data[$name];
    }

    private function items(): array|object|null
    {
        if (!isset($this->data['items'])) {
            return null;
        }

        if ($this->fetchMode === FetchMode::Assoc) {
            return $this->data['items'];
        }

        return array_map(
            static fn (array $item): object => (object) $item,
            $this->data['items']
        );
    }

    private function convert(array $item): array|object
    {
        return $this->fetchMode === FetchMode::Assoc ? $item : (object) $item;
    }
}
