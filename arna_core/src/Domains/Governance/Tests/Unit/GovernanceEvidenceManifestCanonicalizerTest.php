<?php

declare(strict_types=1);

namespace MaaleArna\\Arna\\Core\\Domains\\Governance\\Tests\\Unit;

use InvalidArgumentException;
use MaaleArna\\Arna\\Core\\Domains\\Governance\\Services\\GovernanceEvidenceManifestCanonicalizer;
use PHPUnit\\Framework\\TestCase;
use stdClass;

final class GovernanceEvidenceManifestCanonicalizerTest extends TestCase
{
    private GovernanceEvidenceManifestCanonicalizer $canonicalizer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->canonicalizer = new GovernanceEvidenceManifestCanonicalizer();
    }

    public function test_empty_object_matches_the_published_sha256_vector(): void
    {
        self::assertSame('{}', $this->canonicalizer->canonicalize(new stdClass()));
        self::assertSame(
            '44136fa355b3678a1146ad16f7e8649e94fb4fc21fe77e8310c060f61caaff8a',
            $this->canonicalizer->digest(new stdClass()),
        );
    }

    public function test_original_abc_metadata_matches_the_published_vector(): void
    {
        $json = '{"tenant_id":"7","original_sha256":"ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad","original_byte_length":"3","manifest_version":"arna-evidence-jcs-v1","evidence_class":"identity"}';

        self::assertSame(
            '{"evidence_class":"identity","manifest_version":"arna-evidence-jcs-v1","original_byte_length":"3","original_sha256":"ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad","tenant_id":"7"}',
            $this->canonicalizer->canonicalizeJson($json),
        );
        self::assertSame(
            '76be2030ad069c898201ed62e57fa9dbcae976975aee215c203cfa2e58a016cf',
            $this->canonicalizer->digestJson($json),
        );
    }

    public function test_unicode_metadata_matches_vector_without_normalization(): void
    {
        $json = '{"tenant_id":"7","source_date":"2026-12-28","manifest_version":"arna-evidence-jcs-v1","issuer_label":"ማሌ"}';

        self::assertSame(
            '3a260ea98cce72ec58bc23220d638e588dca29ced53f1085188e1aef9583508f',
            $this->canonicalizer->digestJson($json),
        );
    }

    public function test_object_key_order_is_canonical_and_nested_objects_are_sorted(): void
    {
        $first = '{"z":1,"nested":{"y":2,"a":3},"a":0}';
        $second = '{"a":0,"nested":{"a":3,"y":2},"z":1}';

        self::assertSame(
            '{"a":0,"nested":{"a":3,"y":2},"z":1}',
            $this->canonicalizer->canonicalizeJson($first),
        );
        self::assertSame(
            $this->canonicalizer->canonicalizeJson($first),
            $this->canonicalizer->canonicalizeJson($second),
        );
        self::assertSame(
            $this->canonicalizer->digestJson($first),
            $this->canonicalizer->digestJson($second),
        );
    }

    public function test_null_is_distinct_from_an_omitted_property(): void
    {
        self::assertSame('{"optional":null}', $this->canonicalizer->canonicalizeJson('{"optional":null}'));
        self::assertSame('{}', $this->canonicalizer->canonicalizeJson('{}'));
        self::assertNotSame(
            $this->canonicalizer->digestJson('{"optional":null}'),
            $this->canonicalizer->digestJson('{}'),
        );
    }

    public function test_unicode_composed_and_decomposed_values_remain_distinct(): void
    {
        $composed = '{"value":"é"}';
        $decomposed = '{"value":"é"}';

        self::assertNotSame(
            $this->canonicalizer->canonicalizeJson($composed),
            $this->canonicalizer->canonicalizeJson($decomposed),
        );
        self::assertNotSame(
            $this->canonicalizer->digestJson($composed),
            $this->canonicalizer->digestJson($decomposed),
        );
    }

    public function test_quotes_backslashes_and_control_characters_are_escaped_deterministically(): void
    {
        self::assertSame(
            '{"value":"quote: \\" slash: \\\\ line\\nnext"}',
            $this->canonicalizer->canonicalizeJson('{"value":"quote: \\" slash: \\\\ line\\nnext"}'),
        );
    }

    public function test_array_order_is_preserved(): void
    {
        self::assertSame('[3,1,2]', $this->canonicalizer->canonicalizeJson('[3,1,2]'));
        self::assertNotSame(
            $this->canonicalizer->digestJson('[3,1,2]'),
            $this->canonicalizer->digestJson('[1,2,3]'),
        );
    }

    public function test_duplicate_object_keys_are_rejected_before_json_decoding_can_overwrite_them(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->canonicalizer->canonicalizeJson('{"tenant_id":"7","tenant_id":"8"}');
    }

    public function test_invalid_utf8_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->canonicalizer->canonicalizeJson("{\"value\":\"\xB1\"}");
    }

    public function test_floating_point_and_exponent_values_are_rejected(): void
    {
        foreach (['{"ratio":1.0}', '{"ratio":1e2}', '{"ratio":NaN}'] as $json) {
            try {
                $this->canonicalizer->canonicalizeJson($json);
                self::fail('Floating-point and non-JSON numeric values must be rejected.');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    public function test_safe_integer_boundaries_are_accepted_and_values_outside_are_rejected(): void
    {
        self::assertSame('{"max":9007199254740991,"min":-9007199254740991}', $this->canonicalizer->canonicalizeJson('{"max":9007199254740991,"min":-9007199254740991}'));

        foreach (['9007199254740992', '-9007199254740992'] as $value) {
            try {
                $this->canonicalizer->canonicalizeJson('{"value":' . $value . '}');
                self::fail('Integers outside the interoperable safe range must be rejected.');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    public function test_non_ascii_object_keys_and_ambiguous_associative_arrays_are_rejected(): void
    {
        foreach (['{"ማሌ":"value"}', '{"bad-key":"value"}'] as $json) {
            try {
                $this->canonicalizer->canonicalizeJson($json);
                self::fail('Object keys outside the ASCII identifier profile must be rejected.');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }

        $this->expectException(InvalidArgumentException::class);
        $this->canonicalizer->canonicalize(['key' => 'value']);
    }

    public function test_original_file_digest_changes_when_one_byte_changes(): void
    {
        $original = 'abc';
        $changed = 'abd';

        self::assertSame(
            'ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad',
            hash('sha256', $original),
        );
        self::assertNotSame(hash('sha256', $original), hash('sha256', $changed));
    }

    public function test_manifest_root_must_be_a_json_object(): void
    {
        foreach (['[]', 'null', '"scalar"'] as $json) {
            try {
                $this->canonicalizer->canonicalizeJson($json);
                self::fail('The manifest root must be a JSON object.');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    public function test_duplicate_keys_are_detected_after_json_escape_decoding(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->canonicalizer->canonicalizeJson('{"tenant_id":"7","\\u0074enant_id":"8"}');
    }

    public function test_excessive_json_nesting_is_rejected(): void
    {
        $json = str_repeat('[', 513) . '0' . str_repeat(']', 513);

        $this->expectException(InvalidArgumentException::class);
        $this->canonicalizer->canonicalizeJson('{"value":' . $json . '}');
    }

    public function test_trailing_data_and_malformed_json_are_rejected(): void
    {
        foreach (['{} trailing', '{"key":}', '[1,]'] as $json) {
            try {
                $this->canonicalizer->canonicalizeJson($json);
                self::fail('Malformed JSON or trailing data must be rejected.');
            } catch (InvalidArgumentException|\\JsonException) {
                self::assertTrue(true);
            }
        }
    }
}
