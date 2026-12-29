<?php

namespace Tests\Feature;

use App\Http\Middleware\VerifyCsrfToken;
use Illuminate\Support\Facades\DB;
use Tests\InMemorySchema;
use Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class AccountSecurityTest extends TestCase
{
    use InMemorySchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createInMemorySchema();
        $this->withoutMiddleware(VerifyCsrfToken::class);
    }

    public function test_public_registration_is_closed()
    {
        $this->post('/register', ['name' => 'x', 'email' => 'x@x.test', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123'])->assertStatus(404);
        $this->assertSame(0, DB::table('users')->count());
    }

    #[DataProvider('removedEndpoints')]
    public function test_debug_endpoints_are_gone($uri)
    {
        $this->actingAs($this->makeUser(['jabatan' => 'superadmin']))->get($uri)->assertStatus(404);
    }

    public static function removedEndpoints()
    {
        return [['/jurnal'], ['/test'], ['/masuk'], ['/debug/accurate/signature'], ['/accurate/authorize'], ['/accurate-callback']];
    }

    public function test_password_reset_page_renders()
    {
        $this->get('/password/reset')->assertStatus(200);
    }

    #[DataProvider('masterDataEndpoints')]
    public function test_master_data_is_admin_only($method, $uri)
    {
        $this->actingAs($this->makeUser(['jabatan' => 'Finance']))->call($method, $uri)->assertStatus(403);
    }

    public static function masterDataEndpoints()
    {
        return [
            ['POST', '/project'], ['POST', '/project/update'], ['POST', '/project/destroy/1'], ['POST', '/syncProject'],
            ['POST', '/saldoharian'], ['POST', '/saldoharian/destroy/1'], ['POST', '/syncDepartemen'], ['POST', '/syncKasbank'],
            ['POST', '/syncListkasbank'], ['POST', '/syncKelompok'], ['POST', '/syncRencana'],
        ];
    }

    public function test_username_of_another_account_cannot_be_taken()
    {
        $this->makeUser(['username' => 'owner1', 'jabatan' => 'Owner']);
        $budi = $this->makeUser(['username' => 'budi']);

        $this->actingAs($budi)->put('/karyawan/' . $budi->id, ['username' => 'owner1', 'name' => 'Budi'])->assertSessionHasErrors('username');
        $this->actingAs($budi)->put('/karyawan/' . $budi->id, ['username' => 'budi', 'name' => 'Budi Baru'])->assertSessionHasNoErrors();

        $this->assertSame(1, DB::table('users')->where('username', 'owner1')->count());
        $this->assertSame('Budi Baru', DB::table('users')->find($budi->id)->name);
    }

    public function test_default_password_cannot_be_chosen_again()
    {
        $budi = $this->makeUser(['username' => 'budi']);
        $this->actingAs($budi)->put('/karyawan/' . $budi->id, ['username' => 'budi', 'name' => 'B', 'password' => '12345678', 'repassword' => '12345678'])->assertSessionHasErrors('password');
        $this->assertSame('x', DB::table('users')->find($budi->id)->password);
    }

    public function test_employee_with_claims_cannot_be_deleted()
    {
        $admin = $this->makeUser(['jabatan' => 'superadmin']);
        $budi = $this->makeUser();
        DB::table('reimbursement')->insert(['id_user' => $budi->id]);

        $this->actingAs($admin)->postJson('/delete-karyawan', ['id_delete' => $budi->id])->assertStatus(422);
        $this->assertNotNull(DB::table('users')->find($budi->id));
    }

    public function test_daily_balance_reads_dates_as_day_month_year()
    {
        $this->actingAs($this->makeUser(['jabatan' => 'superadmin']))
            ->post('/saldoharian', ['tanggal' => '05/03/2026', 'saldo' => '1.500.000', 'bank' => 'x'])->assertJson(['success' => true]);

        $row = DB::table('saldoharian')->first();
        $this->assertSame('2026-03-05', $row->tanggal);
        $this->assertEquals(1500000, $row->saldo);
    }
}
