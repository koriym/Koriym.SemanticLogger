<?php

declare(strict_types=1);

namespace Koriym\SemanticLogger;

use Override;
use PHPUnit\Framework\TestCase;

use function chmod;
use function file_put_contents;
use function is_readable;
use function mkdir;
use function realpath;
use function rmdir;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

final class SchemaResolverTest extends TestCase
{
    private string $schemaDirectory = '';
    private string $schemaFile = '';

    #[Override]
    protected function setUp(): void
    {
        $this->schemaDirectory = sys_get_temp_dir() . '/schema-resolver-' . uniqid('', true);
        $this->schemaFile = $this->schemaDirectory . '/complex_query.json';
        mkdir($this->schemaDirectory);
        file_put_contents($this->schemaFile, '{"type":"object"}');
    }

    #[Override]
    protected function tearDown(): void
    {
        unlink($this->schemaFile);
        rmdir($this->schemaDirectory);
    }

    public function testRecordSchemaKeywordIsReadAsItsSchemaUrl(): void
    {
        $violations = [];
        $record = (object) ['$schema' => 'https://example.com/schemas/a.json'];

        $url = (new SchemaResolver())->resolveSchemaUrl($record, 'a', [], 'point', 'log[0]', $violations);

        $this->assertSame('https://example.com/schemas/a.json', $url);
        $this->assertSame([], $violations);
    }

    public function testHyphenatedComplexQueryUrlResolvesToTheUnderscoredFile(): void
    {
        $path = (new SchemaResolver())->resolveSchemaPath('https://example.com/schemas/complex-query.json', $this->schemaDirectory);

        $this->assertSame(realpath($this->schemaFile), $path);
    }

    public function testComplexQueryUrlWithoutALocalFileIsUnresolved(): void
    {
        unlink($this->schemaFile);
        try {
            $path = (new SchemaResolver())->resolveSchemaPath('https://example.com/schemas/complex-query.json', $this->schemaDirectory);
        } finally {
            file_put_contents($this->schemaFile, '{"type":"object"}');
        }

        $this->assertNull($path);
    }

    public function testUnreadableSchemaFileIsAViolation(): void
    {
        chmod($this->schemaFile, 0);
        if (is_readable($this->schemaFile)) {
            $this->markTestSkipped('File permissions are not enforced for this user.');
        }

        $violations = [];
        $schema = @(new SchemaResolver())->loadSchema($this->schemaFile, 'point', 'log[0]', $violations);

        $this->assertNull($schema);
        $this->assertSame(["point log[0]: cannot read schema file: {$this->schemaFile}"], $violations);
    }
}
