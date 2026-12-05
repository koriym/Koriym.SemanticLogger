<?php

declare(strict_types=1);

namespace Koriym\SemanticLogger;

use PHPUnit\Framework\TestCase;

use function class_implements;

final class TopLevelAwareTest extends TestCase
{
    public function testFreshLoggerIsTopLevel(): void
    {
        $this->assertTrue((new SemanticLogger())->isTopLevel());
    }

    public function testNestedScopesAreNotTopLevelUntilTheOutermostCloses(): void
    {
        $logger = new SemanticLogger();
        $outer = $logger->open(new FakeContext('outer'));
        $this->assertFalse($logger->isTopLevel());

        $inner = $logger->open(new FakeContext('inner'));
        $logger->close(new FakeContext('inner done'), $inner);
        $this->assertFalse($logger->isTopLevel());

        $logger->close(new FakeContext('outer done'), $outer);
        $this->assertTrue($logger->isTopLevel());
    }

    public function testRejectedCloseLeavesTheScopeOpen(): void
    {
        $logger = new SemanticLogger();
        $outer = $logger->open(new FakeContext('outer'));
        $inner = $logger->open(new FakeContext('inner'));

        // Two closes would bring an external depth counter to zero.
        $logger->close(new FakeContext('out of order'), $outer);
        $logger->close(new FakeContext('inner done'), $inner);
        $this->assertFalse($logger->isTopLevel());

        $logger->close(new FakeContext('outer done'), $outer);
        $this->assertTrue($logger->isTopLevel());
    }

    public function testCloseWithoutOpenStaysTopLevel(): void
    {
        $logger = new SemanticLogger();
        $logger->close(new FakeContext('stray'), 'example_event_1');

        $this->assertTrue($logger->isTopLevel());
    }

    public function testFlushWithAnUnclosedScopeResetsToTopLevel(): void
    {
        $logger = new SemanticLogger();
        $logger->open(new FakeContext('unclosed'));

        $logger->flush();

        $this->assertTrue($logger->isTopLevel());
    }

    public function testUnrecordedOpenPastTheLimitIsNotTopLevelUntilClosed(): void
    {
        $logger = new SemanticLogger(1);
        $logger->event(new FakeContext('fills the limit'));
        $unrecorded = $logger->open(new FakeContext('unrecorded'));
        $this->assertFalse($logger->isTopLevel());

        $logger->close(new FakeContext('unrecorded done'), $unrecorded);
        $this->assertTrue($logger->isTopLevel());
    }

    public function testUnrecordedOpenPastTheLimitIsResetByFlush(): void
    {
        $logger = new SemanticLogger(1);
        $logger->event(new FakeContext('fills the limit'));
        $logger->open(new FakeContext('unrecorded'));

        $logger->flush();

        $this->assertTrue($logger->isTopLevel());
    }

    public function testDevSemanticLoggerDelegatesToTheInnerLogger(): void
    {
        $logger = new DevSemanticLogger(new SemanticLogger());
        $this->assertTrue($logger->isTopLevel());

        $outer = $logger->open(new FakeContext('outer'));
        $inner = $logger->open(new FakeContext('inner'));
        $logger->close(new FakeContext('out of order'), $outer);
        $logger->close(new FakeContext('inner done'), $inner);
        $this->assertFalse($logger->isTopLevel());

        $logger->close(new FakeContext('outer done'), $outer);
        $this->assertTrue($logger->isTopLevel());
    }

    public function testDevSemanticLoggerTracksItsOwnOpensOverAnUnawareInnerLogger(): void
    {
        $logger = new DevSemanticLogger(new NullSemanticLogger());
        $id = $logger->open(new FakeContext('open'));
        $this->assertFalse($logger->isTopLevel());

        $logger->close(new FakeContext('done'), $id);
        $this->assertTrue($logger->isTopLevel());
    }

    public function testNullSemanticLoggerIsNotTopLevelAware(): void
    {
        $this->assertArrayNotHasKey(TopLevelAwareInterface::class, class_implements(NullSemanticLogger::class));
    }
}
