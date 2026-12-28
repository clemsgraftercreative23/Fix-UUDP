<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class RawQueryGuardTest extends TestCase
{
    // DB::select(DB::raw()) is a TypeError on Laravel 10+; request values go through bindings.
    public function test_controllers_do_not_reintroduce_unsafe_raw_queries()
    {
        $call = 'DB::(?:select|statement|insert|update|delete)\(\s*';
        $found = [];

        foreach (glob(__DIR__.'/../../app/Http/Controllers/*.php') as $file) {
            foreach (file($file) as $i => $line) {
                if (preg_match('#^\s*(//|\*)#', $line)) {
                    continue;
                }
                if (preg_match('/'.$call.'\\\\?DB::raw\(/', $line) || preg_match('/'.$call.'"[^"]*\$request->/', $line)) {
                    $found[] = basename($file).':'.($i + 1);
                }
            }
        }

        $this->assertSame([], $found);
    }
}
