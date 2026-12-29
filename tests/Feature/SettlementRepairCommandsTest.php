<?php

namespace Tests\Feature;

use App\Reimbursement;
use Illuminate\Support\Facades\DB;
use Tests\InMemorySchema;
use Tests\TestCase;

class SettlementRepairCommandsTest extends TestCase
{
    use InMemorySchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createInMemorySchema([
            'reimbursement', 'reimbursement_entertaiments', 'reimbursement_travel', 'reimbursement_travel_details', 'activity_logs',
        ]);
    }

    private function claim(int $type, array $attributes): Reimbursement
    {
        return Reimbursement::create($attributes + ['id_user' => 1, 'no_reimbursement' => 'R-1', 'reimbursement_type' => $type, 'status' => 3]);
    }

    private function travelDetail(Reimbursement $claim, int $costType, int $idr): void
    {
        DB::table('reimbursement_travel')->updateOrInsert(['id' => $claim->id], ['reimbursement_id' => $claim->id]);
        DB::table('reimbursement_travel_details')->insert([
            'reimbursement_id' => $claim->id, 'reimbursement_travel_id' => $claim->id, 'cost_type_id' => $costType,
            'payment_type' => 'Cash', 'status' => '1', 'idr_rate' => $idr,
        ]);
    }

    public function test_travel_claim_without_detail_rows_is_left_alone(): void
    {
        $claim = $this->claim(2, ['total_cash' => '500000', 'hotel_cash' => '500000']);

        $this->artisan('reimbursement:repair-travel-summary')->assertExitCode(0);

        $this->assertEquals(500000, $claim->refresh()->hotel_cash);
    }

    public function test_travel_repair_never_writes_zero_over_an_amount(): void
    {
        $claim = $this->claim(2, ['total_cash' => '800000', 'hotel_cash' => '500000', 'taxi_cash' => '300000']);
        $this->travelDetail($claim, 1, 400000);

        $this->artisan('reimbursement:repair-travel-summary')->assertExitCode(0);

        $claim->refresh();
        $this->assertEquals([800000, 500000, 300000], [$claim->total_cash, $claim->hotel_cash, $claim->taxi_cash]);
    }

    public function test_travel_repair_logs_the_old_values(): void
    {
        $claim = $this->claim(2, ['total_cash' => '500000', 'hotel_cash' => '500000']);
        $this->travelDetail($claim, 1, 400000);

        $this->artisan('reimbursement:repair-travel-summary')->assertExitCode(0);

        $this->assertEquals(400000, $claim->refresh()->hotel_cash);
        $log = json_decode(DB::table('activity_logs')->where('action', 'repair_totals')->value('meta_json'), true);
        $this->assertEquals(500000, $log['sebelum']['hotel_cash']);
        $this->assertEquals(400000, $log['sesudah']['hotel_cash']);
    }

    public function test_entertainment_repair_skips_claims_without_rows_and_zeroed_columns(): void
    {
        $empty = $this->claim(3, ['nominal_pengajuan' => 750000, 'total_cash' => '750000']);
        $changedType = $this->claim(3, ['nominal_pengajuan' => 90000, 'total_cash' => '90000']);
        DB::table('reimbursement_entertaiments')->insert([
            'reimbursement_id' => $changedType->id, 'payment_type' => 'BDC', 'amount' => '90000', 'date' => '2026-12-01',
        ]);

        $this->artisan('reimbursement:repair-entertainment-totals')->assertExitCode(0);

        $this->assertEquals([750000, 750000], [$empty->refresh()->nominal_pengajuan, $empty->total_cash]);
        $this->assertEquals(90000, $changedType->refresh()->total_cash);
        $this->assertSame(0, DB::table('activity_logs')->count());
    }
}
