<?php
/**
 * Normalize HTML snippets before DOMDocument::loadHTML (JSON-escaped quotes/slashes).
 *
 * @package gumlet-wordpress
 * @param string $fragment Raw matched tag from output buffer.
 * @return string
 */
function gumlet_normalize_html_fragment_for_dom($fragment)
{
    if (!is_string($fragment) || $fragment === '') {
        return $fragment;
    }
    if (function_exists('wp_unslash')) {
        $fragment = wp_unslash($fragment);
    } else {
        $fragment = stripslashes($fragment);
    }
    // JSON encodes forward slashes in URLs as \/ — libxml needs real slashes.
    $fragment = str_replace('\\/', '/', $fragment);
    return $fragment;
}

/**
 * Normalize a tag and tell libxml the fragment is UTF-8.
 *
 * loadHTML defaults to ISO-8859-1. Without this hint, non-ASCII alt and title
 * text (Greek and other UTF-8) is written back as mojibake by saveHTML.
 * Do not entity-encode the tag: htmlspecialchars turns `<img` into `&lt;img`,
 * so getElementsByTagName('img') stays empty.
 *
 * @param string $fragment Raw matched tag from output buffer.
 * @return string
 */
function gumlet_prepare_html_fragment_for_dom($fragment)
{
    $fragment = gumlet_normalize_html_fragment_for_dom($fragment);
    if (!is_string($fragment) || $fragment === '') {
        return $fragment;
    }
    if (strncmp($fragment, '<?xml ', 6) === 0) {
        return $fragment;
    }
    return '<?xml encoding="UTF-8">' . $fragment;
}
