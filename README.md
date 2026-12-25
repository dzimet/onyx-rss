# onyx-rss

[![CI](https://github.com/dzimet/onyx-rss/actions/workflows/ci.yml/badge.svg)](https://github.com/dzimet/onyx-rss/actions/workflows/ci.yml)

Feed parser for **RSS 0.9x/2.0, RSS 1.0 (RDF) and Atom** with file caching and
conditional GET revalidation. Zero dependencies beyond PHP's `curl`, `json`
and `xml` extensions.

`onyx-rss` is a modernized port of the **ONYX RSS parser** written by
Edward R. Swindelles in 2003 (see [History](#history)), extended well beyond
the original's scope.

## Requirements

PHP **8.4** or newer (enums, property hooks, asymmetric visibility) with the
`curl`, `json` and `xml` extensions.

## Installation

```bash
composer require dzimet/onyx-rss
```

## Usage

```php
use Onyx\Rss\DataKey;
use Onyx\Rss\Parser;

$parser = new Parser();
$parser->parse('https://example.com/feed.xml');

// Feed/channel metadata.
$meta = $parser->getData(DataKey::Meta);
echo $meta['title'];

// Format detection.
echo $parser->format->value;        // 'rss' | 'rdf' | 'atom'
echo $parser->formatVersion;        // '2.0', '1.0', '0.3', ...

echo $parser->numItems;             // count (property hook)

while ($item = $parser->getNextItem()) {
    echo $item['title'], "\n";
    echo $item['link'], "\n";
}
```

Supported formats — detected automatically from the root element; anything
else throws:

| Family | Cases | `format` | `formatVersion` |
| --- | --- | --- | --- |
| RSS | 0.90, 0.91, 0.92, 0.93, 0.94, 2.0 | `FeedFormat::Rss` | from `version` attribute |
| RSS 1.0 | RDF (`<rdf:RDF>`) | `FeedFormat::Rdf` | `'1.0'` |
| Atom | 0.3 and 1.0 | `FeedFormat::Atom` | `'0.3'` / `'1.0'` |

### Data sections

```php
$parser->getData(DataKey::Meta);         // channel / feed metadata
$parser->getData(DataKey::Items);        // list of items or entries
$parser->getData(DataKey::Image);        // channel <image>, if present
$parser->getData(DataKey::TextInput);    // channel <textinput>, if present
$parser->getData(DataKey::Namespaces);   // xmlns declarations
$parser->rawData;                        // original, unparsed feed

$parser->itemAt(0);          // throws InvalidItemException if absent
$parser->getNextItem(5);     // stop after 5 items
```

### Caching and conditional GET

Pass a cache file name to `parse()` to store the result as a single JSON file
inside the cache path. Expired caches are refreshed with a **conditional GET**
(`If-None-Match` / `If-Modified-Since`): unchanged feeds cost a 304 instead of
a full download, and the cache age reflects when the content actually changed.

```php
$parser = new Parser();
$parser->cachePath = '/var/cache/feeds';   // defaults to sys_get_temp_dir()
$parser->expiryMinutes = 30;               // defaults to 180

$parser->parse('https://example.com/feed.xml', 'example.xml');

echo $parser->cacheAge;                     // minutes since the last real fetch
```

Cache writes are atomic (temp file + rename), the cache file name is stripped
to its basename, and both cache reads and writes are free of `unserialize()`.

### Objects instead of arrays

```php
$parser->fetchMode = FetchMode::Object;

foreach ($parser->getData(DataKey::Items) as $item) {
    echo $item->title;
}
```

### Data shapes

- Leaf elements are plain strings: `<title>Example</title>` → `'Example'`.
- Repeated sibling elements become **lists**: two `<category>` tags →
  `['news', 'tech']`.
- Elements with **attributes** become `['value' => ?, '@attributes' => [...]]`
  (the `value` key is omitted for empty elements):

  ```php
  $item['enclosure'];
  // ['@attributes' => ['url' => '...', 'type' => 'audio/mpeg', 'length' => '...']]

  $item['guid'];
  // ['value' => 'urn:x:1', '@attributes' => ['isPermaLink' => 'false']]
  ```

- Namespaced elements keep their prefixed names (`'dc:creator'`,
  `'content:encoded'`, `'itunes:duration'`, ...).

### Normalized keys

Whatever the format, items/entries get these keys derived from the raw data
when derivable and not already present:

| Key | RSS 2.0 | RSS 1.0 (RDF) | Atom |
| --- | --- | --- | --- |
| `id` | `guid` | `rdf:about` attribute | `id` |
| `link` | `link` | `link` | first `link[rel=alternate]` href (fallback `self`) |
| `description` | `description` → `content:encoded` | same | `content` → `summary` |
| `author` | `author` → `dc:creator` | `dc:creator` | first `author > name` |
| `date` | `pubDate` → `dc:date` | `dc:date` | `published` → `updated` |
| `categories` | `category` list | — | `category/@term` list |

Atom entries additionally expose `links` (all raw `<link>` elements) and
`authors` (all raw `<author>` blocks); feed metadata gets normalized `link`
and `description` (from `subtitle`/`tagline`) the same way.

### Error handling

All failures throw exceptions implementing `Onyx\Rss\Exception\ExceptionInterface`:

| Exception | Thrown when |
| --- | --- |
| `FetchException` | Feed cannot be fetched/read, or returns HTTP 4xx/5xx |
| `ParseException` | Feed is not well-formed XML |
| `UnsupportedFormatException` | Valid XML, but not RSS/RDF/Atom (e.g. an HTML page) |
| `CacheException` | Cache file cannot be written/read or is corrupted |
| `InvalidItemException` | Requested item index does not exist |

```php
use Onyx\Rss\Exception\ExceptionInterface;

try {
    $parser->parse('https://example.com/maybe-a-web-page');
} catch (ExceptionInterface $e) {
    // handle gracefully
}
```

### Encoding

The constructor accepts optional source and target encodings, passed through
to the underlying XML parser:

```php
$parser = new Parser(sourceEncoding: 'ISO-8859-1', targetEncoding: 'UTF-8');
```

## Upgrading

### From 2.x

| 2.x | 3.x |
| --- | --- |
| `Parser::DATA_META`, ... | `DataKey::Meta`, ... |
| `Parser::FETCH_OBJECT` + `setFetchMode()` | `FetchMode::Object` + `$parser->fetchMode =` |
| `setCachePath()` / `setExpiryTime()` | `$parser->cachePath =` / `$parser->expiryMinutes =` |
| `numItems()`, `getRawData()`, `cacheAge()` | `$parser->numItems`, `$parser->rawData`, `$parser->cacheAge` (property hooks) |
| Attributes discarded, repeated elements concatenated | attributes under `@attributes`, repeats as lists |
| RSS 0.9x/2.0 only; other formats parsed as garbage or silently empty | RSS 0.9x/2.0 + RDF + Atom, foreign documents rejected |
| — | conditional GET revalidation, `format`/`formatVersion`, `UnsupportedFormatException` |

2.x cache files remain readable (new payload fields are optional).

### From original ONYX RSS 1.x

| 1.x | 3.x |
| --- | --- |
| `new ONYX_RSS()` | `new Onyx\Rss\Parser()` |
| `ONYX_META`, `ONYX_ITEMS`, ... | `DataKey::Meta`, `DataKey::Items`, ... |
| Errors echoed when `debugMode` on; `false` returns | Exceptions thrown |
| `setDebugMode()`, `parseLocal()`, `startBuffer()`, `endBuffer()` | Removed |
| Cache as PHP `serialize()` + separate `.raw` file | Single atomic JSON file |
| Default cache path: library directory | Default cache path: `sys_get_temp_dir()` |

## History

The original ONYX RSS parser was released in 2003 by Ed Swindelles and became
a small part of the early-RSS PHP ecosystem. Development stopped around 2005
and the original site is gone; this port is based on the last surviving 1.3
source. It remains MIT-licensed with the original copyright preserved.

## Development

```bash
composer install
composer test    # PHPUnit (incl. a live conditional-GET suite on php -S)
composer lint    # phpcs (PSR-12)
composer lint:fix
```

## License

MIT — see [LICENSE](LICENSE). Portions copyright (c) 2003 Edward R. Swindelles.
