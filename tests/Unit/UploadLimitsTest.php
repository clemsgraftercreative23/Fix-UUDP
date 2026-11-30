<?php

namespace Tests\Unit;

use App\Support\UploadLimits;
use PHPUnit\Framework\TestCase;

class UploadLimitsTest extends TestCase
{
    public function testParsesPhpIniShorthand()
    {
        $this->assertSame(8388608, UploadLimits::iniBytes('8M'));
        $this->assertSame(52428800, UploadLimits::iniBytes('50M'));
        $this->assertSame(1073741824, UploadLimits::iniBytes('1G'));
        $this->assertSame(524288, UploadLimits::iniBytes('512K'));
        $this->assertSame(1000, UploadLimits::iniBytes('1000'));
    }

    public function testZeroAndMinusOneMeanUnlimited()
    {
        $this->assertSame(0, UploadLimits::iniBytes('0'));
        $this->assertSame(0, UploadLimits::iniBytes('-1'));
        $this->assertSame(0, UploadLimits::iniBytes(''));
    }

    public function testSafeBudgetLeavesRoomForFormFields()
    {
        $old = ini_get('post_max_size');
        ini_set('post_max_size', '8M');
        $this->assertSame(8388608 - 1048576, UploadLimits::safePostBytes());
        ini_restore('post_max_size');
    }
}
