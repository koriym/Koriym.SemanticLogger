<?php

declare(strict_types=1);

namespace Koriym\SemanticLogger\Stree;

use JsonException;
use Koriym\SemanticLogger\Stree\Exception\OptionValueMissing;
use Koriym\SemanticLogger\Stree\Exception\SnapshotWithJson;
use Koriym\SemanticLogger\Stree\Exception\SnapshotWithThreshold;
use ReflectionClass;
use RuntimeException;

use function array_slice;
use function count;
use function file_exists;
use function file_get_contents;
use function fprintf;
use function is_array;
use function is_numeric;
use function is_readable;
use function is_string;
use function json_decode;
use function json_encode;
use function ltrim;
use function preg_match;
use function sprintf;
use function str_ends_with;
use function str_starts_with;
use function stream_get_contents;
use function strlen;
use function substr;

use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_UNICODE;
use const STDERR;
use const STDOUT;

/** @internal */
final class StreeCommand
{
    private const DEFAULT_MAX_LINES = 5;

    /** @param resource|null $stdin Piped standard input; null when stdin is a terminal */
    public function __construct(
        private readonly FormatterRegistry $formatters = new FormatterRegistry(),
        private readonly mixed $stdin = null,
    ) {
    }

    /** @param string[] $argv */
    public function __invoke(array $argv): int
    {
        try {
            return $this->run($this->parseOptions($argv));
        } catch (RuntimeException $e) {
            $name = (new ReflectionClass($e))->getShortName();
            fprintf(STDERR, "Error: %s\n", $e->getMessage() === '' ? $name : $name . ': ' . $e->getMessage());

            return 1;
        }
    }

    /** @param array<string, mixed> $options */
    private function run(array $options): int
    {
        if (isset($options['help'])) {
            $this->showHelp();

            return 0;
        }

        $file = $this->stringOption($options, 'file') ?? ($this->stdin === null ? null : '-');
        if ($file === null) {
            fprintf(STDERR, "Error: Log file required\n");
            $this->showUsage();

            return 1;
        }

        $config = $this->renderConfig($options);
        $content = $file === '-' ? $this->readStdin() : $this->readLogFile($file);
        echo (isset($options['json']) ? $this->prettyJson($content, $config) : $this->tree($content, $file, $config)) . "\n";

        return 0;
    }

    /** @param array<string, mixed> $options */
    private function renderConfig(array $options): RenderConfig
    {
        /** @var mixed $threshold */
        $threshold = $options['threshold'] ?? 0.0;
        $threshold = is_numeric($threshold) ? (float) $threshold : 0.0;
        if (isset($options['snapshot'], $options['threshold'])) {
            throw new SnapshotWithThreshold($threshold);
        }

        /** @var mixed $lines */
        $lines = $options['lines'] ?? self::DEFAULT_MAX_LINES;
        $level = $this->stringOption($options, 'level') ?? '0';
        if (preg_match('/^\d+$/', $level) !== 1) {
            throw new RuntimeException(sprintf('--level must be a non-negative integer, got: %s', $level));
        }

        return new RenderConfig(
            (bool) ($options['full'] ?? false),
            $threshold,
            is_numeric($lines) ? (int) $lines : self::DEFAULT_MAX_LINES,
            (bool) ($options['values'] ?? false),
            $this->formatters,
            (bool) ($options['snapshot'] ?? false),
            $this->stringOption($options, 'schema-dir'),
            $this->stringOption($options, 'charset') ?? 'unicode',
            (int) $level,
        );
    }

    private function prettyJson(string $content, RenderConfig $config): string
    {
        if ($config->snapshot) {
            throw new SnapshotWithJson();
        }

        // Decoded as objects so `{}` is not re-encoded as `[]`.
        return json_encode($this->decodeLog($content, false), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private function tree(string $content, string $file, RenderConfig $config): string
    {
        $logData = $this->decodeLog($content, true);
        // An associative decode turns `[]` into the same empty array as `{}`, so the root is read from the text.
        if (! str_starts_with(ltrim($content), '{') || ! is_array($logData)) {
            throw new RuntimeException(sprintf('Invalid log data in %s: expected a JSON object', $file));
        }

        return (new TreeRenderer($config))->renderTree($logData);
    }

    /**
     * @param string[] $argv
     *
     * @return array<string, mixed>
     */
    private function parseOptions(array $argv): array
    {
        $options = [];
        $args = array_slice($argv, 1); // Remove script name

        for ($i = 0; $i < count($args); $i++) {
            $arg = $args[$i];
            $result = $this->parseArgument($arg, $args, $i);

            if ($result['consumed']) {
                /** @var int $index */
                $index = $result['index'];
                $i = $index;
            }

            if (isset($result['option'])) {
                /** @var array<string, mixed> $option */
                $option = $result['option'];
                $options = $this->mergeOptions($options, $option);
            }
        }

        return $options;
    }

    /**
     * @param string[] $args
     *
     * @return array<string, mixed>
     *
     * @SuppressWarnings(PHPMD)
     */
    private function parseArgument(string $arg, array $args, int $index): array
    {
        // Handle simple flags
        $simpleFlags = ['--help' => 'help', '-h' => 'help', '--full' => 'full', '-f' => 'full', '--json' => 'json', '--values' => 'values', '-V' => 'values', '--snapshot' => 'snapshot'];
        if (isset($simpleFlags[$arg])) {
            return ['option' => [$simpleFlags[$arg] => true], 'consumed' => false, 'index' => $index];
        }

        if ($arg === '--threshold' || $arg === '-t') {
            return $this->parseThresholdOption($args, $index);
        }

        if ($arg === '--lines' || $arg === '-l') {
            return $this->parseLinesOption($args, $index);
        }

        $stringOptions = ['--schema-dir' => 'schema-dir', '--charset' => 'charset', '--level' => 'level', '-L' => 'level'];
        if (isset($stringOptions[$arg])) {
            if (! isset($args[$index + 1])) {
                throw new OptionValueMissing($arg);
            }

            return ['option' => [$stringOptions[$arg] => $args[$index + 1]], 'consumed' => true, 'index' => $index + 1];
        }

        foreach (['schema-dir', 'charset', 'level'] as $name) {
            if (str_starts_with($arg, '--' . $name . '=')) {
                return ['option' => [$name => substr($arg, strlen($name) + 3)], 'consumed' => false, 'index' => $index];
            }
        }

        // Handle assignment format
        if (str_starts_with($arg, '--threshold=')) {
            return $this->parseThresholdAssignment($arg);
        }

        if (str_starts_with($arg, '--lines=')) {
            return $this->parseLinesAssignment($arg);
        }

        // Handle log file; `-` is stdin
        if ($arg === '-' || $arg[0] !== '-') {
            return ['option' => ['file' => $arg], 'consumed' => false, 'index' => $index];
        }

        // Unknown option
        throw new RuntimeException(sprintf('Unknown option: %s', $arg));
    }

    private function parseThreshold(string $value): float
    {
        $threshold = $this->parseThresholdValue($value);

        if ($threshold < 0) {
            throw new RuntimeException('--threshold must be 0 or greater');
        }

        return $threshold;
    }

    private function parseThresholdValue(string $value): float
    {
        if (str_ends_with($value, 'ms')) {
            return $this->parseNumericPortion(substr($value, 0, -2), $value) / 1000.0;
        }

        if (str_ends_with($value, 's')) {
            return $this->parseNumericPortion(substr($value, 0, -1), $value);
        }

        return $this->parseNumericPortion($value, $value);
    }

    private function parseNumericPortion(string $numericValue, string $original): float
    {
        if (! is_numeric($numericValue)) {
            throw new RuntimeException(sprintf('Invalid threshold format: %s (expected: 10ms, 0.5s)', $original));
        }

        return (float) $numericValue;
    }

    /** @param array<string, mixed> $options */
    private function stringOption(array $options, string $name): string|null
    {
        /** @var mixed $value */
        $value = $options[$name] ?? null;

        return is_string($value) ? $value : null;
    }

    private function readLogFile(string $file): string
    {
        if (! file_exists($file)) {
            throw new RuntimeException(sprintf('Log file not found: %s', $file));
        }

        if (! is_readable($file)) {
            throw new RuntimeException(sprintf('Log file not readable: %s', $file));
        }

        $content = file_get_contents($file);
        if ($content === false) {
            throw new RuntimeException(sprintf('Failed to read log file: %s', $file)); // @codeCoverageIgnore
        }

        return $content;
    }

    private function readStdin(): string
    {
        $content = $this->stdin === null ? '' : stream_get_contents($this->stdin);
        if ($content === false || $content === '') {
            throw new RuntimeException('No log data on stdin');
        }

        return $content;
    }

    private function decodeLog(string $content, bool $associative): mixed
    {
        try {
            return json_decode($content, $associative, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException(sprintf('Invalid JSON in log file: %s', $e->getMessage()));
        }
    }

    /**
     * @param string[] $args
     *
     * @return array<string, mixed>
     */
    private function parseThresholdOption(array $args, int $index): array
    {
        if (! isset($args[$index + 1])) {
            throw new RuntimeException('--threshold requires a value');
        }

        $value = $args[$index + 1];
        $threshold = $this->parseThreshold($value);

        return ['option' => ['threshold' => $threshold], 'consumed' => true, 'index' => $index + 1];
    }

    /** @return array<string, mixed> */
    private function parseThresholdAssignment(string $arg): array
    {
        $value = substr($arg, 12);
        $threshold = $this->parseThreshold($value);

        return ['option' => ['threshold' => $threshold], 'consumed' => false, 'index' => 0];
    }

    /**
     * @param string[] $args
     *
     * @return array<string, mixed>
     */
    private function parseLinesOption(array $args, int $index): array
    {
        if (! isset($args[$index + 1])) {
            throw new RuntimeException('--lines requires a value');
        }

        $linesValue = $args[$index + 1];
        if (! is_numeric($linesValue)) {
            throw new RuntimeException(sprintf('--lines must be a number, got: %s', $linesValue));
        }

        $lines = (int) $linesValue;
        if ($lines < 0) {
            throw new RuntimeException('--lines must be 0 or greater (0 = no limit)');
        }

        return ['option' => ['lines' => $lines], 'consumed' => true, 'index' => $index + 1];
    }

    /** @return array<string, mixed> */
    private function parseLinesAssignment(string $arg): array
    {
        $value = substr($arg, 8);
        if (! is_numeric($value)) {
            throw new RuntimeException(sprintf('--lines must be a number, got: %s', $value));
        }

        $lines = (int) $value;
        if ($lines < 0) {
            throw new RuntimeException('--lines must be 0 or greater (0 = no limit)');
        }

        return ['option' => ['lines' => $lines], 'consumed' => false, 'index' => 0];
    }

    /**
     * @param array<string, mixed> $existing
     * @param array<string, mixed> $new
     *
     * @return array<string, mixed>
     *
     * @psalm-suppress MixedAssignment
     */
    private function mergeOptions(array $existing, array $new): array
    {
        foreach ($new as $key => $value) {
            $existing[$key] = $value;
        }

        return $existing;
    }

    /** @codeCoverageIgnore */
    private function showUsage(): void
    {
        fprintf(STDERR, "Usage: stree [OPTIONS] <logfile.json | ->\n");
    }

    /** @codeCoverageIgnore */
    private function showHelp(): void
    {
        $help = <<<'HELP'
stree - Semantic Tree Visualizer for SemanticLogger

USAGE:
    stree [OPTIONS] <logfile.json>
    ... | stree [OPTIONS] [-]

ARGUMENTS:
    <logfile.json>    Path to SemanticLogger JSON output file; `-` or no
                      argument with piped input reads standard input

OPTIONS:
    -t, --threshold=T Time threshold filter (e.g., 10ms, 0.5s)
    -l, --lines=N     Lines shown of a multi-line value in --full (default: 5, 0 = no limit)
    -f, --full        Show full tree with all context keys as leaves
    -L, --level=N     Levels shown, top level being 1; deeper children are folded
                      into a count (default: 0 = all)
    --charset=CS      Branch glyphs: unicode (default) or ascii (+--, \--, |)
    -V, --values      Opt-in flag consulted by registered formatters to show values
    --snapshot        Omit per-run values (execution times, close profiles) for snapshot tests;
                      cannot be combined with --threshold or --json
    --schema-dir=DIR  With --snapshot, render values the context schemas in DIR mark
                      "x-volatile": true as [volatile]
    --json            Pass through raw JSON (pretty-printed)
    -h, --help        Display this help message

EXAMPLES:
    stree debug.json                          # Compact tree
    stree --full debug.json                   # Full tree with all context keys
    stree --threshold=10ms slow.json          # Show only operations > 10ms
    stree -L 2 --charset=ascii debug.json     # Two levels, ASCII branches
    cat debug.json | stree                    # Read the log from a pipe
    stree --snapshot --full debug.json        # Same output on every run of the same operation
    stree --snapshot --schema-dir=schemas debug.json  # Also mask x-volatile context values
    stree --json debug.json                   # Pretty-print JSON passthrough

HELP;
        fprintf(STDOUT, "%s\n", $help);
    }
}
