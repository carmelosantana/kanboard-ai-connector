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
     * [outcome, decoded, json]. Text over MAX_BYTES is output_too_large before it is decoded;
     * any other value is encoded once, which is both the size measure and the delta, and one
     * that cannot be encoded is invalid_output. outcome is
     * `stop` (decoded is a non-empty array), `invalid_output` or `output_too_large` (decoded
     * is [] for both). json is the document to show, '' when there is none.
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
            $decoded = self::decode($content) ?? [];
            $json = $decoded !== [] ? (string) json_encode($decoded) : $content;
        } else {
            // Any other value is encoded once: the size measure and the delta. A value that
            // cannot be encoded (invalid UTF-8, INF, NAN, ...) has no size to check: invalid.
            $json = json_encode($raw);
            if ($json === false) {
                return ['invalid_output', [], ''];
            }
            if (strlen($json) > self::MAX_BYTES) {
                return ['output_too_large', [], ''];
            }
            $decoded = self::normalize($raw);
        }
        if (strlen($json) > self::MAX_BYTES) {
            return ['output_too_large', [], ''];
        }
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
