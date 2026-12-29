<?php

namespace Tests\Feature;

use App\Reimbursement;
use Illuminate\Support\Facades\DB;
use Tests\InMemorySchema;
use Tests\TestCase;

class SettlementTest extends TestCase
{
    use InMemorySchema;

    private $employee;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createInMemorySchema([
            'users', 'departemen', 'kasbank', 'listkasbank', 'master_project', 'reimbursement', 'reimbursement_driver',
            'reimbursement_entertaiments', 'reimbursement_travel', 'reimbursement_travel_details', 'activity_logs',
        ]);

        DB::table('departemen')->insert(['id' => 7, 'nama_departemen' => 'IT', 'id_dep' => 50]);
        $this->employee = $this->makeUser(['departmentId' => 7]);
    }

    private function claim(int $type, array $attributes = []): Reimbursement
    {
        return Reimbursement::create(array_merge([
            'id_user' => $this->employee->id,
            'no_reimbursement' => 'UUDP-REIMBURSE-001',
            'reimbursement_type' => $type,
            'status' => 3,
            'nominal_pengajuan' => 250000,
        ], $attributes));
    }

    private function entertainmentClaim(array $attributes = []): Reimbursement
    {
        $claim = $this->claim(3, $attributes);
        DB::table('reimbursement_entertaiments')->insert([
            'reimbursement_id' => $claim->id, 'payment_type' => 'Cash', 'amount' => '250000', 'date' => '2026-12-01', 'status' => '1',
        ]);

        return $claim;
    }

    private function settle(Reimbursement $claim, array $form, $user = null)
    {
        return $this->actingAs($user ?: $this->makeUser(['jabatan' => 'Owner']))
            ->put("/pencairan-reimbursement/{$claim->id}", $form + ['penerima' => 'Budi', 'bank' => 'BCA', 'no_rek' => '123']);
    }

    private function payload(Reimbursement $claim): array
    {
        return json_decode($claim->refresh()->accurate_payload_json, true);
    }

    public function test_employee_cannot_settle_a_claim(): void
    {
        $claim = $this->entertainmentClaim();

        $this->settle($claim, ['akun_perkiraan' => '6-2021', 'metode_cash' => '11101'], $this->employee)->assertSessionHasErrors();

        $this->assertSame(3, (int) $claim->refresh()->status);
    }

    public function test_unapproved_claim_cannot_be_settled(): void
    {
        $claim = $this->entertainmentClaim(['status' => 11]);

        $this->settle($claim, ['akun_perkiraan' => '6-2021', 'metode_cash' => '11101'])->assertSessionHasErrors();

        $this->assertSame(11, (int) $claim->refresh()->status);
    }

    public function test_resubmitting_the_form_keeps_the_sync_record(): void
    {
        $claim = $this->entertainmentClaim(['status' => 5, 'accurate_sync_status' => 'synced', 'accurate_record_id' => '76854']);

        $this->settle($claim, ['akun_perkiraan' => '6-2021', 'metode_cash' => '11101'])->assertSessionHasErrors();

        $claim->refresh();
        $this->assertSame('synced', $claim->accurate_sync_status);
        $this->assertSame('76854', $claim->accurate_record_id);
    }

    public function test_amount_comes_from_the_database_not_from_the_form(): void
    {
        $claim = $this->entertainmentClaim();

        $this->settle($claim, ['akun_perkiraan' => '6-2021', 'metode_cash' => '11101', 'total' => '9.999.999'])->assertSessionHas('success');

        $payload = $this->payload($claim);
        $this->assertSame(5, (int) $claim->status);
        $this->assertSame('pending', $claim->accurate_sync_status);
        $this->assertSame('11101', $payload['bankNo']);
        $this->assertEquals([['accountNo' => '6-2021', 'amount' => 250000, 'departmentName' => 'IT']], $payload['detailAccount']);
        $this->assertSame(1, DB::table('activity_logs')->where('action', 'settle')->count());
    }

    public function test_travel_settlement_uses_each_cost_type_and_excludes_bdc(): void
    {
        $claim = $this->claim(2, ['hotel_cash' => '700000', 'taxi_cash' => '50000', 'hotel_bdc' => '900000']);
        DB::table('reimbursement_travel')->insert(['reimbursement_id' => $claim->id, 'allowance' => 300000, 'date' => '2026-12-01']);
        $form = [
            'metode_allowance' => '11101',
            'metode_cash' => '11101',
            'breakdown_entries' => [
                ['group' => 'BDC', 'cost_key' => 'hotel'],
                ['group' => 'ALLOWANCE', 'cost_key' => 'allowance', 'account_no' => '6-1054'],
                ['group' => 'CASH', 'cost_key' => 'hotel', 'account_no' => '6-1052', 'amount' => '1'],
                ['group' => 'CASH', 'cost_key' => 'taxi', 'account_no' => '6-1051'],
            ],
        ];

        $this->settle($claim, $form)->assertSessionHas('success');

        $this->assertEquals([
            ['accountNo' => '6-1054', 'amount' => 300000, 'departmentName' => 'IT'],
            ['accountNo' => '6-1052', 'amount' => 700000, 'departmentName' => 'IT'],
            ['accountNo' => '6-1051', 'amount' => 50000, 'departmentName' => 'IT'],
        ], $this->payload($claim)['detailAccount']);
    }

    public function test_travel_settlement_requires_an_account_for_every_cost_type(): void
    {
        $claim = $this->claim(2, ['hotel_cash' => '700000', 'taxi_cash' => '50000']);

        $this->settle($claim, [
            'metode_cash' => '11101',
            'breakdown_entries' => [['group' => 'CASH', 'cost_key' => 'hotel', 'account_no' => '6-1052']],
        ])->assertSessionHasErrors();

        $this->assertSame(3, (int) $claim->refresh()->status);
    }

    public function test_driver_claim_paid_from_two_banks_is_rejected(): void
    {
        $claim = $this->claim(1);
        DB::table('reimbursement_driver')->insert([
            ['reimbursement_id' => $claim->id, 'payment_type' => 'Cash', 'subtotal' => 100000],
            ['reimbursement_id' => $claim->id, 'payment_type' => 'Fleet', 'subtotal' => 50000],
        ]);
        $form = ['akun_perkiraan' => '6-1051', 'metode_cash' => 'BANK-A', 'akun_perkiraan_fleet' => '6-1055', 'metode_fleet' => 'BANK-B'];

        $this->settle($claim, $form)->assertSessionHasErrors();
        $this->assertSame(3, (int) $claim->refresh()->status);

        $this->settle($claim, ['metode_fleet' => 'BANK-A'] + $form)->assertSessionHas('success');
        $payload = $this->payload($claim);
        $this->assertSame('BANK-A', $payload['bankNo']);
        $this->assertEquals(150000, array_sum(array_column($payload['detailAccount'], 'amount')));
        $this->assertEquals([100000, 50000], [$claim->total_cash, $claim->total_fleet]);
    }

    public function test_employee_cannot_open_someone_elses_claim(): void
    {
        $claim = $this->entertainmentClaim();

        $this->actingAs($this->makeUser())->get("/pencairan-reimbursement/{$claim->id}")->assertStatus(403);
        $this->actingAs($this->makeUser(['jabatan' => 'Owner']))->get('/pencairan-reimbursement/999')->assertStatus(404);
    }

    public function test_demoted_user_only_sees_own_claims_in_the_list(): void
    {
        $this->entertainmentClaim();
        $ajax = ['X-Requested-With' => 'XMLHttpRequest'];

        $list = $this->actingAs($this->makeUser(['jabatan' => '-']))->get('/pencairan-reimbursement', $ajax);
        $this->assertCount(0, $list->json('data'));

        $list = $this->actingAs($this->employee)->get('/pencairan-reimbursement', $ajax);
        $this->assertCount(1, $list->json('data'));
    }

    public function test_oversized_upload_message_does_not_depend_on_the_session(): void
    {
        $response = $this->call('POST', '/pencairan-reimbursement', [], [], [], ['CONTENT_LENGTH' => 1024 ** 4]);

        $response->assertStatus(413);
        $this->assertStringContainsString('Ukuran file yang diunggah terlalu besar', $response->getContent());
    }
}
