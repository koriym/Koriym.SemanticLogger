<?php

declare(strict_types=1);

namespace Koriym\SemanticLogger;

use JsonSerializable;
use PHPUnit\Framework\TestCase;
use stdClass;

use function json_encode;
use function substr_count;

use const JSON_THROW_ON_ERROR;

final class LogJsonTest extends TestCase
{
    public function testNumericKeyContextIsEncodedAsJsonObject(): void
    {
        $logger = new SemanticLogger();
        $openId = $logger->open(new NumericKeyContext());
        $logger->event(new NumericKeyContext());
        $logger->close(new NumericKeyContext(), $openId);

        $json = json_encode($logger->flush(), JSON_THROW_ON_ERROR);

        $context = '"context":{"0":"a","1":"b","nested":{"0":"x"},"deep":{"k":{"v":1}}}';
        $this->assertSame(3, substr_count($json, $context), $json);
    }

    public function testEmptyContextIsEncodedAsJsonObject(): void
    {
        $logger = new SemanticLogger();
        $logger->event(new PrivateOnlyContext());

        $this->assertStringContainsString('"context":{}', json_encode($logger->flush(), JSON_THROW_ON_ERROR));
    }

    public function testSequentialKeyContextIsEncodedAsJsonObject(): void
    {
        $logger = new SemanticLogger();
        $logger->event(new class extends AbstractContext implements JsonSerializable {
            public const TYPE = 'sequential_key_context';
            public const SCHEMA_URL = 'https://example.com/schemas/sequential-key.json';

            public function jsonSerialize(): mixed
            {
                return (object) ['0' => 'a', '1' => 'b'];
            }
        });
        $log = $logger->flush();

        $this->assertStringContainsString('"context":{"0":"a","1":"b"}', json_encode($log, JSON_THROW_ON_ERROR));
        $this->assertSame(['a', 'b'], $log->toArray()['log'][0]['context']);
    }

    public function testAssociativeContextStaysAnArrayInJsonSerialize(): void
    {
        $logger = new SemanticLogger();
        $openId = $logger->open(new FakeContext('save', 1));
        $logger->close(new FakeContext('saved', 2), $openId);

        $log = $logger->flush();
        $interval = $log->toArray()['log'][0];

        $this->assertSame(['message' => 'save', 'value' => 1], $interval['context']);
        $this->assertSame(['message' => 'saved', 'value' => 2], $interval['close']['context'] ?? null);
        $this->assertSame($log->toArray(), $log->jsonSerialize());
    }

    public function testMutatingToArrayResultLeavesTheLogUntouched(): void
    {
        $logger = new SemanticLogger();
        $openId = $logger->open(new NumericKeyContext());
        $logger->event(new NumericKeyContext());
        $logger->close(new NumericKeyContext(), $openId);
        $log = $logger->flush();
        $before = json_encode($log, JSON_THROW_ON_ERROR);
        $expected = $log->toArray();

        $interval = $log->toArray()['log'][0];
        foreach ([$interval['context'], $interval['log'][0]['context'] ?? null, $interval['close']['context'] ?? null] as $context) {
            $this->assertIsArray($context);
            $nested = $context['nested'] ?? null;
            $deep = $context['deep'] ?? null;
            $this->assertInstanceOf(stdClass::class, $nested);
            $this->assertInstanceOf(stdClass::class, $deep);
            $this->assertInstanceOf(stdClass::class, $deep->k);
            $nested->{'0'} = 'mutated';
            $deep->k->v = 999;
        }

        $this->assertEquals($expected, $log->toArray());
        $this->assertSame($before, json_encode($log, JSON_THROW_ON_ERROR));
    }

    public function testIsEmpty(): void
    {
        $logger = new SemanticLogger();
        $this->assertTrue($logger->flush()->isEmpty());

        $logger->event(new FakeContext('note'));
        $this->assertFalse($logger->flush()->isEmpty());
    }

    public function testEmptyBuildsALogWithoutRecords(): void
    {
        $links = [['rel' => 'related', 'href' => 'https://example.com/issue/1']];

        $this->assertTrue(LogJson::empty()->isEmpty());
        $this->assertSame(['$schema' => CoreSchema::LOG_URL, 'log' => []], LogJson::empty()->toArray());
        $this->assertSame(
            ['$schema' => CoreSchema::LOG_URL, 'log' => [], 'links' => $links],
            LogJson::empty($links)->toArray(),
        );
    }
}
