<?php

declare(strict_types=1);

namespace Koriym\SemanticLogger;

use PHPUnit\Framework\TestCase;

final class OpenEntryTest extends TestCase
{
    public function testRootEntryHasNoParentId(): void
    {
        $entry = new OpenEntry(
            'simple_entry_1',
            'simple_entry',
            'https://example.com/simple.json',
            ['message' => 'hello', 'value' => 42],
        );

        $this->assertSame('simple_entry_1', $entry->id);
        $this->assertSame('simple_entry', $entry->type);
        $this->assertSame('https://example.com/simple.json', $entry->schemaUrl);
        $this->assertSame('hello', $entry->context['message']);
        $this->assertSame(42, $entry->context['value']);
        $this->assertNull($entry->parentId);
    }

    public function testNestedEntryKeepsParentId(): void
    {
        $child = new OpenEntry(
            'child_entry_1',
            'child_entry',
            'https://example.com/child.json',
            ['which' => 1],
            'parent_entry_1',
        );

        $this->assertSame('parent_entry_1', $child->parentId);
    }
}
