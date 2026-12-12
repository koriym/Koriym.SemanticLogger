<?php

declare(strict_types=1);

namespace Koriym\SemanticLogger;

use InvalidArgumentException;
use Override;
use PHPUnit\Framework\TestCase;
use stdClass;

use function chmod;
use function file_exists;
use function file_put_contents;
use function implode;
use function is_dir;
use function is_readable;
use function json_encode;
use function mkdir;
use function rmdir;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

final class SemanticLogValidatorTest extends TestCase
{
    private const ROOT_SCHEMA = 'https://koriym.github.io/Koriym.SemanticLogger/schemas/semantic-log.json';

    private string $fixtureDirectory = '';
    private string $schemaDirectory = '';
    private string $logFile = '';

    #[Override]
    protected function setUp(): void
    {
        $this->fixtureDirectory = sys_get_temp_dir() . '/semantic-log-validator-' . uniqid('', true);
        $this->schemaDirectory = $this->fixtureDirectory . '/schemas';
        $this->logFile = $this->fixtureDirectory . '/log.json';
        mkdir($this->schemaDirectory, 0777, true);

        file_put_contents(
            $this->schemaDirectory . '/being-final-open.json',
            <<<'JSON'
{
  "type": "object",
  "required": ["from", "final", "input", "inject"],
  "properties": {
    "from": { "type": "string" },
    "final": { "type": "string" },
    "input": {
      "type": "object",
      "additionalProperties": { "type": "string" }
    },
    "inject": {
      "type": "object",
      "additionalProperties": { "type": "string" }
    }
  },
  "additionalProperties": false
}
JSON,
        );
        file_put_contents(
            $this->schemaDirectory . '/being-final-close.json',
            '{"type":"object","required":["status"],"properties":{"status":{"type":"string"}},"additionalProperties":false}',
        );
    }

    #[Override]
    protected function tearDown(): void
    {
        if (is_dir($this->schemaDirectory)) {
            unlink($this->schemaDirectory . '/being-final-open.json');
            unlink($this->schemaDirectory . '/being-final-close.json');
            rmdir($this->schemaDirectory);
        }

        if (is_dir($this->fixtureDirectory)) {
            if (file_exists($this->logFile)) {
                unlink($this->logFile);
            }

            rmdir($this->fixtureDirectory);
        }
    }

    public function testValidateAcceptsEmptyObjectMapsInContext(): void
    {
        file_put_contents(
            $this->logFile,
            <<<'JSON'
{
  "$schema": "https://koriym.github.io/Koriym.SemanticLogger/schemas/semantic-log.json",
  "log": [
    {
      "id": "being_final_open_1",
      "type": "being_final_open",
      "schemaUrl": "https://be-framework.org/schemas/being-final-open.json",
      "context": {
        "from": "App\\Input\\OrderInput",
        "final": "App\\Final\\OrderConfirmed",
        "input": {},
        "inject": {}
      },
      "log": []
    }
  ]
}
JSON,
        );

        $this->assertValid();
    }

    public function testValidateRejectsMissingRootSchemaField(): void
    {
        file_put_contents(
            $this->logFile,
            <<<'JSON'
{
  "log": [
    {
      "id": "being_final_open_1",
      "type": "being_final_open",
      "schemaUrl": "https://be-framework.org/schemas/being-final-open.json",
      "context": {
        "from": "App\\Input\\OrderInput",
        "final": "App\\Final\\OrderConfirmed",
        "input": {},
        "inject": {}
      },
      "log": []
    }
  ]
}
JSON,
        );

        $this->assertViolation('/\$schema/');
    }

    public function testValidateRejectsInvalidOperationIdPattern(): void
    {
        file_put_contents(
            $this->logFile,
            <<<'JSON'
{
  "$schema": "https://koriym.github.io/Koriym.SemanticLogger/schemas/semantic-log.json",
  "log": [
    {
      "id": "bad-id",
      "type": "being_final_open",
      "schemaUrl": "https://be-framework.org/schemas/being-final-open.json",
      "context": {
        "from": "App\\Input\\OrderInput",
        "final": "App\\Final\\OrderConfirmed",
        "input": {},
        "inject": {}
      },
      "log": []
    }
  ]
}
JSON,
        );

        $this->assertViolation('/log\[0\]\.id|regex pattern/');
    }

    public function testValidateRejectsInvalidContextType(): void
    {
        file_put_contents(
            $this->logFile,
            <<<'JSON'
{
  "$schema": "https://koriym.github.io/Koriym.SemanticLogger/schemas/semantic-log.json",
  "log": [
    {
      "id": "being_final_open_1",
      "type": "InvalidType",
      "schemaUrl": "https://be-framework.org/schemas/being-final-open.json",
      "context": {
        "from": "App\\Input\\OrderInput",
        "final": "App\\Final\\OrderConfirmed",
        "input": {},
        "inject": {}
      },
      "log": []
    }
  ]
}
JSON,
        );

        $this->assertViolation('/Invalid context type: InvalidType/');
    }

    public function testValidateRejectsReservedTypePrefix(): void
    {
        file_put_contents(
            $this->logFile,
            <<<'JSON'
{
  "$schema": "https://koriym.github.io/Koriym.SemanticLogger/schemas/semantic-log.json",
  "log": [
    {
      "id": "semantic_logger_fake_1",
      "type": "semantic_logger_fake",
      "schemaUrl": "https://example.com/schemas/fake.json",
      "context": { "message": "user context squatting on the core namespace" }
    }
  ]
}
JSON,
        );

        $this->assertViolation('/Invalid context type: semantic_logger_fake/');
    }

    public function testValidateRejectsInvalidSchemaUrl(): void
    {
        file_put_contents(
            $this->logFile,
            <<<'JSON'
{
  "$schema": "https://koriym.github.io/Koriym.SemanticLogger/schemas/semantic-log.json",
  "log": [
    {
      "id": "being_final_open_1",
      "type": "being_final_open",
      "schemaUrl": "not-a-url",
      "context": {
        "from": "App\\Input\\OrderInput",
        "final": "App\\Final\\OrderConfirmed",
        "input": {},
        "inject": {}
      },
      "log": []
    }
  ]
}
JSON,
        );

        $this->assertViolation('/Invalid context schemaUrl: not-a-url/');
    }

    public function testValidateAcceptsRelativeSchemaUrl(): void
    {
        file_put_contents(
            $this->logFile,
            <<<'JSON'
{
  "$schema": "https://koriym.github.io/Koriym.SemanticLogger/schemas/semantic-log.json",
  "log": [
    {
      "id": "being_final_open_1",
      "type": "being_final_open",
      "schemaUrl": "./schemas/being-final-open.json",
      "context": {
        "from": "App\\Input\\OrderInput",
        "final": "App\\Final\\OrderConfirmed",
        "input": {},
        "inject": {}
      },
      "log": []
    }
  ]
}
JSON,
        );

        $this->assertValid();
    }

    public function testValidateAcceptsCompactFormWithTypesIndex(): void
    {
        file_put_contents(
            $this->logFile,
            <<<'JSON'
{
  "$schema": "https://koriym.github.io/Koriym.SemanticLogger/schemas/semantic-log.json",
  "types": {
    "being_final_open": "https://be-framework.org/schemas/being-final-open.json",
    "being_final_close": "https://be-framework.org/schemas/being-final-close.json"
  },
  "log": [
    {
      "id": "being_final_open_1",
      "type": "being_final_open",
      "context": {
        "from": "App\\Input\\OrderInput",
        "final": "App\\Final\\OrderConfirmed",
        "input": {},
        "inject": {}
      },
      "close": {
        "id": "being_final_close_2",
        "type": "being_final_close",
        "context": { "status": "done" }
      }
    }
  ]
}
JSON,
        );

        $this->assertValid();
    }

    public function testValidateAcceptsCoreDiagnosticInCompactForm(): void
    {
        file_put_contents(
            $this->logFile,
            <<<'JSON'
{
  "$schema": "https://koriym.github.io/Koriym.SemanticLogger/schemas/semantic-log.json",
  "types": {
    "semantic_logger_error": "https://koriym.github.io/Koriym.SemanticLogger/schemas/semantic-logger-error.json"
  },
  "log": [
    {
      "id": "semantic_logger_error_1",
      "type": "semantic_logger_error",
      "context": {
        "code": "close_without_open",
        "message": "Cannot close operation: no open operations",
        "relatedId": "missing_1"
      }
    }
  ]
}
JSON,
        );

        $this->assertValid();
    }

    public function testValidateRejectsSchemaUrlDisagreeingWithTypesIndex(): void
    {
        file_put_contents(
            $this->logFile,
            <<<'JSON'
{
  "$schema": "https://koriym.github.io/Koriym.SemanticLogger/schemas/semantic-log.json",
  "types": {
    "being_final_open": "https://be-framework.org/schemas/being-final-open.json"
  },
  "log": [
    {
      "id": "being_final_open_1",
      "type": "being_final_open",
      "schemaUrl": "https://example.com/schemas/different.json",
      "context": {
        "from": "App\\Input\\OrderInput",
        "final": "App\\Final\\OrderConfirmed",
        "input": {},
        "inject": {}
      }
    }
  ]
}
JSON,
        );

        $this->assertViolation('/point log\[0\]: schemaUrl .+ disagrees with types\[.being_final_open.\]/');
    }

    public function testValidateRejectsMissingSchemaResolution(): void
    {
        file_put_contents(
            $this->logFile,
            <<<'JSON'
{
  "$schema": "https://koriym.github.io/Koriym.SemanticLogger/schemas/semantic-log.json",
  "log": [
    {
      "id": "being_final_open_1",
      "type": "being_final_open",
      "context": {
        "from": "App\\Input\\OrderInput",
        "final": "App\\Final\\OrderConfirmed",
        "input": {},
        "inject": {}
      }
    }
  ]
}
JSON,
        );

        $this->assertViolation('/point log\[0\]: no schema for type being_final_open/');
    }

    public function testValidateRejectsTypeResolvingToMultipleSchemaUrls(): void
    {
        $first = $this->openEntry(['id' => 'being_final_open_1']);
        unset($first['log']);
        $second = $this->openEntry(['id' => 'being_final_open_2', 'schemaUrl' => 'https://example.com/schemas/being-final-open-v2.json']);
        unset($second['log']);
        $this->writeLog(['log' => [$first, $second]]);

        $this->assertViolation('/point log\[1\]: type .being_final_open. already resolves to/');
    }

    public function testValidateRejectsDuplicateId(): void
    {
        $this->writeLog(['log' => [$this->openEntry(['close' => $this->closeEntry(['id' => 'being_final_open_1'])])]]);

        $this->assertViolation('/close log\[0\]\.close: duplicate id .being_final_open_1./');
    }

    public function testValidateRejectsDoubleCloseViaOrphan(): void
    {
        $this->writeLog([
            'log' => [
                $this->openEntry(['close' => $this->closeEntry()]),
                $this->closeEntry(['id' => 'being_final_close_3', 'openId' => 'being_final_open_1']),
            ],
        ]);

        $this->assertViolation('/orphan close log\[1\]: openId .being_final_open_1. names a record in this document: double close/');
    }

    public function testOrphanCannotReferToALaterNestedRecord(): void
    {
        $this->writeLog([
            'log' => [
                $this->closeEntry(['openId' => 'being_final_open_2']),
                $this->openEntry(['log' => [$this->openEntry(['id' => 'being_final_open_2'])]]),
            ],
        ]);

        $this->assertViolation('/orphan close log\[0\]: openId .being_final_open_2. names a record in this document: double close/');
    }

    public function testIdsAndDiagnosticsAreLocalToOneDocument(): void
    {
        $validator = new SemanticLogValidator();
        $this->writeLog([
            'log' => [
                $this->openEntry([
                    'log' => [
                        [
                            'id' => 'semantic_logger_error_1',
                            'type' => 'semantic_logger_error',
                            'schemaUrl' => 'https://koriym.github.io/Koriym.SemanticLogger/schemas/semantic-logger-error.json',
                            'context' => ['code' => 'close_without_open', 'message' => 'Close called without a matching open.', 'relatedId' => 'missing_open_1'],
                        ],
                        $this->closeEntry(['id' => 'being_final_open_1']),
                    ],
                ]),
            ],
        ]);
        $first = $validator->validate($this->logFile, $this->schemaDirectory);
        $this->assertMatchesRegularExpression('/duplicate id .being_final_open_1./', implode("\n", $first->violations));
        $this->assertNotEmpty($first->diagnostics);
        $this->assertNotEmpty($first->warnings);

        $this->writeLog(['log' => [$this->openEntry(['close' => $this->closeEntry()])]]);
        $second = $validator->validate($this->logFile, $this->schemaDirectory);
        $this->assertSame([], $second->violations);
        $this->assertSame([], $second->diagnostics);
        $this->assertSame([], $second->warnings);
    }

    public function testValidateWarnsOnInterruptedIntervalWithoutFailing(): void
    {
        $this->writeLog(['log' => [$this->openEntry()]]);

        $result = $this->assertValid();

        $this->assertMatchesRegularExpression('/interval log\[0\]: unclosed/', implode("\n", $result->warnings));
    }

    public function testValidateRejectsKindField(): void
    {
        $record = $this->openEntry();
        $record['kind'] = 'open';
        $this->writeLog(['log' => [$record]]);

        $this->assertViolation('/root:/');
    }

    public function testValidateRejectsNestedOpenId(): void
    {
        $child = $this->openEntry(['id' => 'being_final_open_2']);
        $child['openId'] = 'bogus_1';
        $outer = $this->openEntry(['log' => [$child]]);
        $this->writeLog(['log' => [$outer]]);

        $this->assertViolation('/root:/');
    }

    public function testValidateRejectsOrphanWithLog(): void
    {
        $orphan = $this->closeEntry(['openId' => 'missing_1']);
        $orphan['log'] = [];
        $this->writeLog(['log' => [$orphan]]);

        $this->assertViolation('/root:/');
    }

    public function testValidateRejectsOrphanWithClose(): void
    {
        $orphan = $this->closeEntry(['openId' => 'missing_1']);
        $orphan['close'] = $this->closeEntry(['id' => 'being_final_close_3']);
        $this->writeLog(['log' => [$orphan]]);

        $this->assertViolation('/root:/');
    }

    public function testValidateListsDiagnosticsWithoutFailing(): void
    {
        $this->writeLogWithDiagnosticEvent();

        $result = $this->assertValid();

        $this->assertCount(1, $result->diagnostics);
        $this->assertTrue($result->isValid());
    }

    public function testTruncationMarkerIsAWarningEvenWhenFailingOnDiagnostics(): void
    {
        file_put_contents(
            $this->logFile,
            <<<'JSON'
{
  "$schema": "https://koriym.github.io/Koriym.SemanticLogger/schemas/semantic-log.json",
  "log": [
    {
      "id": "semantic_logger_truncated_1",
      "type": "semantic_logger_truncated",
      "schemaUrl": "https://koriym.github.io/Koriym.SemanticLogger/schemas/semantic-logger-truncated.json",
      "context": { "limit": 1000, "dropped": 12, "firstDroppedType": "media_query" }
    }
  ]
}
JSON,
        );

        $result = $this->assertValid();

        $this->assertMatchesRegularExpression('/point log\[0\]: log truncated \(12 records not recorded after the 1000-record limit\)/', implode("\n", $result->warnings));
        $this->assertSame([], $result->diagnostics);
    }

    public function testValidateRejectsMalformedTruncationMarker(): void
    {
        file_put_contents(
            $this->logFile,
            <<<'JSON'
{
  "$schema": "https://koriym.github.io/Koriym.SemanticLogger/schemas/semantic-log.json",
  "log": [
    {
      "id": "semantic_logger_truncated_1",
      "type": "semantic_logger_truncated",
      "schemaUrl": "https://koriym.github.io/Koriym.SemanticLogger/schemas/semantic-logger-truncated.json",
      "context": { "limit": 0, "dropped": 12 }
    }
  ]
}
JSON,
        );

        $this->assertViolation('/firstDroppedType/');
    }

    public function testValidateRejectsInvalidCoreDiagnosticContext(): void
    {
        file_put_contents(
            $this->logFile,
            <<<'JSON'
{
  "$schema": "https://koriym.github.io/Koriym.SemanticLogger/schemas/semantic-log.json",
  "log": [
    {
      "id": "semantic_logger_error_1",
      "type": "semantic_logger_error",
      "schemaUrl": "https://koriym.github.io/Koriym.SemanticLogger/schemas/semantic-logger-error.json",
      "context": {
        "code": "bogus_kind",
        "message": "Not a real diagnostic code."
      }
    }
  ]
}
JSON,
        );

        $this->assertViolation('/semantic_logger_error/');
    }

    public function testValidateListsInvalidContextPlaceholder(): void
    {
        file_put_contents(
            $this->logFile,
            <<<'JSON'
{
  "$schema": "https://koriym.github.io/Koriym.SemanticLogger/schemas/semantic-log.json",
  "log": [
    {
      "id": "semantic_logger_invalid_context_1",
      "type": "semantic_logger_invalid_context",
      "schemaUrl": "https://koriym.github.io/Koriym.SemanticLogger/schemas/semantic-logger-invalid-context.json",
      "context": {
        "operation": "event",
        "errors": [
          {
            "code": "context_serialization_failed",
            "message": "Context serialization failed."
          }
        ],
        "originalType": "broken_context",
        "originalSchemaUrl": "https://example.com/schemas/broken.json"
      }
    }
  ]
}
JSON,
        );

        $result = $this->assertValid();

        $this->assertMatchesRegularExpression('/semantic_logger_invalid_context \(context_serialization_failed\)/', implode("\n", $result->diagnostics));
    }

    public function testValidateRejectsCoreDiagnosticWithCrossTypeSchemaUrl(): void
    {
        file_put_contents(
            $this->logFile,
            <<<'JSON'
{
  "$schema": "https://koriym.github.io/Koriym.SemanticLogger/schemas/semantic-log.json",
  "log": [
    {
      "id": "semantic_logger_error_1",
      "type": "semantic_logger_error",
      "schemaUrl": "https://koriym.github.io/Koriym.SemanticLogger/schemas/semantic-logger-invalid-context.json",
      "context": {
        "code": "close_without_open",
        "message": "Close called without a matching open.",
        "relatedId": "missing_open_1"
      }
    }
  ]
}
JSON,
        );

        $this->assertViolation('/canonical schema URL/');
    }

    public function testValidateRejectsCoreDiagnosticWithNoncanonicalSchemaUrl(): void
    {
        file_put_contents(
            $this->logFile,
            <<<'JSON'
{
  "$schema": "https://koriym.github.io/Koriym.SemanticLogger/schemas/semantic-log.json",
  "log": [
    {
      "id": "semantic_logger_error_1",
      "type": "semantic_logger_error",
      "schemaUrl": "https://example.com/schemas/semantic-logger-error.json",
      "context": {
        "code": "close_without_open",
        "message": "Close called without a matching open.",
        "relatedId": "missing_open_1"
      }
    }
  ]
}
JSON,
        );

        $this->assertViolation('/canonical schema URL/');
    }

    public function testValidateRejectsCoreDiagnosticWhoseSchemaUrlDisagreesWithTypes(): void
    {
        file_put_contents(
            $this->logFile,
            <<<'JSON'
{
  "$schema": "https://koriym.github.io/Koriym.SemanticLogger/schemas/semantic-log.json",
  "types": { "semantic_logger_error": "https://example.com/schemas/semantic-logger-error.json" },
  "log": [
    {
      "id": "semantic_logger_error_1",
      "type": "semantic_logger_error",
      "schemaUrl": "https://koriym.github.io/Koriym.SemanticLogger/schemas/semantic-logger-error.json",
      "context": {
        "code": "close_without_open",
        "message": "Close called without a matching open.",
        "relatedId": "missing_open_1"
      }
    }
  ]
}
JSON,
        );

        $this->assertViolation('/disagrees with types\[.semantic_logger_error.\]/');
    }

    public function testValidateAcceptsNestedChildrenAndClose(): void
    {
        $child = $this->openEntry(['id' => 'being_final_open_2', 'close' => $this->closeEntry(['id' => 'being_final_close_3'])]);
        $this->writeLog(['log' => [$this->openEntry(['log' => [$child], 'close' => $this->closeEntry()])]]);

        $this->assertValid();
    }

    public function testValidateRejectsInvalidNestedChildContext(): void
    {
        $event = $this->openEntry(['id' => 'being_final_open_2', 'context' => ['from' => 'A']]);
        unset($event['log']);
        $this->writeLog(['log' => [$this->openEntry(['log' => [$event]])]]);

        $this->assertViolation('/point log\[0\]\.log\[0\]\.context \(being_final_open\)/');
    }

    public function testValidateRejectsInvalidNestedCloseContext(): void
    {
        $this->writeLog(['log' => [$this->openEntry(['close' => $this->closeEntry(['context' => ['status' => 1]])])]]);

        $this->assertViolation('/close log\[0\]\.close\.context \(being_final_close\)/');
    }

    public function testValidateAcceptsOrphanClose(): void
    {
        $this->writeLog(['log' => [$this->closeEntry(['openId' => 'missing_open_1'])]]);

        $this->assertValid();
    }

    public function testValidateRejectsInvalidOrphanCloseContext(): void
    {
        $this->writeLog(['log' => [$this->closeEntry(['openId' => 'missing_open_1', 'context' => ['status' => 1]])]]);

        $this->assertViolation('/orphan close log\[0\]\.context \(being_final_close\)/');
    }

    public function testValidateRejectsMissingContextSchema(): void
    {
        $this->writeLog(['log' => [$this->openEntry(['schemaUrl' => 'https://example.com/schemas/unknown.json'])]]);

        $this->assertViolation('/interval log\[0\]: schema file not found: https:\/\/example\.com\/schemas\/unknown\.json/');
    }

    /** @dataProvider provideNonObjectSchemas */
    public function testValidateRejectsNonObjectContextSchema(string $schemaJson): void
    {
        file_put_contents($this->schemaDirectory . '/being-final-open.json', $schemaJson);
        $this->writeLog(['log' => [$this->openEntry()]]);

        $this->assertViolation('/interval log\[0\]: invalid schema JSON/');
    }

    /** @return array<string, array{string}> */
    public static function provideNonObjectSchemas(): array
    {
        return [
            'list' => ['[]'],
            'scalar' => ['1'],
            'malformed' => ['{'],
        ];
    }

    public function testValidateIsSilent(): void
    {
        $this->writeLog(['log' => [$this->openEntry(['schemaUrl' => 'https://example.com/schemas/unknown.json'])]]);
        $this->expectOutputString('');

        (new SemanticLogValidator())->validate($this->logFile, $this->schemaDirectory);
    }

    public function testValidateRejectsMissingLog(): void
    {
        $this->writeLog([]);

        $this->assertViolation('/log/');
    }

    public function testValidateThrowsWhenLogFileIsMissing(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Log file not found');

        (new SemanticLogValidator())->validate($this->fixtureDirectory . '/missing.json', $this->schemaDirectory);
    }

    public function testValidateThrowsWhenSchemaDirectoryIsMissing(): void
    {
        $this->writeLog(['log' => []]);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Schema directory not found');

        (new SemanticLogValidator())->validate($this->logFile, $this->fixtureDirectory . '/missing');
    }

    public function testValidateThrowsWhenLogFileIsUnreadable(): void
    {
        $this->writeLog(['log' => []]);
        chmod($this->logFile, 0);
        if (is_readable($this->logFile)) {
            $this->markTestSkipped('File permissions are not enforced for this user.');
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot read log file');

        @(new SemanticLogValidator())->validate($this->logFile, $this->schemaDirectory);
    }

    /** @dataProvider provideNonObjectLogs */
    public function testValidateThrowsWhenLogIsNotAJsonObject(string $json, string $message): void
    {
        file_put_contents($this->logFile, $json);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        (new SemanticLogValidator())->validate($this->logFile, $this->schemaDirectory);
    }

    /** @return array<string, array{string, string}> */
    public static function provideNonObjectLogs(): array
    {
        return [
            'malformed' => ['{', 'Invalid JSON in log file'],
            'list' => ['[]', 'Log data must be an object'],
            'scalar' => ['1', 'Log data must be an object'],
        ];
    }

    public function testValidateRejectsNonObjectRecords(): void
    {
        $this->writeLog(['log' => ['broken', $this->openEntry(['log' => ['broken']])]]);

        $this->assertViolation('/root: .* at \'log\[0\]\'/');
        $this->assertViolation('/root: .* at \'log\[1\]\.log\[0\]\'/');
    }

    public function testValidateRejectsNonStringId(): void
    {
        $this->writeLog(['log' => [$this->openEntry(['id' => 1])]]);

        $this->assertViolation('/root: .* at \'log\[0\]\.id\'/');
    }

    public function testValidateRejectsRecordWithoutType(): void
    {
        $entry = $this->openEntry();
        unset($entry['type']);
        $this->writeLog(['log' => [$entry]]);

        $this->assertViolation('/root: .*type/');
    }

    public function testValidateRejectsNonStringType(): void
    {
        $this->writeLog(['log' => [$this->openEntry(['type' => 1])]]);

        $this->assertViolation('/log\[0\].*type/');
    }

    public function testValidateRejectsEmptySchemaUrl(): void
    {
        $this->writeLog(['log' => [$this->openEntry(['schemaUrl' => ''])]]);

        $this->assertViolation('/\\[log\\[0\\]\\] Invalid context schemaUrl:  \\(must be/');
    }

    public function testValidateRejectsNonObjectContext(): void
    {
        $this->writeLog(['log' => [$this->openEntry(['context' => 'broken'])]]);

        $this->assertViolation('/interval log\[0\]: invalid context structure/');
    }

    public function testValidateRejectsCoreDiagnosticWithNonObjectContext(): void
    {
        $this->writeLog([
            'log' => [
                [
                    'id' => 'semantic_logger_error_1',
                    'type' => 'semantic_logger_error',
                    'schemaUrl' => 'https://koriym.github.io/Koriym.SemanticLogger/schemas/semantic-logger-error.json',
                    'context' => 'broken',
                ],
            ],
        ]);

        $this->assertViolation('/point log\[0\]: invalid context structure/');
    }

    public function testTruncationWarningMarksUnreadableCountsAsUnknown(): void
    {
        $this->writeLog([
            'log' => [
                [
                    'id' => 'semantic_logger_truncated_1',
                    'type' => 'semantic_logger_truncated',
                    'schemaUrl' => 'https://koriym.github.io/Koriym.SemanticLogger/schemas/semantic-logger-truncated.json',
                    'context' => ['limit' => 'many'],
                ],
            ],
        ]);

        $result = (new SemanticLogValidator())->validate($this->logFile, $this->schemaDirectory);

        $this->assertSame(['point log[0]: log truncated (? records not recorded after the ?-record limit)'], $result->warnings);
    }

    private function assertValid(): ValidationResult
    {
        $result = (new SemanticLogValidator())->validate($this->logFile, $this->schemaDirectory);

        $this->assertSame([], $result->violations);

        return $result;
    }

    private function assertViolation(string $pattern): void
    {
        $result = (new SemanticLogValidator())->validate($this->logFile, $this->schemaDirectory);

        $this->assertFalse($result->isValid());
        $this->assertMatchesRegularExpression($pattern, implode("\n", $result->violations));
    }

    private function writeLogWithDiagnosticEvent(): void
    {
        file_put_contents(
            $this->logFile,
            <<<'JSON'
{
  "$schema": "https://koriym.github.io/Koriym.SemanticLogger/schemas/semantic-log.json",
  "log": [
    {
      "id": "being_final_open_1",
      "type": "being_final_open",
      "schemaUrl": "https://be-framework.org/schemas/being-final-open.json",
      "context": {
        "from": "App\\Input\\OrderInput",
        "final": "App\\Final\\OrderConfirmed",
        "input": {},
        "inject": {}
      },
      "log": [
        {
          "id": "semantic_logger_error_1",
          "type": "semantic_logger_error",
          "schemaUrl": "https://koriym.github.io/Koriym.SemanticLogger/schemas/semantic-logger-error.json",
          "context": {
            "code": "close_without_open",
            "message": "Close called without a matching open.",
            "relatedId": "missing_open_1"
          }
        }
      ]
    }
  ]
}
JSON,
        );
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private function openEntry(array $overrides = []): array
    {
        $entry = $overrides + [
            'id' => 'being_final_open_1',
            'type' => 'being_final_open',
            'schemaUrl' => 'https://be-framework.org/schemas/being-final-open.json',
            'context' => ['from' => 'A', 'final' => 'B', 'input' => new stdClass(), 'inject' => new stdClass()],
            'log' => [],
        ];

        // Writer rule: a closed interval with no children omits `log`. If the
        // caller supplied `close` without its own `log`, drop the default
        // empty array so the fixture matches real writer output.
        if (isset($overrides['close']) && ! isset($overrides['log'])) {
            unset($entry['log']);
        }

        return $entry;
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private function closeEntry(array $overrides = []): array
    {
        return $overrides + [
            'id' => 'being_final_close_2',
            'type' => 'being_final_close',
            'schemaUrl' => 'https://be-framework.org/schemas/being-final-close.json',
            'context' => ['status' => 'done'],
        ];
    }

    /** @param array<string, mixed> $log */
    private function writeLog(array $log): void
    {
        file_put_contents($this->logFile, json_encode(['$schema' => self::ROOT_SCHEMA] + $log));
    }
}
