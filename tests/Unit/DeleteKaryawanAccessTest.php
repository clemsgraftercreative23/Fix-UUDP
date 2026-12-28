<?php

namespace Tests\Unit;

use App\Http\Controllers\KaryawanController;
use App\User;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class DeleteKaryawanAccessTest extends TestCase
{
    public function test_non_admin_cannot_delete_an_employee()
    {
        $this->actingAs((new User)->forceFill(['id' => 1, 'jabatan' => 'Finance']));

        try {
            (new KaryawanController)->deleteKaryawan(new Request(['id_delete' => 2]));
            $this->fail('Expected a 403.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
    }
}
