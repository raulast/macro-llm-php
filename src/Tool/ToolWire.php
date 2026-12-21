<?php

declare(strict_types=1);

namespace MacroLLM\Tool;

use stdClass;

/**
 * The two tool shapes PHP arrays cannot express on their own, fixed at the provider wire.
 *
 * PHP has one array type for both JSON objects and JSON lists, so an empty map such as `'properties' => []`
 * encodes as `[]`. Strict servers reject that — Ollama answers HTTP 400 "Value looks like object, but can't find
 * closing '}' symbol". Schemas often arrive this way through no fault of the caller: decoding an MCP server's
 * `{"properties":{}}` with `json_decode(..., true)` already produces `[]`.
 *
 * In the other direction, tool-call arguments arrive as a JSON string from most OpenAI-compatible servers and as an
 * already-decoded object from others.
 */
final class ToolWire
{
    /**
     * Keywords whose value is a map from names to sub-schemas: an empty one must still be a JSON object.
     */
    private const MAP_KEYWORDS = ['properties', 'patternProperties', '$defs', 'definitions', 'dependentSchemas'];

    /**
     * Keywords whose value is caller data, never a schema: they are passed through untouched.
     */
    private const DATA_KEYWORDS = ['enum', 'const', 'default', 'examples', 'example'];

    /**
     * Returns the schema ready for json_encode(): every empty map keyword, at any depth, becomes `{}`.
     * Lists (`required`, `enum`, ...) keep their list shape. The input array is not modified.
     *
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>|stdClass
     */
    public static function schema(array $schema): array|stdClass
    {
        if ($schema === []) {
            return new stdClass();
        }

        return self::walk($schema);
    }

    /**
     * Decodes tool-call arguments that may come as a JSON string, an already-decoded array, or not at all.
     * Anything that is not a JSON object yields no arguments, as before.
     *
     * @return array<string, mixed>
     */
    public static function arguments(mixed $raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }

        if (!is_string($raw) || $raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param  array<mixed>  $node
     * @return array<mixed>
     */
    private static function walk(array $node): array
    {
        foreach ($node as $key => $value) {
            if (!is_array($value) || (is_string($key) && in_array($key, self::DATA_KEYWORDS, true))) {
                continue;
            }

            if (is_string($key) && in_array($key, self::MAP_KEYWORDS, true)) {
                // The keys of a map are names chosen by the caller, so a property called `default` or `enum` is
                // still a sub-schema: each value is walked as one, never filtered as a keyword.
                $node[$key] = $value === [] ? new stdClass() : array_map(
                    fn(mixed $child): mixed => is_array($child) ? self::walk($child) : $child,
                    $value,
                );
                continue;
            }

            $node[$key] = self::walk($value);
        }

        return $node;
    }
}
