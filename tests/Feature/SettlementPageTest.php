<?php

namespace Tests\Feature;

use App\Reimbursement;
use Illuminate\Support\Facades\DB;
use Tests\InMemorySchema;
use Tests\TestCase;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Setiap halaman detail mendeklarasikan function rupiah(), jadi hanya bisa dirender sekali per proses.
 *
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class SettlementPageTest extends TestCase
{
    use InMemorySchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createInMemorySchema();
    }

    private function openAs(string $jabatan, array $claim)
    {
        $claim = Reimbursement::create($claim + [
            'id_user' => $this->makeUser()->id, 'no_reimbursement' => 'UUDP-REIMBURSE-001', 'nominal_pengajuan' => 100000,
            'travel_type' => 'Overseas',
        ]);
        foreach ([[1, 'USD', 100, 1600000], [1, 'IDR', 500000, 500000], [0, 'IDR', 70000, 70000]] as list($status, $currency, $amount, $idr)) {
            DB::table('reimbursement_travel_details')->insert([
                'reimbursement_id' => $claim->id, 'reimbursement_travel_id' => 1, 'cost_type_id' => 1, 'payment_type' => 'Cash',
                'status' => $status, 'currency' => $currency, 'amount' => $amount, 'idr_rate' => $idr,
            ]);
        }
        DB::table('reimbursement_travel')->insert(['id' => 1, 'reimbursement_id' => $claim->id, 'date' => '2026-12-01', 'allowance' => 300000]);

        return $this->actingAs($this->makeUser(['jabatan' => $jabatan]))->get("/pencairan-reimbursement/{$claim->id}")->assertStatus(200);
    }

    public function test_travel_page_shows_the_settled_total_in_rupiah(): void
    {
        $this->openAs('Finance', ['reimbursement_type' => 2, 'status' => 5])->assertSee('2.100.000')->assertDontSee('500.100');
    }

    public function test_travel_page_offers_the_same_amounts_that_will_be_sent(): void
    {
        $this->openAs('Owner', ['reimbursement_type' => 2, 'status' => 3, 'hotel_cash' => '2100000'])
            ->assertSee('breakdown_entries[1][account_no]')
            ->assertSee('2.100.000')
            ->assertSee('Process Settlement');
    }

    public function test_owner_can_record_the_outcome_of_an_unknown_sync(): void
    {
        $this->openAs('Owner', ['reimbursement_type' => 1, 'status' => 5, 'accurate_sync_status' => 'unknown'])
            ->assertSee('Belum ada di Accurate')
            ->assertSee('Sudah ada di Accurate')
            ->assertDontSee('Reset Settlement');
    }

    public function test_finance_sees_that_an_unknown_sync_is_locked(): void
    {
        $this->openAs('Finance', ['reimbursement_type' => 3, 'status' => 5, 'accurate_sync_status' => 'unknown'])
            ->assertSee('Hasil sync ke Accurate tidak diketahui')
            ->assertDontSee('Belum ada di Accurate')
            ->assertDontSee('js-sync-accurate-btn">');
    }
}
