<?php

namespace Tests\Unit;

use App\Support\MonthRange;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class MonthRangeTest extends TestCase
{
    #[DataProvider('ranges')]
    public function test_covers_the_whole_month($first, $last, $year, $expected)
    {
        $this->assertSame($expected, MonthRange::between($first, $last, $year));
    }

    public static function ranges()
    {
        return [
            '31 hari' => [1, 1, 2026, ['2026-01-01 00:00:00', '2026-01-31 23:59:59']],
            'Februari' => ['02', '02', 2026, ['2026-02-01 00:00:00', '2026-02-28 23:59:59']],
            'Februari kabisat' => [2, 2, 2028, ['2028-02-01 00:00:00', '2028-02-29 23:59:59']],
            'beberapa bulan' => ['1', '12', 2026, ['2026-01-01 00:00:00', '2026-12-31 23:59:59']],
        ];
    }
}
