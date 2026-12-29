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
        // post_max_size tidak bisa diubah lewat ini_set(), jadi pakai nilai server yang sedang jalan.
        $this->assertSame(UploadLimits::postMaxBytes() - 1048576, UploadLimits::safePostBytes());
    }
}
