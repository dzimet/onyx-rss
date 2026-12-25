# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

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

[2.0.0]: https://github.com/dzimet/onyx-rss/releases/tag/v2.0.0
