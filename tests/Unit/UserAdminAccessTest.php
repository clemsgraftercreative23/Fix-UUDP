<?php

namespace Tests\Unit;

use App\Http\Controllers\KaryawanController;
use App\Http\Middleware\VerifyCsrfToken;
use App\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\PresenceVerifierInterface;
use Mockery;
use Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class UserAdminAccessTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => str_repeat('a', 32), 'session.driver' => 'array']);
        $this->withoutMiddleware(VerifyCsrfToken::class);
        $this->actingAs((new User)->forceFill(['id' => 1, 'jabatan' => 'Finance']));
    }

    #[DataProvider('adminOnlyRequests')]
    public function test_non_admin_is_blocked($method, $uri)
    {
        $this->call($method, $uri, ['id' => 2, 'hidden_id' => 1, 'id_delete' => 2, 'jabatan' => 'superadmin'])
            ->assertStatus(403);
    }

    public static function adminOnlyRequests()
    {
        return [
            ['POST', '/user_aplikasi/update'],
            ['PUT', '/user_aplikasi/1'],
            ['POST', '/user_aplikasi/remove_jabatan'],
            ['GET', '/user_aplikasi'],
            ['GET', '/edit_useraplikasi/2'],
            ['GET', '/fillEmployee/x'],
            ['POST', '/update-karyawan'],
            ['POST', '/delete-karyawan'],
            ['POST', '/karyawan'],
            ['GET', '/karyawan'],
            ['GET', '/karyawan/profile/2'],
        ];
    }

    public function test_admin_can_still_change_a_role()
    {
        $this->actingAs((new User)->forceFill(['id' => 1, 'jabatan' => 'superadmin']));

        $queries = DB::pretend(function () {
            $this->post('/user_aplikasi/update', ['hidden_id' => 2, 'jabatan' => 'Finance'])->assertStatus(200);
        });

        $this->assertContains('Finance', $queries[0]['bindings']);
    }

    public function test_profile_save_ignores_the_submitted_id()
    {
        $queries = DB::pretend(function () {
            (new KaryawanController)->update(new Request(['id' => 2, 'name' => 'x', 'password' => 'rahasia-baru', 'repassword' => 'rahasia-baru']));
        });

        $this->assertCount(1, $queries);
        $this->assertSame(1, last($queries[0]['bindings']));
    }

    #[DataProvider('emailForms')]
    public function test_an_email_already_in_use_is_a_form_error($method, $uri)
    {
        $taken = Mockery::mock(PresenceVerifierInterface::class);
        $taken->shouldReceive('setConnection');
        $taken->shouldReceive('getCount')->andReturn(1);
        $this->app['validator']->setPresenceVerifier($taken);
        $this->actingAs((new User)->forceFill(['id' => 1, 'jabatan' => 'superadmin']));

        $this->call($method, $uri, ['id' => 2, 'email' => 'used@example.invalid'])
            ->assertStatus(302)
            ->assertSessionHasErrors('email');
    }

    public static function emailForms()
    {
        return [['PUT', '/karyawan/1'], ['POST', '/update-karyawan']];
    }
}
