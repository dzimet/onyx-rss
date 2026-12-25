# onyx-rss

[![CI](https://github.com/dzimet/onyx-rss/actions/workflows/ci.yml/badge.svg)](https://github.com/dzimet/onyx-rss/actions/workflows/ci.yml)

Lightweight, SAX-based parser for **RSS 0.9x / 2.0** feeds with built-in file
caching. Zero dependencies beyond PHP's `curl`, `json` and `xml` extensions.

`onyx-rss` is a modernized port of the **ONYX RSS parser** written by
Edward R. Swindelles in 2003 (see [History](#history)). This release brings the
codebase up to date: strict types, namespaced PSR-4 classes, PHP 8.1+, proper
exception-based error handling, hardened HTTP fetching, and JSON caching.

## Installation

```bash
composer require dzimet/onyx-rss
```

Requires PHP 8.1 or newer with the `curl`, `json`, and `xml` extensions.

## Usage

```php
use Onyx\Rss\Parser;

$parser = new Parser();

// Fetch and parse a feed (no caching).
$parser->parse('https://example.com/feed.xml');

// Channel metadata: title, link, description, language, ...
$meta = $parser->getData(Parser::DATA_META);
echo $meta['title'];

// Iterate items.
while ($item = $parser->getNextItem()) {
    echo $item['title'], "\n";
    echo $item['link'], "\n";
}
```

### Caching

Pass a cache file name to `parse()` to store the result (plus the raw feed) as
a single JSON file inside the cache path. Subsequent parses within the expiry
window are served from disk; remote feeds are also re-validated against their
`Last-Modified` header.

```php
$parser = new Parser();
$parser->setCachePath('/var/cache/feeds')  // defaults to sys_get_temp_dir()
       ->setExpiryTime(30);                // minutes; defaults to 180

$parser->parse('https://example.com/feed.xml', 'example.xml');

echo $parser->cacheAge();                  // minutes since the feed was fetched
```

### Other data sections

```php
$parser->getData(Parser::DATA_META);        // channel metadata
$parser->getData(Parser::DATA_ITEMS);       // list of items
$parser->getData(Parser::DATA_IMAGE);       // channel <image>, if present
$parser->getData(Parser::DATA_TEXT_INPUT);  // channel <textinput>, if present
$parser->getData(Parser::DATA_NAMESPACES);  // xmlns declarations
$parser->getData(Parser::DATA_CACHE_AGE);   // cache age in minutes
$parser->getRawData();                      // original, unparsed feed

$parser->numItems();
$parser->itemAt(0);          // throws InvalidItemException if absent
$parser->getNextItem(5);     // stop after 5 items
```

### Objects instead of arrays

```php
$parser->setFetchMode(Parser::FETCH_OBJECT);
$parser->parse('https://example.com/feed.xml');

foreach ($parser->getData(Parser::DATA_ITEMS) as $item) {
    echo $item->title;
}
```

### Error handling

All failures throw exceptions implementing `Onyx\Rss\Exception\ExceptionInterface`:

| Exception | Thrown when |
| --- | --- |
| `Exception\FetchException` | Feed cannot be fetched/read, or returns HTTP 4xx/5xx |
| `Exception\ParseException` | Feed is not well-formed XML |
| `Exception\CacheException` | Cache file cannot be written/read or is corrupted |
| `Exception\InvalidItemException` | Requested item index does not exist |

```php
use Onyx\Rss\Exception\ExceptionInterface;
use Onyx\Rss\Parser;

try {
    (new Parser())->parse('https://example.com/broken.xml');
} catch (ExceptionInterface $e) {
    // handle gracefully
}
```

### Encoding

The constructor accepts optional source and target encodings, passed through to
the underlying XML parser:

```php
$parser = new Parser(sourceEncoding: 'ISO-8859-1', targetEncoding: 'UTF-8');
```

## Upgrading from ONYX RSS 1.x

| 1.x | 2.x |
| --- | --- |
| `new ONYX_RSS()` | `new Onyx\Rss\Parser()` |
| `ONYX_META`, `ONYX_ITEMS`, ... | `Parser::DATA_META`, `Parser::DATA_ITEMS`, ... |
| `ONYX_FETCH_ASSOC` / `ONYX_FETCH_OBJECT` | `Parser::FETCH_ASSOC` / `Parser::FETCH_OBJECT` |
| Errors echoed when `debugMode` on; `false` returns | Exceptions thrown |
| `getData()` by-reference | `getData()` returns value (`null` when absent) |
| `getNextItem()`/`itemAt()` return `false` | Return `null` / throw `InvalidItemException` |
| `setDebugMode()`, `parseLocal()`, `startBuffer()`, `endBuffer()` | Removed |
| Cache as PHP `serialize()` + separate `.raw` file | Single atomic JSON file (not compatible; clear old caches) |
| Default cache path: library directory | Default cache path: `sys_get_temp_dir()` |

## History

The original ONYX RSS parser was released in 2003 by Ed Swindelles and became a
small part of the early-RSS PHP ecosystem. Development stopped around 2005 and
the original site is gone; this port is based on the last surviving 1.3 source.
It remains MIT-licensed with the original copyright preserved.

## Development

```bash
composer install
composer test    # PHPUnit
composer lint    # phpcs (PSR-12)
composer lint:fix
```

## License

MIT — see [LICENSE](LICENSE). Portions copyright (c) 2003 Edward R. Swindelles.
