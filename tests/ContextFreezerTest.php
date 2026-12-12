<?php

declare(strict_types=1);

namespace Koriym\SemanticLogger;

use JsonSerializable;
use PHPUnit\Framework\TestCase;

final class ContextFreezerTest extends TestCase
{
    public function testFreezePreservesObjectResultFromJsonSerialize(): void
    {
        // JsonSerializable::jsonSerialize() may return an object (stdClass).
        // The recorded context must be the serialized form, not a cast of the
        // context object itself (which would expose the $fallback distractor).
        $frozen = (new ContextFreezer())->freeze(new ObjectSerializingContext(), 'open');

        $this->assertNull($frozen['diagnostic']);
        $this->assertSame(['serialized' => 'value'], $frozen['context']);
    }

    public function testFreezePreservesNumericObjectProperties(): void
    {
        $context = new class extends AbstractContext implements JsonSerializable {
            public function jsonSerialize(): object
            {
                return (object) ['0' => 'first', '001' => 'code', '-1' => 'last'];
            }
        };

        $this->assertSame([0 => 'first', '001' => 'code', -1 => 'last'], (new ContextFreezer())->freezeData($context));
    }

    public function testFreezePreservesDtoResultFromJsonSerialize(): void
    {
        // The same guarantee holds when jsonSerialize() returns a DTO (any
        // object), not only stdClass: the serialized form is recorded, never
        // the context's own properties.
        $frozen = (new ContextFreezer())->freeze(new DtoSerializingContext(), 'event');

        $this->assertNull($frozen['diagnostic']);
        $this->assertSame(['serialized' => 'value'], $frozen['context']);
    }

    public function testFreezeIgnoresNonPublicContextProperties(): void
    {
        $frozen = (new ContextFreezer())->freeze(
            new MixedVisibilityContext('alice', 'token', 'secret'),
            'event',
        );

        $this->assertNull($frozen['diagnostic']);
        $this->assertSame(['name' => 'alice'], $frozen['context']);
    }

    public function testFreezePreservesWholeNumberFloat(): void
    {
        // json_encode() drops the fraction from a whole-number float unless
        // JSON_PRESERVE_ZERO_FRACTION is set, so a freeze without it silently
        // turns 0.0 / 2250.0 into int.
        $zero = (new ContextFreezer())->freeze(new FloatContext(0.0), 'close');
        $whole = (new ContextFreezer())->freeze(new FloatContext(2250.0), 'close');

        $this->assertIsFloat($zero['context']['durationMs']);
        $this->assertSame(0.0, $zero['context']['durationMs']);
        $this->assertIsFloat($whole['context']['durationMs']);
        $this->assertSame(2250.0, $whole['context']['durationMs']);
    }

    public function testListFromJsonSerializeFallsBackToPublicProperties(): void
    {
        $context = new class extends AbstractContext implements JsonSerializable {
            public const TYPE = 'list_serializing_context';
            public const SCHEMA_URL = 'https://example.com/schemas/list-serializing.json';

            public string $name = 'alice';

            /** @return list<string> */
            public function jsonSerialize(): array
            {
                return ['a', 'b'];
            }
        };

        $this->assertSame(['name' => 'alice'], (new ContextFreezer())->freezeData($context));
    }

    public function testObjectEncodingToAScalarFreezesToAnEmptyContext(): void
    {
        $context = new class extends AbstractContext implements JsonSerializable {
            public const TYPE = 'scalar_object_context';
            public const SCHEMA_URL = 'https://example.com/schemas/scalar-object.json';

            public function jsonSerialize(): JsonSerializable
            {
                return new class implements JsonSerializable {
                    public function jsonSerialize(): int
                    {
                        return 1;
                    }
                };
            }
        };

        $this->assertSame([], (new ContextFreezer())->freezeData($context));
    }
}
