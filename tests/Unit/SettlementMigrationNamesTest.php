<?php

namespace Tests\Unit;

use Illuminate\Support\Str;
use PHPUnit\Framework\TestCase;

class SettlementMigrationNamesTest extends TestCase
{
    /** Laravel menurunkan nama class dari nama file; nama kembar membuat "migrate" mati di database baru. */
    public function test_every_migration_has_a_unique_class_that_matches_its_file_name(): void
    {
        $classes = [];
        foreach (glob(__DIR__ . '/../../database/migrations/*.php') as $file) {
            preg_match('/^class (\w+)/m', file_get_contents($file), $match);
            $expected = Str::studly(implode('_', array_slice(explode('_', basename($file, '.php')), 4)));

            $this->assertSame($expected, $match[1] ?? null, basename($file));
            $classes[] = $match[1];
        }

        $this->assertSame([], array_diff_assoc($classes, array_unique($classes)));
    }
}
