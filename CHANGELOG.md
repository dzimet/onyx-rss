# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [3.0.0] - 2026-12-25

### Added

- **Atom 0.3 and 1.0** support: `feed`/`entry` parsing, `link[@href]`
  resolution (alternate → fallback self), `author > name` extraction,
  `content`/`summary` → description, 0.3 aliases (`created`/`issued`/
  `modified`/`tagline`).
- **RSS 1.0 (RDF)** support: `rdf:about` ids, item ordering per the channel's
  `items`/`rdf:li` list (document order as fallback).
- Automatic format detection with `Parser::$format` (new `FeedFormat` enum)
  and `Parser::$formatVersion`; documents whose root element is not a feed
  now throw the new `UnsupportedFormatException` instead of silently
  producing an empty result.
- **Element attributes** (the original 1.x TODO): leaves carrying attributes
  become `['value' => ?, '@attributes' => [...]]`.
- Normalized cross-format item keys: `id`, `link`, `description`, `author`,
  `date`, `categories` (raw elements are preserved alongside).
- **Conditional GET revalidation**: cached ETags / Last-Modified values are
  sent as `If-None-Match` / `If-Modified-Since`; a 304 keeps the cached data
  and refreshes the revalidation window, so `cacheAge` reflects when content
  actually changed.
- `$parser->format`, `$parser->formatVersion`, `$parser->rawData`,
  `$parser->numItems`, `$parser->cacheAge` (property hooks) replace the
  corresponding getters.
- Test suite expanded to cover all three formats, attribute/list shapes,
  normalization, format rejection, and a live conditional-GET cycle against
  `php -S`.

### Changed

- **Requires PHP 8.4+** (enums, property hooks, asymmetric visibility).
- `Parser::DATA_*` constants replaced by the `DataKey` enum:
  `getData(DataKey::Meta)`, `getData(DataKey::Items)`, ...
- `Parser::FETCH_*` + `setFetchMode()` replaced by the `FetchMode` enum and a
  plain property assignment: `$parser->fetchMode = FetchMode::Object;`
- `setCachePath()` / `setExpiryTime()` fluent setters replaced by
  `$parser->cachePath` / `$parser->expiryMinutes` (the latter validates via a
  set hook).
- Repeated sibling elements are collected into **lists** instead of having
  their text concatenated (e.g. two `<category>` tags are now
  `['news', 'tech']`, not `'newstech'`).
- Remote cache revalidation no longer issues a HEAD probe; expiry-driven
  refreshes go straight to a conditional GET.
- Cache payload gained `format`, `format_version`, `validators` and
  `fetched_at` keys; 2.x payload files remain readable and are upgraded on
  next refresh.

### Fixed

- Whitespace between a container element and its first child created junk
  keys named after the container (e.g. `channel['channel'] = "\n  "`).
- Remote `<textInput>` (the spec-cased tag from RSS 0.91/1.0) was missed
  because container matching was byte-exact; section matching is now
  case-insensitive.
- Unsupported encodings on PHP ≥ 8.4 (which throws `ValueError` from the
  ext-xml functions) are again converted to `InvalidArgumentException`.

## [2.0.0] - 2026-12-25

Revival of the abandoned ONYX RSS parser (last upstream release: 1.3),
modernized for PHP 8.1+.

### Added

- PSR-4 namespaced package (`Onyx\Rss\Parser`) with `composer.json` and CI.
- Exception-based error handling under `Onyx\Rss\Exception\*`, all
  implementing `ExceptionInterface`.
- HTTP fetching via cURL with TLS peer/host verification, redirect following,
  connection/response timeouts, and HTTP error status detection.
- Atomic cache writes (temp file + rename); cache is a single JSON file
  instead of a `serialize()` blob plus sidecar `.raw` file.
- `getRawData()`, `getCachePath()`, `getExpiryTime()`, `getFetchMode()`,
  `cacheAge()` accessors.
- Test suite (PHPUnit) and PSR-12 coding standard (phpcs).

### Changed

- Minimum PHP version is 8.1; `declare(strict_types=1)` everywhere.
- The global `ONYX_RSS` class is now `Onyx\Rss\Parser`; the `ONYX_*`
  constants are now `Parser::*` class constants.
- `parse()`, `getNextItem()`, and `itemAt()` are fully typed;
  `getNextItem()` returns `null` instead of `false`, and missing data
  sections return `null` instead of `false`.
- `itemAt()` throws `InvalidItemException` instead of echoing an error.
- Default cache path is `sys_get_temp_dir()` instead of the library directory.
- XML handlers are private, closure-based callbacks (the deprecated-by-PHP-8.4
  `xml_set_object()` pattern is gone).

### Removed

- `setDebugMode()` / HTML error echoing, `parseLocal()`,
  `startBuffer()` / `endBuffer()`, and the PHP 4 compatibility constructor.

### Fixed

- Channel-level elements appearing *after* the last `<item>` (e.g.
  `managingEditor`) were stored onto the previous item instead of the channel.
- Remote `Last-Modified` probing used an undefined `$host` variable in the
  `fsockopen` fallback path.
- Typo `__LINE-2` in an error-reporting call.
- Cache reads used `unserialize()` on file contents without
  `allowed_classes => false`; cache payloads are now JSON, so no object
  instantiation can occur.
- `isLocalFilename()` / `isLocalFileName()` case mismatch.

## [1.3] - 2005-11-09 (upstream)

- Final upstream release of the ONYX RSS parser by Edward R. Swindelles.

[3.0.0]: https://github.com/dzimet/onyx-rss/releases/tag/v3.0.0
[2.0.0]: https://github.com/dzimet/onyx-rss/releases/tag/v2.0.0
