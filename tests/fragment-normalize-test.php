<?php
/**
 * CLI regression: HTML fragment normalize + UTF-8 alt/title round-trip (no WordPress).
 * Run: php tests/fragment-normalize-test.php
 */

if (!function_exists('wp_unslash')) {
    function wp_unslash($value)
    {
        return stripslashes($value);
    }
}

require_once dirname(__DIR__) . '/includes/gumlet-html-fragment.php';

function gumlet_test_fail($message)
{
    fwrite(STDERR, "FAIL: $message\n");
    exit(1);
}

$escaped = '<img fetchpriority="high" src="\/uploads\/photo-1024x545.png" srcset="\/uploads\/photo.png 1440w" />';

$normalized = gumlet_normalize_html_fragment_for_dom($escaped);

$ok = strpos($normalized, '/uploads/photo-1024x545.png') !== false
    && strpos($normalized, '/uploads/photo.png 1440w') !== false
    && strpos($normalized, '\\/') === false;

if (!$ok) {
    gumlet_test_fail("expected unescaped paths in fragment.\nGot: $normalized");
}

echo "OK: fragment normalize\n";

$alt = 'Δοκιμή εικόνας';
$title = 'Τίτλος';
$img = '<img width="504" height="215" src="\/uploads\/logo.png?quality=80&amp;compress=true" alt="' . $alt . '" title="' . $title . '" decoding="async">';

$prepared = gumlet_prepare_html_fragment_for_dom($img);
if (strpos($prepared, '<?xml encoding="UTF-8">') !== 0) {
    gumlet_test_fail("expected a UTF-8 encoding hint.\nGot: $prepared");
}
if (strpos($prepared, '/uploads/logo.png?quality=80&amp;compress=true') === false) {
    gumlet_test_fail("expected JSON-escaped slashes to be normalized.\nGot: $prepared");
}

$doc = new DOMDocument();
libxml_use_internal_errors(true);
$doc->loadHTML($prepared, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
libxml_clear_errors();

$image = $doc->getElementsByTagName('img')->item(0);
if (!$image) {
    gumlet_test_fail('img node was not parsed');
}
if ($image->getAttribute('alt') !== $alt) {
    gumlet_test_fail('alt was corrupted: ' . $image->getAttribute('alt'));
}
if ($image->getAttribute('title') !== $title) {
    gumlet_test_fail('title was corrupted: ' . $image->getAttribute('title'));
}
if ($image->getAttribute('src') !== '/uploads/logo.png?quality=80&compress=true') {
    gumlet_test_fail('src was corrupted: ' . $image->getAttribute('src'));
}

$saved = $doc->saveHTML($image);
if (strpos($saved, '<?xml') !== false || strpos($saved, 'Î') !== false) {
    gumlet_test_fail("saved img tag is not clean UTF-8.\nGot: $saved");
}
if (strpos($saved, $alt) === false || strpos($saved, $title) === false) {
    gumlet_test_fail("saved img tag dropped non-ASCII text.\nGot: $saved");
}

$source_title = 'Πηγή';
$source = '<source srcset="/uploads/a.png 100w" type="image/png" title="' . $source_title . '">';
$source_doc = new DOMDocument();
libxml_use_internal_errors(true);
$source_doc->loadHTML(gumlet_prepare_html_fragment_for_dom($source));
libxml_clear_errors();
$source_tag = $source_doc->getElementsByTagName('source')->item(0);
if (!$source_tag || $source_tag->getAttribute('title') !== $source_title) {
    gumlet_test_fail('source title was corrupted');
}
$saved_source = $source_doc->saveHTML($source_tag);
if (strpos($saved_source, '<?xml') !== false || strpos($saved_source, $source_title) === false) {
    gumlet_test_fail("saved source tag is not clean UTF-8.\nGot: $saved_source");
}

echo "OK: utf-8 alt and title\n";
