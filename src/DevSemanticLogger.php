<?php

declare(strict_types=1);

namespace Koriym\SemanticLogger;

use Koriym\SemanticLogger\Profiler\OperationProfile;
use Koriym\SemanticLogger\Profiler\PhpProfile;
use Koriym\SemanticLogger\Profiler\XdebugTrace;
use Koriym\SemanticLogger\Profiler\XHProfResult;
use Override;

use function array_pop;
use function count;
use function end;
use function uniqid;

/**
 * @psalm-import-type LogRecordList from Types
 * @psalm-import-type OperationProfilesById from Types
 * @psalm-import-type SchemaLinks from Types
 * @psalm-import-type WallTimesByOperationId from Types
 * @psalm-import-type XdebugSegmentsByOperationId from Types
 * @psalm-import-type XhprofSegmentsByOperationId from Types
 */
final class DevSemanticLogger implements SemanticLoggerInterface, TopLevelAwareInterface
{
    /** Operations profiled per session. Later opens pass through unprofiled, so the wrapper's state stays bounded. */
    private const MAX_PROFILED = SemanticLogger::DEFAULT_MAX_RECORDS;

    /** @var array<string, PhpProfile> */
    private array $startedPhp = [];

    /** @var WallTimesByOperationId */
    private array $wallTimes = [];

    /** @var XdebugSegmentsByOperationId */
    private array $xdebugSegments = [];

    /** @var XhprofSegmentsByOperationId */
    private array $xhprofSegments = [];

    /** @var list<string> Profiled opens that are still open. */
    private array $openStack = [];

    /** Unprofiled opens that are still open: counted, never kept. They always sit above every profiled one. */
    private int $unprofiledDepth = 0;
    private XdebugTrace|null $activeXdebug = null;
    private XHProfResult|null $activeXhprof = null;

    public function __construct(
        private readonly SemanticLoggerInterface $inner,
    ) {
    }

    #[Override]
    public function open(AbstractContext $context): string
    {
        if (count($this->xdebugSegments) >= self::MAX_PROFILED) {
            $id = $this->inner->open($context);
            $this->unprofiledDepth++;

            return $id;
        }

        // Stop the parent's current segment first, then call inner->open
        // OUTSIDE any active segment so logger/inner bookkeeping is not
        // attributed to either parent or child. Only after that do we start
        // the child's fresh segment.
        $this->stopAndAttachToCurrent();

        $id = $this->inner->open($context);

        $this->openStack[] = $id;
        $this->startedPhp[$id] = PhpProfile::start();
        $this->xdebugSegments[$id] = [];
        $this->xhprofSegments[$id] = [];
        $this->startNewSegment();

        return $id;
    }

    #[Override]
    public function close(AbstractContext $context, string $openId): void
    {
        $profiled = $this->unprofiledDepth === 0 && end($this->openStack) === $openId;

        if ($profiled) {
            // Stop the being's final segment and capture wallTime BEFORE
            // inner->close runs, so none of the logger plumbing (inner->close,
            // xdebug_stop_trace teardown, json writes, etc.) pollutes this
            // being's profile.
            $this->stopAndAttachTo($openId);
            $this->wallTimes[$openId] = $this->startedPhp[$openId]->stop()->wallTime;
            unset($this->startedPhp[$openId]);
            array_pop($this->openStack);
        }

        if ($this->unprofiledDepth > 0 && ! isset($this->startedPhp[$openId])) {
            $this->unprofiledDepth--;
        }

        $this->inner->close($context, $openId);

        // Returning to a parent operation: resume profiling under the parent.
        if ($profiled && $this->openStack !== []) {
            $this->startNewSegment();
        }
    }

    #[Override]
    public function event(AbstractContext $context): void
    {
        $this->inner->event($context);
    }

    /** Falls back to the opens this wrapper tracked when the inner logger cannot tell. */
    #[Override]
    public function isTopLevel(): bool
    {
        if ($this->inner instanceof TopLevelAwareInterface) {
            return $this->inner->isTopLevel();
        }

        return $this->openStack === [] && $this->unprofiledDepth === 0;
    }

    /** @param SchemaLinks $links */
    #[Override]
    public function flush(array $links = []): LogJson
    {
        try {
            $logJson = $this->inner->flush($links);

            $operations = [];
            foreach ($this->wallTimes as $id => $wallTime) {
                $profile = new OperationProfile(
                    wallTime: $wallTime,
                    xdebugTrace: $this->xdebugSegments[$id] ?? [],
                    xhprofProfile: $this->xhprofSegments[$id] ?? [],
                );

                if (! $profile->hasProfilerData()) {
                    continue;
                }

                $operations[$id] = $profile;
            }

            return new LogJson(
                $logJson->schemaUrl,
                $this->attachProfiles($logJson->records, $operations),
                $logJson->links,
            );
        } finally {
            // Best-effort cleanup: stop anything still running so it does not
            // leak into the next request. Xdebug/XHProf can be start/stop'd
            // repeatedly, but leaving either active would break the next run.
            if ($this->activeXdebug !== null) {
                $this->activeXdebug->stop();
            }

            if ($this->activeXhprof !== null) {
                $this->activeXhprof->stop(uniqid('dev_flush_', true));
            }

            $this->startedPhp = [];
            $this->wallTimes = [];
            $this->xdebugSegments = [];
            $this->xhprofSegments = [];
            $this->openStack = [];
            $this->activeXdebug = null;
            $this->activeXhprof = null;
            $this->unprofiledDepth = 0;
        }
    }

    /**
     * @param LogRecordList         $records
     * @param OperationProfilesById $operations
     *
     * @return LogRecordList
     */
    private function attachProfiles(array $records, array $operations): array
    {
        $result = [];
        foreach ($records as $record) {
            if (! $record instanceof CloseEntry) {
                $result[] = $record;

                continue;
            }

            $profile = $operations[$record->openId] ?? null;
            $result[] = $profile === null ? $record : $record->withProfile($profile);
        }

        return $result;
    }

    private function startNewSegment(): void
    {
        $this->activeXdebug = XdebugTrace::start();
        $this->activeXhprof = XHProfResult::start();
    }

    private function stopAndAttachToCurrent(): void
    {
        $currentId = end($this->openStack);
        if ($currentId === false) {
            return;
        }

        $this->stopAndAttachTo($currentId);
    }

    private function stopAndAttachTo(string $openId): void
    {
        if ($this->activeXdebug !== null) {
            $this->xdebugSegments[$openId][] = $this->activeXdebug->stop();
            $this->activeXdebug = null;
        }

        if ($this->activeXhprof !== null) {
            // XHProfResult::stop hashes this string into the output filename;
            // segments within the same second would otherwise collide.
            $this->xhprofSegments[$openId][] = $this->activeXhprof->stop(uniqid($openId . '_', true));
            $this->activeXhprof = null;
        }
    }
}
