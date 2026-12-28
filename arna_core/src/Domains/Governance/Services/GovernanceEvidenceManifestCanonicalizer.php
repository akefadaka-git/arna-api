<?php

declare(strict_types=1);

namespace MaaleArna\\Arna\\Core\\Domains\\Governance\\Services;

use InvalidArgumentException;
use stdClass;

/**
 * Deterministic serializer for the restricted arna-evidence-jcs-v1 profile.
 *
 * Object keys are ASCII identifiers, values are UTF-8 strings, integers,
 * booleans, null, objects, or ordered arrays. Floating point values are
 * deliberately excluded. Raw JSON input is parsed here so duplicate keys
 * cannot be silently overwritten by json_decode().
 */
final class GovernanceEvidenceManifestCanonicalizer
{
    private const MAX_SAFE_INTEGER = 9007199254740991;

    private string $input = '';
    private int $offset = 0;
    private int $length = 0;
    private int $depth = 0;

    public function canonicalize(stdClass|array $value): string
    {
        if (!$value instanceof stdClass) {
            throw new InvalidArgumentException('The evidence manifest root must be a JSON object.');
        }

        return $this->encodeValue($value);
    }

    public function canonicalizeJson(string $json): string
    {
        if (preg_match('//u', $json) !== 1) {
            throw new InvalidArgumentException('Manifest JSON must be valid UTF-8.');
        }

        $this->input = $json;
        $this->offset = 0;
        $this->length = strlen($json);
        $this->depth = 0;
        $value = $this->parseValue();
        if (!$value instanceof stdClass) {
            throw new InvalidArgumentException('The evidence manifest root must be a JSON object.');
        }
        $this->skipWhitespace();

        if ($this->offset !== $this->length) {
            throw new InvalidArgumentException('Manifest JSON contains trailing data.');
        }

        return $this->encodeValue($value);
    }

    public function digest(stdClass|array $value): string
    {
        return hash('sha256', $this->canonicalize($value));
    }

    public function digestJson(string $json): string
    {
        return hash('sha256', $this->canonicalizeJson($json));
    }

    private function encodeValue(mixed $value): string
    {
        if ($value === null) {
            return 'null';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_int($value)) {
            $this->assertSafeInteger($value);

            return (string) $value;
        }

        if (is_float($value)) {
            throw new InvalidArgumentException('Manifest floating-point values are prohibited.');
        }

        if (is_string($value)) {
            if (preg_match('//u', $value) !== 1) {
                throw new InvalidArgumentException('Manifest strings must be valid UTF-8.');
            }

            return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        }

        if (is_array($value)) {
            if (!array_is_list($value)) {
                throw new InvalidArgumentException('Manifest objects must be represented as stdClass; PHP associative arrays are ambiguous.');
            }

            return '[' . implode(',', array_map(fn (mixed $item): string => $this->encodeValue($item), $value)) . ']';
        }

        if ($value instanceof stdClass) {
            $properties = get_object_vars($value);
            $keys = array_keys($properties);

            foreach ($keys as $key) {
                if (preg_match('/^[A-Za-z][A-Za-z0-9_]*$/D', $key) !== 1) {
                    throw new InvalidArgumentException('Manifest object keys must be ASCII identifiers.');
                }
            }

            sort($keys, SORT_STRING);
            $members = [];

            foreach ($keys as $key) {
                $encodedKey = json_encode($key, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                $members[] = $encodedKey . ':' . $this->encodeValue($properties[$key]);
            }

            return '{' . implode(',', $members) . '}';
        }

        throw new InvalidArgumentException('Manifest contains an unsupported value type.');
    }

    private function parseValue(): mixed
    {
        if (++$this->depth > 512) {
            $this->depth--;
            throw new InvalidArgumentException('Manifest JSON exceeds the maximum nesting depth.');
        }

        try {
            $this->skipWhitespace();
            $char = $this->input[$this->offset] ?? '';

            if ($char === '{') {
                return $this->parseObject();
            }

            if ($char === '[') {
                return $this->parseArray();
            }

            if ($char === '"') {
                return $this->parseString();
            }

            foreach (['true' => true, 'false' => false, 'null' => null] as $literal => $value) {
                if (substr($this->input, $this->offset, strlen($literal)) === $literal) {
                    $this->offset += strlen($literal);

                    return $value;
                }
            }

            return $this->parseInteger();
        } finally {
            $this->depth--;
        }
    }

    private function parseObject(): stdClass
    {
        $this->offset++;
        $object = new stdClass();
        $seen = [];
        $this->skipWhitespace();

        if (($this->input[$this->offset] ?? '') === '}') {
            $this->offset++;

            return $object;
        }

        while (true) {
            $this->skipWhitespace();
            if (($this->input[$this->offset] ?? '') !== '"') {
                throw new InvalidArgumentException('Manifest object keys must be JSON strings.');
            }

            $key = $this->parseString();
            if (preg_match('/^[A-Za-z][A-Za-z0-9_]*$/D', $key) !== 1) {
                throw new InvalidArgumentException('Manifest object keys must be ASCII identifiers.');
            }
            if (isset($seen[$key])) {
                throw new InvalidArgumentException('Manifest JSON contains a duplicate object key.');
            }
            $seen[$key] = true;

            $this->skipWhitespace();
            $this->expect(':');
            $object->{$key} = $this->parseValue();
            $this->skipWhitespace();

            $separator = $this->input[$this->offset] ?? '';
            if ($separator === '}') {
                $this->offset++;

                return $object;
            }
            $this->expect(',');
        }
    }

    private function parseArray(): array
    {
        $this->offset++;
        $items = [];
        $this->skipWhitespace();

        if (($this->input[$this->offset] ?? '') === ']') {
            $this->offset++;

            return $items;
        }

        while (true) {
            $items[] = $this->parseValue();
            $this->skipWhitespace();

            $separator = $this->input[$this->offset] ?? '';
            if ($separator === ']') {
                $this->offset++;

                return $items;
            }
            $this->expect(',');
        }
    }

    private function parseString(): string
    {
        $start = $this->offset;
        $this->expect('"');
        $escaped = false;

        while ($this->offset < $this->length) {
            $char = $this->input[$this->offset++];
            if ($escaped) {
                $escaped = false;
                continue;
            }
            if ($char === '\\\\') {
                $escaped = true;
                continue;
            }
            if ($char === '"') {
                $token = substr($this->input, $start, $this->offset - $start);
                $value = json_decode($token, true, 512, JSON_THROW_ON_ERROR);
                if (!is_string($value)) {
                    throw new InvalidArgumentException('Invalid JSON string token.');
                }

                return $value;
            }
        }

        throw new InvalidArgumentException('Manifest JSON contains an unterminated string.');
    }

    private function parseInteger(): int
    {
        $remaining = substr($this->input, $this->offset);
        if (preg_match('/^-?(?:0|[1-9][0-9]*)(?:[.eE][+-]?[0-9]+)?/', $remaining, $matches) !== 1) {
            throw new InvalidArgumentException('Manifest JSON contains an invalid value.');
        }

        $token = $matches[0];
        if (strpbrk($token, '.eE') !== false) {
            throw new InvalidArgumentException('Manifest floating-point values are prohibited.');
        }

        $value = json_decode($token, true, 512, JSON_THROW_ON_ERROR);
        if (!is_int($value)) {
            throw new InvalidArgumentException('Manifest integer exceeds the PHP integer range.');
        }
        $this->assertSafeInteger($value);
        $this->offset += strlen($token);

        return $value;
    }

    private function assertSafeInteger(int $value): void
    {
        if ($value > self::MAX_SAFE_INTEGER || $value < -self::MAX_SAFE_INTEGER) {
            throw new InvalidArgumentException('Manifest integers must remain within the interoperable JSON safe-integer range.');
        }
    }

    private function skipWhitespace(): void
    {
        while ($this->offset < $this->length && str_contains(" \n\r\t", $this->input[$this->offset])) {
            $this->offset++;
        }
    }

    private function expect(string $expected): void
    {
        if (($this->input[$this->offset] ?? '') !== $expected) {
            throw new InvalidArgumentException("Manifest JSON expected '{$expected}'.");
        }
        $this->offset++;
    }
}
