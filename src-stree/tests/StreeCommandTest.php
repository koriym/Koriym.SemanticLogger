<?php

declare(strict_types=1);

namespace Koriym\SemanticLogger\Stree;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function array_map;
use function chmod;
use function dirname;
use function escapeshellarg;
use function exec;
use function file_exists;
use function file_put_contents;
use function fopen;
use function fwrite;
use function implode;
use function json_encode;
use function ob_get_clean;
use function ob_start;
use function rewind;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;
use const PHP_OS_FAMILY;

final class StreeCommandTest extends TestCase
{
    private string $tempFile = '';

    protected function tearDown(): void
    {
        if ($this->tempFile !== '' && file_exists($this->tempFile)) {
            unlink($this->tempFile);
        }
    }

    /**
     * @param array<string, mixed> $context
     *
     * @return array<string, mixed>
     */
    private static function simpleOpen(array $context): array
    {
        return [
            'id' => 'test_1',
            'type' => 'test',
            'schemaUrl' => 'test.json',
            'context' => $context,
            'log' => [],
            'close' => ['id' => 'close_1', 'type' => 'close', 'schemaUrl' => 'test.json', 'context' => []],
        ];
    }

    public function testShowHelp(): void
    {
        $command = new StreeCommand();
        $exitCode = $command->__invoke(['stree', '--help']);

        $this->assertSame(0, $exitCode);
    }

    public function testMissingFile(): void
    {
        $command = new StreeCommand();
        $exitCode = $command->__invoke(['stree']);

        $this->assertSame(1, $exitCode);
    }

    public function testNonExistentFile(): void
    {
        $command = new StreeCommand();
        $exitCode = $command->__invoke(['stree', 'nonexistent.json']);

        $this->assertSame(1, $exitCode);
    }

    public function testInvalidJson(): void
    {
        $this->tempFile = tempnam(sys_get_temp_dir(), 'stree_test_');
        file_put_contents($this->tempFile, 'invalid json');

        $command = new StreeCommand();
        $exitCode = $command->__invoke(['stree', $this->tempFile]);

        $this->assertSame(1, $exitCode);
    }

    public function testBasicRendering(): void
    {
        $logData = [
            'log' => [
                [
                    'id' => 'test_1',
                    'type' => 'test_operation',
                    'schemaUrl' => 'test.json',
                    'context' => ['executionTime' => 0.005],
                    'log' => [],
                    'close' => [
                        'id' => 'test_close_1',
                        'type' => 'test_close',
                        'schemaUrl' => 'test.json',
                        'context' => [],
                    ],
                ],
            ],
        ];

        $this->tempFile = tempnam(sys_get_temp_dir(), 'stree_test_');
        file_put_contents($this->tempFile, json_encode($logData, JSON_THROW_ON_ERROR));

        $command = new StreeCommand();

        ob_start();
        $exitCode = $command->__invoke(['stree', $this->tempFile]);
        $output = ob_get_clean() ?: '';

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('test_operation', $output);
        $this->assertStringContainsString('[5.0ms]', $output);
    }

    public function testFullOption(): void
    {
        $logData = [
            'log' => [
                [
                    'id' => 'parent_1',
                    'type' => 'parent',
                    'schemaUrl' => 'test.json',
                    'context' => ['name' => 'root'],
                    'log' => [
                        [
                            'id' => 'child_1',
                            'type' => 'child',
                            'schemaUrl' => 'test.json',
                            'context' => ['name' => 'nested'],
                            'log' => [
                                [
                                    'id' => 'grandchild_1',
                                    'type' => 'grandchild',
                                    'schemaUrl' => 'test.json',
                                    'context' => ['name' => 'deep'],
                                    'log' => [],
                                ],
                            ],
                        ],
                    ],
                    'close' => [
                        'id' => 'close_1',
                        'type' => 'close',
                        'schemaUrl' => 'test.json',
                        'context' => [],
                    ],
                ],
            ],
        ];

        $this->tempFile = tempnam(sys_get_temp_dir(), 'stree_test_');
        file_put_contents($this->tempFile, json_encode($logData, JSON_THROW_ON_ERROR));

        $command = new StreeCommand();

        ob_start();
        $exitCode = $command->__invoke(['stree', '--full', $this->tempFile]);
        $output = ob_get_clean() ?: '';

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('parent', $output);
        $this->assertStringContainsString('child', $output);
        $this->assertStringContainsString('grandchild', $output);
    }

    public function testThresholdOption(): void
    {
        $logData = [
            'log' => [
                [
                    'id' => 'fast_1',
                    'type' => 'fast_operation',
                    'schemaUrl' => 'test.json',
                    'context' => ['executionTime' => 0.001], // 1ms
                    'log' => [
                        [
                            'id' => 'slow_1',
                            'type' => 'slow_operation',
                            'schemaUrl' => 'test.json',
                            'context' => ['executionTime' => 0.020], // 20ms
                            'log' => [],
                        ],
                    ],
                    'close' => [
                        'id' => 'close_1',
                        'type' => 'close',
                        'schemaUrl' => 'test.json',
                        'context' => [],
                    ],
                ],
            ],
        ];

        $this->tempFile = tempnam(sys_get_temp_dir(), 'stree_test_');
        file_put_contents($this->tempFile, json_encode($logData, JSON_THROW_ON_ERROR));

        $command = new StreeCommand();

        ob_start();
        $exitCode = $command->__invoke(['stree', '--threshold=10ms', '--full', $this->tempFile]);
        $output = ob_get_clean() ?: '';

        $this->assertSame(0, $exitCode);
        $this->assertSame("fast_operation [1.0ms]\n├── slow_operation [20.0ms] : unclosed\n└── close close\n", $output);
    }

    public function testJsonPassthroughKeepsEmptyObjectsAndArrays(): void
    {
        $this->tempFile = tempnam(sys_get_temp_dir(), 'stree_test_');
        file_put_contents($this->tempFile, '{"log":[{"id":"a_1","type":"a","schemaUrl":"https://example.com/a.json","context":{},"log":[]}]}');

        $command = new StreeCommand();

        ob_start();
        $exitCode = $command->__invoke(['stree', '--json', $this->tempFile]);
        $output = ob_get_clean() ?: '';

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('"context": {}', $output);
        $this->assertStringContainsString('"log": []', $output);
    }

    /** @return array<string, array{string}> */
    public static function nonObjectRoots(): array
    {
        return [
            'list of objects' => ['[{"log":[]}]'],
            'empty list' => ['[]'],
            'number' => ['123'],
        ];
    }

    #[DataProvider('nonObjectRoots')]
    public function testTopLevelThatIsNotAnObjectIsAnError(string $json): void
    {
        $this->tempFile = tempnam(sys_get_temp_dir(), 'stree_test_');
        file_put_contents($this->tempFile, $json);

        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/bin/stree') . ' ' . escapeshellarg($this->tempFile) . ' 2>&1', $output, $exitCode);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('expected a JSON object', implode("\n", $output));
    }

    public function testOptionConflictsAndANonObjectRootFailInProcess(): void
    {
        $this->tempFile = tempnam(sys_get_temp_dir(), 'stree_test_');
        file_put_contents($this->tempFile, '[]');
        $command = new StreeCommand();

        $this->assertSame(1, $command(['stree', '--snapshot', '--threshold=1ms', $this->tempFile]));
        $this->assertSame(1, $command(['stree', '--snapshot', '--json', $this->tempFile]));
        $this->assertSame(1, $command(['stree', $this->tempFile]));
    }

    public function testAnObjectWithANumericPropertyNameIsStillALog(): void
    {
        $this->tempFile = tempnam(sys_get_temp_dir(), 'stree_test_');
        file_put_contents($this->tempFile, '{"0":"extra","log":[{"id":"a_1","type":"numeric_key_event","schemaUrl":"https://example.com/a.json","context":{}}]}');

        $command = new StreeCommand();

        ob_start();
        $exitCode = $command->__invoke(['stree', $this->tempFile]);
        $output = ob_get_clean() ?: '';

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('numeric_key_event', $output);
    }

    public function testShortOptions(): void
    {
        $logData = [
            'log' => [self::simpleOpen([])],
        ];

        $this->tempFile = tempnam(sys_get_temp_dir(), 'stree_test_');
        file_put_contents($this->tempFile, json_encode($logData));

        $command = new StreeCommand();

        // Test -h (help)
        $exitCode = $command->__invoke(['stree', '-h']);
        $this->assertSame(0, $exitCode);

        // Test -f (full)
        ob_start();
        $exitCode = $command->__invoke(['stree', '-f', $this->tempFile]);
        ob_get_clean();
        $this->assertSame(0, $exitCode);

        // Test -t (threshold)
        ob_start();
        $exitCode = $command->__invoke(['stree', '-t', '10ms', $this->tempFile]);
        ob_get_clean();
        $this->assertSame(0, $exitCode);

        // Test -l (lines)
        ob_start();
        $exitCode = $command->__invoke(['stree', '-l', '10', $this->tempFile]);
        ob_get_clean();
        $this->assertSame(0, $exitCode);

        // Test -V (values)
        ob_start();
        $exitCode = $command->__invoke(['stree', '-V', $this->tempFile]);
        ob_get_clean();
        $this->assertSame(0, $exitCode);
    }

    public function testValuesFlagAccepted(): void
    {
        $logData = [
            'log' => [self::simpleOpen([])],
        ];

        $this->tempFile = tempnam(sys_get_temp_dir(), 'stree_test_');
        file_put_contents($this->tempFile, json_encode($logData, JSON_THROW_ON_ERROR));

        $command = new StreeCommand();

        ob_start();
        $exitCode = $command->__invoke(['stree', '--values', $this->tempFile]);
        ob_get_clean();
        $this->assertSame(0, $exitCode);
    }

    public function testThresholdParsing(): void
    {
        $logData = [
            'log' => [self::simpleOpen(['executionTime' => 0.5])],
        ];

        $this->tempFile = tempnam(sys_get_temp_dir(), 'stree_test_');
        file_put_contents($this->tempFile, json_encode($logData));

        $command = new StreeCommand();

        // Test milliseconds
        ob_start();
        $exitCode = $command->__invoke(['stree', '--threshold=100ms', $this->tempFile]);
        ob_get_clean();
        $this->assertSame(0, $exitCode);

        // Test seconds
        ob_start();
        $exitCode = $command->__invoke(['stree', '--threshold=0.1s', $this->tempFile]);
        ob_get_clean();
        $this->assertSame(0, $exitCode);

        // Test plain number (treated as seconds)
        ob_start();
        $exitCode = $command->__invoke(['stree', '--threshold=0.1', $this->tempFile]);
        ob_get_clean();
        $this->assertSame(0, $exitCode);
    }

    public function testOptionValidationErrors(): void
    {
        $this->tempFile = tempnam(sys_get_temp_dir(), 'stree_test_');
        file_put_contents($this->tempFile, '{}');

        $command = new StreeCommand();

        // Test missing threshold value
        $exitCode = $command->__invoke(['stree', '--threshold']);
        $this->assertSame(1, $exitCode);

        // Test invalid threshold format
        $exitCode = $command->__invoke(['stree', '--threshold=abc', $this->tempFile]);
        $this->assertSame(1, $exitCode);

        // Test invalid threshold format (bad ms)
        $exitCode = $command->__invoke(['stree', '--threshold=abcms', $this->tempFile]);
        $this->assertSame(1, $exitCode);

        // Test invalid threshold format (bad s)
        $exitCode = $command->__invoke(['stree', '--threshold=abcs', $this->tempFile]);
        $this->assertSame(1, $exitCode);

        // Test negative threshold
        $exitCode = $command->__invoke(['stree', '--threshold=-1ms', $this->tempFile]);
        $this->assertSame(1, $exitCode);

        // Test missing lines value
        $exitCode = $command->__invoke(['stree', '--lines']);
        $this->assertSame(1, $exitCode);

        // Test invalid lines format
        $exitCode = $command->__invoke(['stree', '--lines=abc', $this->tempFile]);
        $this->assertSame(1, $exitCode);

        // Test negative lines
        $exitCode = $command->__invoke(['stree', '-l', '-1', $this->tempFile]);
        $this->assertSame(1, $exitCode);

        // Test unknown option
        $exitCode = $command->__invoke(['stree', '--unknown', $this->tempFile]);
        $this->assertSame(1, $exitCode);
    }

    public function testFileReadErrors(): void
    {
        $command = new StreeCommand();

        // Create file and make it unreadable (skip on Windows where this doesn't work reliably)
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->tempFile = tempnam(sys_get_temp_dir(), 'stree_test_');
            file_put_contents($this->tempFile, '{}');
            chmod($this->tempFile, 0000);

            $exitCode = $command->__invoke(['stree', $this->tempFile]);
            $this->assertSame(1, $exitCode);

            // Restore permissions for cleanup
            chmod($this->tempFile, 0644);
        }
    }

    public function testSnapshotOptionOmitsTimingsInFullMode(): void
    {
        $open = self::simpleOpen(['sql' => 'SELECT 1', 'executionTime' => 0.012]);
        $open['close'] = [
            'id' => 'close_1',
            'type' => 'close',
            'schemaUrl' => 'test.json',
            'context' => [],
            'profile' => ['wallTime' => 0.013, 'xdebugTrace' => [['path' => '/tmp/profile_a.xt']]],
        ];
        $logData = ['log' => [$open]];
        $this->tempFile = tempnam(sys_get_temp_dir(), 'stree_test_');
        file_put_contents($this->tempFile, json_encode($logData, JSON_THROW_ON_ERROR));

        ob_start();
        $exitCode = (new StreeCommand())->__invoke(['stree', '--snapshot', '--full', $this->tempFile]);
        $output = ob_get_clean() ?: '';

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('sql: SELECT 1', $output);
        $this->assertStringNotContainsString('12.0ms', $output);
        $this->assertStringNotContainsString('wallTime', $output);
        $this->assertStringNotContainsString('/tmp/profile_a.xt', $output);
    }

    /** @return array<string, array{string}> */
    public static function thresholds(): array
    {
        return ['10ms' => ['--threshold=10ms'], '0ms' => ['--threshold=0ms']];
    }

    #[DataProvider('thresholds')]
    public function testSnapshotOptionWithThresholdIsAnError(string $threshold): void
    {
        $this->tempFile = tempnam(sys_get_temp_dir(), 'stree_test_');
        file_put_contents($this->tempFile, json_encode(['log' => [self::simpleOpen([])]], JSON_THROW_ON_ERROR));

        $this->assertCliError('SnapshotWithThreshold', ['--snapshot', $threshold, $this->tempFile]);
    }

    public function testSnapshotOptionWithJsonIsAnError(): void
    {
        $this->tempFile = tempnam(sys_get_temp_dir(), 'stree_test_');
        file_put_contents($this->tempFile, json_encode(['log' => [self::simpleOpen([])]], JSON_THROW_ON_ERROR));

        $this->assertCliError('SnapshotWithJson', ['--snapshot', '--json', $this->tempFile]);
    }

    public function testSchemaDirOptionMasksVolatileValues(): void
    {
        $open = self::simpleOpen(['uri' => '/orders', 'requestId' => 'req_a1']);
        $open['schemaUrl'] = 'request.json';
        $this->tempFile = tempnam(sys_get_temp_dir(), 'stree_test_');
        file_put_contents($this->tempFile, json_encode(['log' => [$open]], JSON_THROW_ON_ERROR));

        ob_start();
        $exitCode = (new StreeCommand())->__invoke(['stree', '--snapshot', '--full', '--schema-dir', __DIR__ . '/Fake/schemas', $this->tempFile]);
        $output = ob_get_clean() ?: '';

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('requestId: [volatile]', $output);
        $this->assertStringContainsString('uri: /orders', $output);
    }

    public function testSchemaDirOptionErrors(): void
    {
        $this->tempFile = tempnam(sys_get_temp_dir(), 'stree_test_');
        file_put_contents($this->tempFile, json_encode(['log' => [self::simpleOpen([])]], JSON_THROW_ON_ERROR));

        $this->assertCliError('SchemaDirWithoutSnapshot', ['--schema-dir=' . __DIR__ . '/Fake/schemas', $this->tempFile]);
        $this->assertCliError('SchemaDirNotFound', ['--snapshot', '--schema-dir=' . __DIR__ . '/Fake/no-such-dir', $this->tempFile]);
        $this->assertCliError('OptionValueMissing', ['--snapshot', $this->tempFile, '--schema-dir']);
    }

    /** @param list<string> $args */
    private function assertCliError(string $exception, array $args): void
    {
        $command = implode(' ', array_map('escapeshellarg', [PHP_BINARY, dirname(__DIR__) . '/bin/stree', ...$args]));
        exec($command . ' 2>&1', $output, $exitCode);

        $this->assertSame(1, $exitCode);
        $this->assertStringStartsWith('Error: ' . $exception, implode("\n", $output));
    }

    public function testLinesAssignmentForm(): void
    {
        $this->tempFile = tempnam(sys_get_temp_dir(), 'stree_test_');
        file_put_contents($this->tempFile, json_encode(['log' => [self::simpleOpen(['note' => "a\nb"])]], JSON_THROW_ON_ERROR));
        $command = new StreeCommand();

        ob_start();
        $exitCode = $command->__invoke(['stree', '--full', '--lines=2', $this->tempFile]);
        $output = ob_get_clean() ?: '';

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('note: a', $output);
        $this->assertSame(1, $command->__invoke(['stree', '--lines=-1', $this->tempFile]));
        $this->assertSame(1, $command->__invoke(['stree', '-l', 'abc', $this->tempFile]));
        $this->assertSame(1, $command->__invoke(['stree', '--snapshot', $this->tempFile, '--schema-dir']));
    }

    public function testSchemaDirAssignmentFormMasksVolatileValues(): void
    {
        $open = self::simpleOpen(['requestId' => 'req_a1']);
        $open['schemaUrl'] = 'request.json';
        $this->tempFile = tempnam(sys_get_temp_dir(), 'stree_test_');
        file_put_contents($this->tempFile, json_encode(['log' => [$open]], JSON_THROW_ON_ERROR));

        ob_start();
        $exitCode = (new StreeCommand())->__invoke(['stree', '--snapshot', '--full', '--schema-dir=' . __DIR__ . '/Fake/schemas', $this->tempFile]);
        $output = ob_get_clean() ?: '';

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('requestId: [volatile]', $output);
    }

    /** @return resource */
    private static function stdin(string $content)
    {
        $stream = fopen('php://memory', 'r+');
        self::assertIsResource($stream);
        fwrite($stream, $content);
        rewind($stream);

        return $stream;
    }

    /** @return array{int, string} */
    private static function runWithStdin(string $content, string ...$args): array
    {
        ob_start();
        $exitCode = (new StreeCommand(new FormatterRegistry(), self::stdin($content)))->__invoke(['stree', ...$args]);

        return [$exitCode, ob_get_clean() ?: ''];
    }

    public function testPipedStdinIsReadWithoutAFileArgument(): void
    {
        [$exitCode, $output] = self::runWithStdin(json_encode(['log' => [self::simpleOpen(['k' => 'v'])]], JSON_THROW_ON_ERROR));

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('test k=v', $output);
    }

    public function testDashReadsStdin(): void
    {
        [$exitCode, $output] = self::runWithStdin(json_encode(['log' => [self::simpleOpen(['k' => 'v'])]], JSON_THROW_ON_ERROR), '--json', '-');

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('"k": "v"', $output);
    }

    public function testEmptyOrInvalidStdinIsAnError(): void
    {
        $this->assertSame(1, self::runWithStdin('')[0]);
        $this->assertSame(1, self::runWithStdin('{', '-')[0]);
    }

    public function testDashWithoutPipedStdinIsAnError(): void
    {
        $this->assertSame(1, (new StreeCommand())->__invoke(['stree', '-']));
    }

    public function testCharsetOption(): void
    {
        $json = json_encode(['log' => [self::simpleOpen(['k' => 'v'])]], JSON_THROW_ON_ERROR);

        [$exitCode, $output] = self::runWithStdin($json, '--charset=ascii');
        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('\-- close', $output);

        [$exitCode, $output] = self::runWithStdin($json, '--charset', 'unicode');
        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('└── close', $output);

        $this->assertSame(1, self::runWithStdin($json, '--charset=box')[0]);
        $this->assertSame(1, self::runWithStdin($json, '--charset')[0]);
    }

    public function testLevelOption(): void
    {
        $open = self::simpleOpen([]);
        $open['log'] = [self::simpleOpen(['k' => 'v'])];
        $json = json_encode(['log' => [$open]], JSON_THROW_ON_ERROR);

        [$exitCode, $output] = self::runWithStdin($json, '-L', '1');
        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('├── ... (+1 child)', $output);

        [$exitCode, $output] = self::runWithStdin($json, '--level=2');
        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('test k=v', $output);

        $this->assertSame(1, self::runWithStdin($json, '--level', 'abc')[0]);
        $this->assertSame(1, self::runWithStdin($json, '-L', '1.9')[0]);
        $this->assertSame(1, self::runWithStdin($json, '-L', '-1')[0]);
        $this->assertSame(1, self::runWithStdin($json, '-L')[0]);
    }
}
