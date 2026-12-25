<?php

declare(strict_types=1);

$hits = (string) getenv('ONYX_TEST_HITS');
$marker = (string) getenv('ONYX_TEST_MARKER');
$path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);

if ($path === '/state') {
    header('Content-Type: text/plain');
    echo $hits !== '' && is_file($hits) ? trim((string) file_get_contents($hits)) : '0';

    exit;
}

if ($path !== '/feed.rss') {
    http_response_code(404);

    exit;
}

$ifNoneMatch = (string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '');

if ($ifNoneMatch !== '' && $hits !== '') {
    $count = is_file($hits) ? (int) trim((string) file_get_contents($hits)) : 0;
    file_put_contents($hits, (string) ($count + 1));
}

$wantV2 = $marker !== '' && is_file($marker);
$etag = $wantV2 ? '"v2"' : '"v1"';

if ($ifNoneMatch === $etag) {
    http_response_code(304);

    exit;
}

$title = $wantV2 ? 'Conditional v2' : 'Conditional v1';

header('ETag: ' . $etag);
header('Content-Type: application/rss+xml; charset=utf-8');

echo <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0"><channel><title>{$title}</title>
<link>https://example.test/</link><description>conditional</description>
<item><title>{$title} item</title><link>https://example.test/1</link></item>
</channel></rss>

XML;
