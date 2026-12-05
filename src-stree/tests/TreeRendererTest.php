<?php

declare(strict_types=1);

namespace Koriym\SemanticLogger\Stree;

use Koriym\SemanticLogger\SemanticLogger;
use Koriym\SemanticLogger\Stree\Exception\NegativeMaxDepth;
use Koriym\SemanticLogger\Stree\Exception\SchemaDirNotFound;
use Koriym\SemanticLogger\Stree\Exception\SchemaDirWithoutSnapshot;
use Koriym\SemanticLogger\Stree\Exception\SnapshotWithThreshold;
use Koriym\SemanticLogger\Stree\Exception\UnknownCharset;
use Koriym\SemanticLogger\Stree\Fake\FakeFormatter;
use Koriym\SemanticLogger\Stree\Fake\FakeNestedContext;
use PHPUnit\Framework\TestCase;

use function explode;
use function file_put_contents;
use function json_encode;
use function ob_get_clean;
use function ob_start;
use function restore_error_handler;
use function set_error_handler;
use function str_starts_with;
use function sys_get_temp_dir;
use function tempnam;
use function trim;
use function unlink;

use const JSON_THROW_ON_ERROR;

final class TreeRendererTest extends TestCase
{
    /**
     * @param array<string, mixed>       $context
     * @param list<array<string, mixed>> $children
     * @param array<string, mixed>|null  $close
     *
     * @return array<string, mixed>
     */
    private static function openEntry(string $id, string $type, array $context = [], array $children = [], array|null $close = null): array
    {
        $entry = [
            'id' => $id,
            'type' => $type,
            'schemaUrl' => 'test.json',
            'context' => $context,
            'log' => $children,
        ];

        return $close === null ? $entry : $entry + ['close' => $close];
    }

    /**
     * @param array<string, mixed> $context
     *
     * @return array<string, mixed>
     */
    private static function eventEntry(string $id, string $type, array $context = []): array
    {
        return [
            'id' => $id,
            'type' => $type,
            'schemaUrl' => 'test.json',
            'context' => $context,
        ];
    }

    /**
     * @param array<string, mixed> $context
     * @param array<string, mixed> $profile
     *
     * @return array<string, mixed>
     */
    private static function closeEntry(string $id, string $type, array $context = [], array $profile = []): array
    {
        $close = [
            'id' => $id,
            'type' => $type,
            'schemaUrl' => 'test.json',
            'context' => $context,
        ];

        return $profile === [] ? $close : $close + ['profile' => $profile];
    }

    public function testBasicRendering(): void
    {
        $logData = [
            'log' => [
                self::openEntry('test_1', 'test_operation', ['executionTime' => 0.005], [], self::closeEntry('close_1', 'close')),
            ],
        ];

        $config = new RenderConfig(false, 0.0, 5);
        $renderer = new TreeRenderer($config);

        $result = $renderer->renderTree($logData);

        $this->assertStringNotContainsString('session', $result);
        $this->assertStringContainsString('test_operation', $result);
        $this->assertStringContainsString('[5.0ms]', $result);
    }

    public function testRootNodeRendersFlushLeft(): void
    {
        $logData = [
            'log' => [
                self::openEntry('op_1', 'some_op', ['executionTime' => 0.010], [], self::closeEntry('close_1', 'close')),
            ],
        ];

        $config = new RenderConfig(false, 0.0, 5);
        $renderer = new TreeRenderer($config);

        $result = $renderer->renderTree($logData);
        $lines = explode("\n", trim($result));

        // First line is the root node itself, flush-left (no tree prefix, no "session" header)
        $this->assertStringStartsWith('some_op', $lines[0]);
        $this->assertStringContainsString('[10.0ms]', $lines[0]);
    }

    public function testMultipleRootsRenderAsFlushLeftSiblings(): void
    {
        $logData = [
            'log' => [
                self::openEntry('a_1', 'first_op'),
                self::openEntry('b_1', 'second_op'),
            ],
        ];

        $config = new RenderConfig(false, 0.0, 5);
        $renderer = new TreeRenderer($config);

        $result = $renderer->renderTree($logData);
        $lines = explode("\n", trim($result));

        $this->assertSame('first_op : unclosed', $lines[0]);
        $this->assertSame('second_op : unclosed', $lines[1]);
        $this->assertFalse(str_starts_with($lines[0], '├'));
        $this->assertFalse(str_starts_with($lines[1], '└'));
    }

    public function testEventOnlyLogRendersTopLevelEvent(): void
    {
        $config = new RenderConfig(false, 0.0, 5);
        $renderer = new TreeRenderer($config);

        $result = $renderer->renderTree([
            'log' => [self::eventEntry('notice_1', 'notice', ['message' => 'event only'])],
        ]);

        $this->assertSame('notice message=event only [event]', trim($result));
    }

    public function testRootEventsAndOpensKeepRecordOrder(): void
    {
        $renderer = new TreeRenderer(new RenderConfig(false, 0.0, 5));

        $result = $renderer->renderTree([
            'log' => [
                self::eventEntry('notice_1', 'notice'),
                self::openEntry('op_1', 'some_op'),
                self::eventEntry('notice_2', 'late_notice'),
            ],
        ]);

        $this->assertSame(
            ['notice [event]', 'some_op : unclosed', 'late_notice [event]'],
            explode("\n", trim($result)),
        );
    }

    public function testOrphanCloseRendersAsTopLevelDiagnosticInSingleRootLog(): void
    {
        $logData = [
            'log' => [
                self::openEntry('op_1', 'some_open'),
                self::closeEntry('close_1', 'some_close', ['result' => 'ok']) +
        ['openId' => 'missing_1'],
            ],
        ];

        $config = new RenderConfig(false, 0.0, 5);
        $renderer = new TreeRenderer($config);

        $result = $renderer->renderTree($logData);
        $lines = explode("\n", trim($result));

        $this->assertSame('some_open : unclosed', $lines[0]);
        $this->assertSame('some_close result=ok [orphan close]', $lines[1]);
        $this->assertFalse(str_starts_with($lines[1], '└'));
    }

    public function testNestedRendering(): void
    {
        $logData = [
            'log' => [
                self::openEntry(
                    'parent_1',
                    'parent_operation',
                    [],
                    [self::openEntry('child_1', 'child_operation')],
                    self::closeEntry('close_1', 'close'),
                ),
            ],
        ];

        $config = new RenderConfig(true, 0.0, 5);
        $renderer = new TreeRenderer($config);

        $result = $renderer->renderTree($logData);

        $this->assertStringContainsString('parent_operation', $result);
        $this->assertStringContainsString('child_operation', $result);
        $this->assertStringContainsString('── child_operation', $result);
    }

    public function testEventsRendering(): void
    {
        $logData = [
            'log' => [
                self::openEntry(
                    'operation_1',
                    'test_operation',
                    [],
                    [self::eventEntry('event_1', 'test_event', ['duration' => 0.003])],
                    self::closeEntry('close_1', 'close'),
                ),
            ],
        ];

        $config = new RenderConfig(true, 0.0, 5);
        $renderer = new TreeRenderer($config);

        $result = $renderer->renderTree($logData);

        $this->assertStringContainsString('test_operation', $result);
        $this->assertStringContainsString('test_event', $result);
        $this->assertStringContainsString('[3.0ms]', $result);
        $this->assertStringContainsString('[event]', $result);
    }

    public function testChildrenRenderInRecordOrder(): void
    {
        $logData = [
            'log' => [
                self::openEntry('parent_1', 'parent_op', [], [
                    self::eventEntry('event_1', 'first_event'),
                    self::openEntry('child_1', 'middle_op'),
                    self::eventEntry('event_2', 'last_event'),
                ]),
            ],
        ];

        $renderer = new TreeRenderer(new RenderConfig(false, 0.0, 5));

        $lines = explode("\n", trim($renderer->renderTree($logData)));

        $this->assertSame('parent_op : unclosed', $lines[0]);
        $this->assertSame('├── first_event [event]', $lines[1]);
        $this->assertSame('├── middle_op : unclosed', $lines[2]);
        $this->assertSame('└── last_event [event]', $lines[3]);
    }

    public function testTimeThreshold(): void
    {
        $logData = [
            'log' => [
                self::openEntry(
                    'parent_1',
                    'parent_operation',
                    ['executionTime' => 0.050], // 50ms - above threshold
                    [
                        self::openEntry('fast_1', 'fast_operation', ['executionTime' => 0.001]), // 1ms - below threshold
                        self::eventEntry('slow_event', 'slow_operation', ['duration' => 0.020]), // 20ms - above threshold
                    ],
                    self::closeEntry('close_1', 'close'),
                ),
            ],
        ];

        $config = new RenderConfig(true, 0.010, 5);
        $renderer = new TreeRenderer($config); // 10ms threshold

        $result = $renderer->renderTree($logData);

        // Root appears in session + as child (above threshold)
        $this->assertStringContainsString('parent_operation', $result);
        // fast_operation is below threshold - hidden
        $this->assertStringNotContainsString('fast_operation', $result);
        // slow_operation event is above threshold - shown
        $this->assertStringContainsString('slow_operation', $result);
    }

    public function testUnclosedStatusAnnotation(): void
    {
        $logData = [
            'log' => [self::openEntry('op_1', 'some_operation')],
        ];

        $config = new RenderConfig(false, 0.0, 5);
        $renderer = new TreeRenderer($config);

        $result = $renderer->renderTree($logData);

        $this->assertStringContainsString(': unclosed', $result);
    }

    public function testEmptyLogArrayWithoutCloseRendersUnclosed(): void
    {
        $logData = [
            'log' => [
                ['id' => 'op_1', 'type' => 'some_operation', 'schemaUrl' => 'test.json', 'context' => [], 'log' => []],
            ],
        ];

        $config = new RenderConfig(false, 0.0, 5);
        $renderer = new TreeRenderer($config);

        $this->assertSame('some_operation : unclosed', trim($renderer->renderTree($logData)));
    }

    public function testFailedStatusAnnotation(): void
    {
        $logData = [
            'log' => [
                self::openEntry(
                    'op_1',
                    'payment',
                    ['amount' => 100],
                    [],
                    self::closeEntry('close_1', 'payment_close', ['success' => false]),
                ),
            ],
        ];

        $config = new RenderConfig(false, 0.0, 5);
        $renderer = new TreeRenderer($config);

        $result = $renderer->renderTree($logData);

        $this->assertStringContainsString(': Failed', $result);
    }

    public function testStatusPropagatesUpward(): void
    {
        $logData = [
            'log' => [
                self::openEntry(
                    'parent_1',
                    'checkout',
                    [],
                    [
                        self::openEntry(
                            'child_1',
                            'charge',
                            ['amount' => 100],
                            [],
                            self::closeEntry('child_close', 'charge_close', ['success' => false]),
                        ),
                    ],
                    self::closeEntry('parent_close', 'checkout_close'),
                ),
            ],
        ];

        $config = new RenderConfig(false, 0.0, 5);
        $renderer = new TreeRenderer($config);

        $result = $renderer->renderTree($logData);

        // Root node (checkout) propagates the Failed status from its child (charge).
        $lines = explode("\n", trim($result));
        $this->assertStringStartsWith('checkout', $lines[0]);
        $this->assertStringContainsString(': Failed', $lines[0]);
    }

    public function testFullModeShowsContextLeaves(): void
    {
        $logData = [
            'log' => [
                self::openEntry(
                    'op_1',
                    'some_op',
                    ['operation' => 'validate', 'input' => 'data'],
                    [],
                    self::closeEntry('close_1', 'some_op_close', ['result' => 'ok']),
                ),
            ],
        ];

        $config = new RenderConfig(true, 0.0, 5);
        $renderer = new TreeRenderer($config);

        $result = $renderer->renderTree($logData);

        $this->assertStringContainsString('operation: validate', $result);
        $this->assertStringContainsString('input: data', $result);
        $this->assertStringContainsString('└── close some_op_close', $result);
        $this->assertStringContainsString('result: ok', $result);
    }

    public function testRenderingALogShowsNestedContextValues(): void
    {
        $logger = new SemanticLogger();
        $context = new FakeNestedContext(['X-Request-ID' => 'r-1']);
        $logger->close($context, $logger->open($context));

        $result = $logger->flush()->render(new TreeRenderer(new RenderConfig(true, 0.0, 5)));

        $this->assertStringContainsString('headers.X-Request-ID: r-1', $result);
    }

    public function testRenderingALogMatchesStreeForTheSameLog(): void
    {
        $logger = new SemanticLogger();
        $outer = new FakeNestedContext(['X-Request-ID' => 'r-1']);
        $outerId = $logger->open($outer);
        $inner = new FakeNestedContext(['Accept' => 'text/html']);
        $logger->close($inner, $logger->open($inner));
        $logger->close(new FakeNestedContext(['Status' => 'done']), $outerId);
        $log = $logger->flush();
        $file = (string) tempnam(sys_get_temp_dir(), 'stree_parity_');
        file_put_contents($file, json_encode($log, JSON_THROW_ON_ERROR));

        ob_start();
        (new StreeCommand())->__invoke(['stree', '--snapshot', '--full', $file]);
        $cli = (string) ob_get_clean();
        unlink($file);

        $this->assertSame($cli, $log->render(new TreeRenderer(new RenderConfig(true, 0.0, 5, snapshot: true))) . "\n");
    }

    public function testRenderingALogIgnoresAMalformedLink(): void
    {
        $logger = new SemanticLogger();
        $context = new FakeNestedContext(['X-Request-ID' => 'r-1']);
        $logger->close($context, $logger->open($context));

        $result = $logger->flush([['rel' => 'related', 'href' => '/a', 'title' => "bad \xB1\x31"]])->render(new TreeRenderer(new RenderConfig(true, 0.0, 5)));

        $this->assertStringContainsString('headers.X-Request-ID: r-1', $result);
    }

    public function testFullModeShowsProfileUnderCloseBranch(): void
    {
        $logData = [
            'log' => [
                self::openEntry(
                    'op_1',
                    'becoming_open',
                    [
                        'input' => 'Be\\Skeleton\\Input\\HelloInput',
                        'prop' => ['name' => 'World'],
                    ],
                    [],
                    self::closeEntry(
                        'close_1',
                        'becoming_close',
                        [
                            'exit' => 'success',
                            'final' => 'Be\\Skeleton\\Final\\Hello',
                        ],
                        [
                            'wallTime' => 0.012,
                            'xdebugTrace' => [
                                ['path' => '/tmp/profile_a.xt'],
                                ['path' => '/tmp/profile_b.xt'],
                            ],
                        ],
                    ),
                ),
            ],
        ];

        $config = new RenderConfig(true, 0.0, 5);
        $renderer = new TreeRenderer($config);

        $result = $renderer->renderTree($logData);

        $this->assertSame(<<<'TREE'
becoming input=HelloInput prop=[name]
├── input: Be\Skeleton\Input\HelloInput
├── prop.name: World
└── close becoming_close
    ├── exit: success
    ├── final: Be\Skeleton\Final\Hello
    └── profile
       ├── wallTime: 0.012
       ├── xdebugTrace[0].path: /tmp/profile_a.xt
       └── xdebugTrace[1].path: /tmp/profile_b.xt
TREE, $result);
    }

    public function testGenericUnknownTypeRenders(): void
    {
        $logData = [
            'log' => [
                self::openEntry(
                    'meta_1',
                    'metamorphosis_open',
                    [
                        'fromClass' => 'Be\\Skeleton\\Input\\HelloInput',
                        'beAttribute' => '#[Be(Be\\Skeleton\\Final\\Hello::class)]',
                    ],
                    [],
                    self::closeEntry('meta_close_1', 'metamorphosis_close', ['finalClass' => 'Be\\Skeleton\\Final\\Hello']),
                ),
            ],
        ];

        $config = new RenderConfig(false, 0.0, 5);
        $renderer = new TreeRenderer($config);

        $result = $renderer->renderTree($logData);

        // Type shown (suffix stripped because closed)
        $this->assertStringContainsString('metamorphosis', $result);
        // FQCN shortened
        $this->assertStringContainsString('fromClass=HelloInput', $result);
        // Not empty - context visible
        $this->assertStringContainsString('beAttribute=', $result);
    }

    public function testRegisteredFormatterRendersAtRootFlushLeft(): void
    {
        $logData = [
            'log' => [
                self::openEntry('op_1', 'fake_open', [], [], self::closeEntry('close_1', 'fake_close')),
            ],
        ];

        $registry = new FormatterRegistry();
        $registry->register('fake_open', new FakeFormatter());
        $config = new RenderConfig(false, 0.0, 5, false, $registry);
        $renderer = new TreeRenderer($config);

        $result = $renderer->renderTree($logData);
        $lines = explode("\n", trim($result));

        // Root line is the formatter's open line, flush-left.
        $this->assertSame('fake open=fake_open', $lines[0]);
        // Continuation line sits directly under the root, also flush-left (no tree prefix for root children).
        $this->assertSame('└── close=fake_close', $lines[1]);
    }

    public function testCompactCloseLineLeadsWithCloseType(): void
    {
        $logData = [
            'log' => [
                self::openEntry(
                    'get_1',
                    'get',
                    ['uri' => 'page://self/dep/parent'],
                    [
                        self::openEntry(
                            'get_2',
                            'get',
                            ['uri' => 'page://self/dep/child-c'],
                            [],
                            self::closeEntry('close_2', 'cache_hit', ['layer' => 'resource']),
                        ),
                    ],
                    self::closeEntry('close_1', 'cache_miss', ['layer' => 'resource']),
                ),
            ],
        ];

        $renderer = new TreeRenderer(new RenderConfig(false, 0.0, 5));

        $lines = explode("\n", trim($renderer->renderTree($logData)));

        $this->assertSame('get uri=page://self/dep/parent', $lines[0]);
        $this->assertSame('├── get uri=page://self/dep/child-c', $lines[1]);
        $this->assertSame('│   └── cache_hit layer=resource', $lines[2]);
        $this->assertSame('└── cache_miss layer=resource', $lines[3]);
    }

    public function testCompactCloseLineIsTypeOnlyWhenCloseAddsNoSignal(): void
    {
        $logData = [
            'log' => [
                self::openEntry(
                    'op_1',
                    'some_op',
                    ['operation' => 'validate'],
                    [],
                    self::closeEntry('close_1', 'some_op_close', ['operation' => 'validate']),
                ),
            ],
        ];

        $renderer = new TreeRenderer(new RenderConfig(false, 0.0, 5));

        $lines = explode("\n", trim($renderer->renderTree($logData)));

        $this->assertSame('some_op operation=validate', $lines[0]);
        $this->assertSame('└── some_op_close', $lines[1]);
    }

    public function testNodeWithoutCloseGetsNoCloseLine(): void
    {
        $logData = [
            'log' => [self::openEntry('op_1', 'some_op', ['operation' => 'validate'])],
        ];

        $renderer = new TreeRenderer(new RenderConfig(false, 0.0, 5));

        $this->assertSame('some_op operation=validate : unclosed', trim($renderer->renderTree($logData)));
    }

    public function testTimeThresholdKeepsTheAncestorsOfASlowNode(): void
    {
        $logData = [
            'log' => [
                self::openEntry(
                    'root_1',
                    'request',
                    [],
                    [
                        self::eventEntry('fast_event', 'note', ['duration' => 0.001]),
                        self::openEntry('untimed_1', 'service', [], [
                            self::eventEntry('slow_event', 'query', ['duration' => 0.020]),
                            self::eventEntry('fast_query', 'lookup', ['duration' => 0.002]),
                        ], self::closeEntry('close_2', 'service_done')),
                        self::openEntry('fast_1', 'cache', ['executionTime' => 0.001], [
                            self::eventEntry('fast_read', 'read', []),
                        ], self::closeEntry('close_3', 'cache_done')),
                    ],
                ),
                self::openEntry('root_2', 'idle', [], [], self::closeEntry('close_4', 'idle_done')),
            ],
        ];

        $result = (new TreeRenderer(new RenderConfig(false, 0.005, 5)))->renderTree($logData);

        $this->assertSame(<<<'TREE'
request : unclosed
└── service
    ├── query [20.0ms] [event]
    └── service_done
TREE, $result);
    }

    public function testMultiLineListItemKeepsTheCompactTreeOnOneLinePerNode(): void
    {
        $logData = [
            'log' => [
                self::openEntry('q_1', 'query', ['tags' => ["x\ny"]], [
                    self::openEntry('q_2', 'step', ['tags' => ["x\ny"]], [], self::closeEntry('close_2', 'step_done', ['rows' => ["a\nb"]])),
                ], self::closeEntry('close_1', 'query_done', ['rows' => ["a\nb"]])),
            ],
        ];

        $this->assertSame(<<<'TREE'
query tags=[x ...(+1 lines)]
├── step tags=[x ...(+1 lines)]
│   └── step_done rows=[a ...(+1 lines)]
└── query_done rows=[a ...(+1 lines)]
TREE, (new TreeRenderer())->renderTree($logData));
    }

    public function testMaxLinesCapsAMultiLineValueInTheFullTree(): void
    {
        $sql = "SELECT *\nFROM users\nWHERE id = 1";
        $logData = [
            'log' => [
                self::openEntry('q_1', 'query', ['sql' => $sql], [], self::closeEntry('close_1', 'query_done', ['plan' => "scan\nfilter"], ['note' => "x\ny"])),
            ],
        ];

        $this->assertSame(<<<'TREE'
query sql=SELECT * ...(+2 lines)
├── sql: SELECT * ...(+2 lines)
└── close query_done
    ├── plan: scan ...(+1 lines)
    └── profile
       └── note: x ...(+1 lines)
TREE, (new TreeRenderer(new RenderConfig(true, 0.0, 1)))->renderTree($logData));

        $this->assertSame(<<<'TREE'
query sql=SELECT * ...(+2 lines)
├── sql: SELECT *
│   FROM users
│   WHERE id = 1
└── close query_done
    ├── plan: scan
    │   filter
    └── profile
       └── note: x
           y
TREE, (new TreeRenderer(new RenderConfig(true, 0.0, 0)))->renderTree($logData));
    }

    public function testTimeThresholdHidesSkippedNodeCloseType(): void
    {
        $logData = [
            'log' => [
                self::openEntry(
                    'slow_1',
                    'slow_op',
                    ['executionTime' => 0.050],
                    [
                        self::openEntry(
                            'fast_1',
                            'fast_op',
                            ['executionTime' => 0.001],
                            [],
                            self::closeEntry('close_2', 'cache_hit', ['layer' => 'resource']),
                        ),
                    ],
                    self::closeEntry('close_1', 'cache_miss', ['layer' => 'resource']),
                ),
            ],
        ];

        $renderer = new TreeRenderer(new RenderConfig(false, 0.010, 5));

        $result = $renderer->renderTree($logData);

        $this->assertStringNotContainsString('cache_hit', $result);
        $this->assertStringContainsString('└── cache_miss layer=resource', $result);
    }

    public function testFullModeCloseBranchCarriesCloseType(): void
    {
        $logData = [
            'log' => [
                self::openEntry(
                    'get_1',
                    'get',
                    ['uri' => 'page://self/dep/child-c'],
                    [],
                    self::closeEntry('close_1', 'cache_hit', ['layer' => 'resource']),
                ),
            ],
        ];

        $renderer = new TreeRenderer(new RenderConfig(true, 0.0, 5));

        $lines = explode("\n", trim($renderer->renderTree($logData)));

        $this->assertSame('get uri=page://self/dep/child-c', $lines[0]);
        $this->assertSame('├── uri: page://self/dep/child-c', $lines[1]);
        $this->assertSame('└── close cache_hit', $lines[2]);
        $this->assertSame('    └── layer: resource', $lines[3]);
    }

    public function testRegisteredFormatterMultilineContinuationIndentsUnderChildPrefix(): void
    {
        $logData = [
            'log' => [
                self::openEntry(
                    'root_1',
                    'container',
                    [],
                    [self::openEntry('child_1', 'fake_open', [], [], self::closeEntry('child_close', 'fake_close'))],
                    self::closeEntry('root_close', 'container_close'),
                ),
            ],
        ];

        $registry = new FormatterRegistry();
        $registry->register('fake_open', new FakeFormatter());
        $config = new RenderConfig(false, 0.0, 5, false, $registry);
        $renderer = new TreeRenderer($config);

        $result = $renderer->renderTree($logData);
        $lines = explode("\n", trim($result));

        // Child is no longer last (the root's close line is), and the formatter
        // continuation indents to the child-content column.
        $this->assertSame('├── fake open=fake_open', $lines[1]);
        $this->assertSame('│   └── close=fake_close', $lines[2]);
        // Close lines carry their type: the child's first, then the root's.
        $this->assertSame('│   └── fake_close', $lines[3]);
        $this->assertSame('└── container_close', $lines[4]);
    }

    /** @return array<string, mixed> */
    private static function timedLog(float $executionTime, float $wallTime, string $tracePath): array
    {
        return [
            'log' => [
                self::openEntry(
                    'op_1',
                    'query_open',
                    ['sql' => 'SELECT 1', 'executionTime' => $executionTime],
                    [self::eventEntry('ev_1', 'cache_hit', ['key' => 'k', 'duration' => $executionTime])],
                    self::closeEntry('close_1', 'query_close', ['rows' => 1], [
                        'wallTime' => $wallTime,
                        'xdebugTrace' => [['path' => $tracePath]],
                    ]),
                ),
            ],
        ];
    }

    public function testSnapshotRendersRunsThatDifferOnlyInTimingIdentically(): void
    {
        $first = self::timedLog(0.012, 0.013, '/tmp/profile_a.xt');
        $second = self::timedLog(0.034, 0.035, '/tmp/profile_b.xt');

        foreach ([false, true] as $full) {
            $renderer = new TreeRenderer(new RenderConfig($full, 0.0, 5, snapshot: true));
            $output = $renderer->renderTree($first);

            $this->assertSame($output, $renderer->renderTree($second));
            $this->assertStringNotContainsString('ms]', $output);
            $this->assertStringNotContainsString('profile', $output);
            $this->assertStringNotContainsString('wallTime', $output);
            $this->assertStringContainsString('SELECT 1', $output);
        }
    }

    public function testWithoutSnapshotTimingsAndProfileAreRendered(): void
    {
        $compact = (new TreeRenderer(new RenderConfig(false, 0.0, 5)))->renderTree(self::timedLog(0.012, 0.013, '/tmp/profile_a.xt'));
        $full = (new TreeRenderer(new RenderConfig(true, 0.0, 5)))->renderTree(self::timedLog(0.012, 0.013, '/tmp/profile_a.xt'));

        $this->assertStringContainsString('query sql=SELECT 1 [12.0ms]', $compact);
        $this->assertStringContainsString('wallTime: 0.013', $full);
        $this->assertStringContainsString('xdebugTrace[0].path: /tmp/profile_a.xt', $full);
    }

    public function testSnapshotRejectsTimeThreshold(): void
    {
        $this->expectException(SnapshotWithThreshold::class);

        new RenderConfig(false, 0.01, 5, snapshot: true);
    }

    /** @return array<string, mixed> */
    private static function requestRecord(string $requestId, string $schemaUrl): array
    {
        $context = ['uri' => '/orders', 'requestId' => $requestId, 'headers' => ['X-Request-ID' => $requestId, 'Accept' => 'text/html']];

        return [
            'id' => 'req_1',
            'type' => 'request',
            'schemaUrl' => $schemaUrl,
            'context' => $context,
            'log' => [],
            'close' => ['id' => 'res_1', 'type' => 'response', 'schemaUrl' => $schemaUrl, 'context' => $context],
        ];
    }

    /** @return array<string, mixed> */
    private static function requestLog(string $requestId, string $schemaUrl = 'https://example.com/schemas/request.json'): array
    {
        return ['log' => [self::requestRecord($requestId, $schemaUrl)]];
    }

    public function testSnapshotMasksValuesTheSchemaMarksVolatile(): void
    {
        $renderer = new TreeRenderer(new RenderConfig(true, 0.0, 5, snapshot: true, schemaDir: __DIR__ . '/Fake/schemas'));
        $output = $renderer->renderTree(self::requestLog('req_a1'));

        $this->assertSame($output, $renderer->renderTree(self::requestLog('req_b2')));
        $this->assertStringNotContainsString('req_a1', $output);
        $this->assertStringContainsString('requestId: [volatile]', $output);
        $this->assertStringContainsString('headers.X-Request-ID: [volatile]', $output);
        $this->assertStringContainsString('headers.Accept: text/html', $output);
        $this->assertStringContainsString('uri: /orders', $output);
    }

    public function testSnapshotMasksThroughTheDocumentTypesIndex(): void
    {
        $record = self::requestRecord('req_a1', 'unused.json');
        unset($record['schemaUrl']);
        $log = ['types' => ['request' => 'request.json'], 'log' => [$record]];

        $output = (new TreeRenderer(new RenderConfig(true, 0.0, 5, snapshot: true, schemaDir: __DIR__ . '/Fake/schemas')))->renderTree($log);

        $this->assertStringContainsString('requestId: [volatile]', $output);
    }

    /** A null value is the same on every run; masking it would turn a success into a failure. */
    public function testSnapshotKeepsANullVolatileErrorFromMarkingTheCloseFailed(): void
    {
        $renderer = new TreeRenderer(new RenderConfig(true, 0.0, 5, snapshot: true, schemaDir: __DIR__ . '/Fake/schemas'));
        $job = static fn (array $close): array => ['log' => [self::openEntry('job_1', 'job', ['name' => 'import'], [], ['id' => 'done_1', 'type' => 'job_done', 'schemaUrl' => 'https://example.com/schemas/job_done.json', 'context' => $close])]];

        $succeeded = $renderer->renderTree($job(['status' => 'ok', 'error' => null]));
        $failed = $renderer->renderTree($job(['status' => 'failed', 'error' => 'timeout after 3021ms']));

        $this->assertStringNotContainsString('Failed', $succeeded);
        $this->assertStringNotContainsString('[volatile]', $succeeded);
        $this->assertStringContainsString('Failed', $failed);
        $this->assertStringContainsString('error: [volatile]', $failed);
    }

    public function testSnapshotKeepsValuesWhoseSchemaIsNotFound(): void
    {
        $renderer = new TreeRenderer(new RenderConfig(true, 0.0, 5, snapshot: true, schemaDir: __DIR__ . '/Fake/schemas'));

        $this->assertStringContainsString('requestId: req_a1', $renderer->renderTree(self::requestLog('req_a1', 'missing.json')));
    }

    public function testSnapshotKeepsValuesWhoseSchemaUrlResolvesToTheDirectory(): void
    {
        $renderer = new TreeRenderer(new RenderConfig(true, 0.0, 5, snapshot: true, schemaDir: __DIR__ . '/Fake/schemas'));
        $notices = [];
        set_error_handler(static function (int $errno, string $message) use (&$notices): bool {
            $notices[] = $message;

            return true;
        });

        try {
            $output = $renderer->renderTree(self::requestLog('req_a1', ''));
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $notices);
        $this->assertStringContainsString('requestId: req_a1', $output);
    }

    public function testSnapshotWithoutSchemaDirKeepsVolatileValues(): void
    {
        $output = (new TreeRenderer(new RenderConfig(true, 0.0, 5, snapshot: true)))->renderTree(self::requestLog('req_a1'));

        $this->assertStringContainsString('requestId: req_a1', $output);
    }

    public function testSchemaDirRequiresSnapshot(): void
    {
        $this->expectException(SchemaDirWithoutSnapshot::class);

        new RenderConfig(true, 0.0, 5, schemaDir: __DIR__ . '/Fake/schemas');
    }

    public function testSchemaDirMustExist(): void
    {
        $this->expectException(SchemaDirNotFound::class);

        new RenderConfig(true, 0.0, 5, snapshot: true, schemaDir: __DIR__ . '/Fake/no-such-dir');
    }

    /** @return array<string, mixed> */
    private static function nestedLog(float $innerTime = 0.0): array
    {
        return [
            'log' => [
                self::openEntry('a', 'outer', ['k' => 'v'], [
                    self::openEntry('b', 'middle', [], [
                        self::eventEntry('c', 'inner', ['executionTime' => $innerTime]),
                    ], self::closeEntry('cb', 'middle_done')),
                    self::eventEntry('d', 'quick', ['executionTime' => 0.0]),
                ], self::closeEntry('ca', 'outer_done')),
            ],
        ];
    }

    public function testAsciiCharset(): void
    {
        $compact = (new TreeRenderer(new RenderConfig(false, 0.0, 5, charset: 'ascii')))->renderTree(self::nestedLog());

        $this->assertSame(<<<'TREE'
outer k=v
+-- middle
|   +-- inner [event]
|   \-- middle_done
+-- quick [event]
\-- outer_done
TREE, $compact);
    }

    public function testAsciiCharsetInFullModeWithProfile(): void
    {
        $logData = ['log' => [self::openEntry('a', 'op', ['k' => 'v'], [], self::closeEntry('ca', 'op_done', [], ['wallTime' => 0.01]))]];

        $full = (new TreeRenderer(new RenderConfig(true, 0.0, 5, charset: 'ascii')))->renderTree($logData);

        $this->assertSame(<<<'TREE'
op k=v
+-- k: v
\-- close op_done
    \-- profile
       \-- wallTime: 0.01
TREE, $full);
    }

    public function testUnknownCharsetIsAnError(): void
    {
        $this->expectException(UnknownCharset::class);
        $this->expectExceptionMessage('box');

        new RenderConfig(false, 0.0, 5, charset: 'box');
    }

    public function testNegativeMaxDepthIsAnError(): void
    {
        $this->expectException(NegativeMaxDepth::class);
        $this->expectExceptionMessage('-1');

        new RenderConfig(false, 0.0, 5, maxDepth: -1);
    }

    public function testMaxDepthOneFoldsTheChildrenOfTopLevelNodes(): void
    {
        $result = (new TreeRenderer(new RenderConfig(false, 0.0, 5, maxDepth: 1)))->renderTree(self::nestedLog());

        $this->assertSame(<<<'TREE'
outer k=v
├── ... (+2 children)
└── outer_done
TREE, $result);
    }

    public function testMaxDepthFoldsBelowTheLastLevel(): void
    {
        $result = (new TreeRenderer(new RenderConfig(false, 0.0, 5, maxDepth: 2)))->renderTree(self::nestedLog());

        $this->assertSame(<<<'TREE'
outer k=v
├── middle
│   ├── ... (+1 child)
│   └── middle_done
├── quick [event]
└── outer_done
TREE, $result);
    }

    public function testMaxDepthFoldIsTheLastBranchOfAnUnclosedNode(): void
    {
        $logData = ['log' => [self::openEntry('a', 'op', ['k' => 'v'], [self::eventEntry('e', 'step')])]];

        $result = (new TreeRenderer(new RenderConfig(false, 0.0, 5, charset: 'ascii', maxDepth: 1)))->renderTree($logData);

        $this->assertSame(<<<'TREE'
op k=v : unclosed
\-- ... (+1 child)
TREE, $result);
    }

    public function testMaxDepthInFullModeKeepsTheNodeLeavesAndClose(): void
    {
        $result = (new TreeRenderer(new RenderConfig(true, 0.0, 5, maxDepth: 1)))->renderTree(self::nestedLog());

        $this->assertSame(<<<'TREE'
outer k=v
├── k: v
├── ... (+2 children)
└── close outer_done
TREE, $result);
    }

    public function testMaxDepthFoldsOnlyTheChildrenThatMeetTheThreshold(): void
    {
        $result = (new TreeRenderer(new RenderConfig(false, 0.5, 5, maxDepth: 1)))->renderTree(self::nestedLog(0.6));

        $this->assertSame(<<<'TREE'
outer k=v
├── ... (+1 child)
└── outer_done
TREE, $result);
    }
}
