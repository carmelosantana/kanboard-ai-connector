<?php

namespace Kanboard\Plugin\AiConnector\Stream\Internal;

use CarmeloSantana\PHPAgents\Provider\Response;

/**
 * The one rule for turning structured-output JSON into a PHP array, shared by
 * ProviderRegistry::structured() and streamed JSON documents. Loadable without
 * php-agents: Response is only touched via instanceof, which resolves lazily.
 */
final class StructuredDecoder
{
    private const MAX_DEPTH = 64;

    /** The most bytes of structured JSON AiConnector reads (256 KiB), streamed or blocking. */
    public const MAX_BYTES = 262144;

    /**
     * The most bytes a blocking structured response may download (1 MiB): room for the provider's
     * envelope around a MAX_BYTES document, small enough that nothing oversized is ever decoded.
     */
    public const MAX_RESPONSE_BYTES = 1048576;

    /** A JSON object/array document as an array; scalars, invalid JSON and over-deep nesting give null. */
    public static function decode(string $json): ?array
    {
        $decoded = json_decode($json, true, self::MAX_DEPTH);
        return is_array($decoded) ? $decoded : null;
    }

    /**
     * The one rule for a blocking structured answer (a decoded array, a Response or JSON text):
     * [outcome, decoded, json]. outcome is `stop` (decoded is a non-empty array),
     * `invalid_output` or `output_too_large` (decoded is [] for both); json is the document to
     * show, '' when there is none.
     *
     * Text over MAX_BYTES is output_too_large before it is decoded; text that does not decode to
     * a non-empty array is invalid_output and shown as sent. Every value then goes the same way:
     * encoded once (the size measure and the delta; a value JSON cannot hold, such as INF from
     * 1e400, invalid UTF-8 or NAN, is invalid_output), held to MAX_BYTES, and decoded again from
     * that JSON, so the result is plain arrays under decode()'s depth rule, objects included.
     * Only an array is a document.
     *
     * @return array{0: 'stop'|'invalid_output'|'output_too_large', 1: array, 2: string}
     */
    public static function document(mixed $raw): array
    {
        if ($raw instanceof Response || is_string($raw)) {
            $content = $raw instanceof Response ? $raw->content : $raw;
            if (strlen($content) > self::MAX_BYTES) {
                return ['output_too_large', [], ''];
            }
            $raw = self::decode($content) ?? [];
            if ($raw === []) {
                return ['invalid_output', [], $content];
            }
        }
        // Zero fractions kept (1.0 decodes back as a float); unicode and slashes unescaped, so
        // the size measure is the document as sent, not up to 6x larger.
        $json = json_encode($raw, JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            return ['invalid_output', [], ''];
        }
        if (strlen($json) > self::MAX_BYTES) {
            return ['output_too_large', [], ''];
        }
        $decoded = is_array($raw) ? (self::decode($json) ?? []) : [];
        return [$decoded !== [] ? 'stop' : 'invalid_output', $decoded, $json];
    }

    /**
     * array as-is when it passes decode()'s depth rule, else []; php-agents Response -> decoded
     * content (or []); anything else -> [].
     */
    public static function normalize(mixed $raw): array
    {
        if (is_array($raw)) {
            return self::withinDepth($raw, 1) ? $raw : [];
        }
        if ($raw instanceof Response) {
            return self::decode($raw->content) ?? [];
        }
        return [];
    }

    /**
     * Whether $value nests fewer than MAX_DEPTH arrays, the rule json_decode() applies to text
     * ($depth is $value's own level). The walk stops at the first branch past the limit, so it
     * recurses at most MAX_DEPTH frames deep.
     */
    private static function withinDepth(array $value, int $depth): bool
    {
        if ($depth >= self::MAX_DEPTH) {
            return false;
        }
        foreach ($value as $item) {
            if (is_array($item) && ! self::withinDepth($item, $depth + 1)) {
                return false;
            }
        }
        return true;
    }
}
