<?php

namespace Tests\Feature;

use App\Http\Controllers\TravelReimbursementController;
use App\Reimbursement;
use App\ReimbursementAttachment;
use App\ReimbursementTravelDetail;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use ReflectionMethod;
use Tests\CreatesTravelClaims;
use Tests\TestCase;

/** Siapa boleh mengubah / melihat klaim travel, lewat route sungguhan. */
class TravelClaimAccessTest extends TestCase
{
    use CreatesTravelClaims;

    private $head;
    private $owner;
    private $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTravel();
        $this->head = $this->makeUser(['name' => 'Kepala', 'jabatan' => 'Direktur Operasional']);
        $this->owner = $this->makeUser(['name' => 'Pengaju', 'id_approval' => $this->head->id]);
        $this->other = $this->makeUser(['name' => 'Orang Lain']);
    }

    private function assertUntouched(Reimbursement $claim): void
    {
        $now = $claim->fresh();
        $this->assertSame((int) $claim->status, (int) $now->status);
        $this->assertEquals($claim->nominal_pengajuan, $now->nominal_pengajuan);
        $this->assertSame(1, ReimbursementTravelDetail::where('reimbursement_id', $claim->id)->where('amount', 500000)->count());
    }

    public function testUnrelatedEmployeeCannotChangeOrApproveAClaim()
    {
        foreach ([0, 10] as $status) {
            $claim = $this->makeTravelClaim($this->owner, $status);
            $legs = [$this->leg($claim->travels()->first(), [], '9.000.000,00')];

            foreach (['save', 'save_draft', 'save_again', 'save_owner', 'save_finance', 'edit_finance'] as $button) {
                $this->updateAll($this->other, $claim, $button, $legs)->assertStatus(403);
                // id_editor di form menyamar sebagai pengaju; yang dihitung adalah user yang login.
                $this->updateAll($this->other, $claim, $button, $legs, ['id_editor' => $this->owner->id])->assertStatus(403);
                $this->assertUntouched($claim);
            }
        }
    }

    public function testSubmitterCannotEditOnceTheClaimIsWithTheApprovers()
    {
        foreach ([0, 1, 2, 11, 3, 5] as $status) {
            $claim = $this->makeTravelClaim($this->owner, $status);
            $legs = [$this->leg($claim->travels()->first(), [], '9.000.000,00')];

            foreach (['save', 'save_draft', 'save_again'] as $button) {
                $this->updateAll($this->owner, $claim, $button, $legs)->assertStatus(403);
                $this->assertUntouched($claim);
            }
        }
    }

    public function testApproverMayCorrectAmountsButNotTheStatus()
    {
        $hr = $this->makeUser(['jabatan' => 'HR']);
        $claim = $this->makeTravelClaim($this->owner, 1);

        foreach (['edit_finance' => '600.000,00', 'save_owner' => '700.000,00', 'save_finance' => '800.000,00'] as $button => $amount) {
            $this->updateAll($hr, $claim, $button, [$this->leg($claim->travels()->first(), [], $amount)])->assertOk();
            $this->assertSame(1, (int) $claim->fresh()->status, $button);
        }
        $this->assertEquals(950000, $claim->fresh()->nominal_pengajuan);
    }

    public function testRetiredPerDayEndpointsAreGone()
    {
        $claim = $this->makeTravelClaim($this->owner, 0);
        $day = $claim->travels()->first();

        foreach (['update-item', 'update-item-reject', 'update-item-approval'] as $path) {
            $this->submitForm($this->other, "reimbursement-travel/{$path}/{$claim->id}/{$day->id}", ['date' => '2026-10-01'])->assertStatus(404);
        }
        $this->submitForm($this->other, 'update-travel-inq/' . $claim->id, ['date' => '2026-10-01'])->assertStatus(404);
        $this->assertUntouched($claim);
    }

    public function testNewDayAndCurrencyEndpointsCheckTheClaim()
    {
        $claim = $this->makeTravelClaim($this->owner, 10);
        $approved = $this->makeTravelClaim($this->owner, 3);
        $item = ['date' => '2026-10-02', 'purpose' => 'x', 'reimbursement_department_id' => 1, 'currency' => ['IDR'], 'cost_type_id' => [''], 'save_draft' => ''];

        $this->submitForm($this->other, 'reimbursement-travel/save-item/' . $claim->id, $item)->assertStatus(403);
        $this->submitForm($this->owner, 'reimbursement-travel/save-item/' . $approved->id, $item)->assertStatus(403);
        $this->submitForm($this->other, 'reimbursement-travel/add-days/' . $claim->id, ['reimburse' => [$this->leg(null)]]);
        $this->assertSame(1, $claim->travels()->count());
        $this->assertSame(1, $approved->travels()->count());

        $rate = ['reim_id' => $claim->id, 'id_rate' => 0, 'currency' => 'IDR', 'rate' => '1'];
        $this->submitForm($this->other, 'update-currency', $rate)->assertStatus(403);
        $this->submitForm($this->other, 'delete-currency-options', $rate)->assertStatus(403);
        $this->submitForm($this->owner, 'delete-currency-options', ['reim_id' => $approved->id] + $rate)->assertStatus(403);
        $this->assertSame(2, DB::table('travel_trip_rates')->count());

        $this->submitForm($this->owner, 'reimbursement-travel/save-item/' . $claim->id, $item)->assertOk();
        $this->assertSame(2, $claim->travels()->count());
    }

    public function testDayIsDeletedByPostAndOnlyByWhoeverHoldsTheClaim()
    {
        $claim = $this->makeTravelClaim($this->owner, 10);
        $day = $this->addTravelDay($claim, '2026-10-02');
        $url = "reimbursement-travel/delete-item/{$claim->id}/{$day->id}";

        $this->actingAs($this->owner)->get($url)->assertStatus(405);
        $this->actingAs($this->other)->post($url);
        $this->assertSame(2, $claim->travels()->count());

        $this->actingAs($this->owner)->post($url)->assertRedirect();
        $this->assertSame(1, $claim->travels()->count());
        $this->assertEquals(650000, $claim->fresh()->nominal_pengajuan);

        // Sudah diajukan: pengaju tidak lagi, approver gilirannya masih boleh.
        $pending = $this->makeTravelClaim($this->owner, 1);
        $second = $this->addTravelDay($pending, '2026-10-05');
        $this->actingAs($this->owner)->post("reimbursement-travel/delete-item/{$pending->id}/{$second->id}");
        $this->assertSame(2, $pending->travels()->count());
        $this->actingAs($this->makeUser(['jabatan' => 'HR']))->post("reimbursement-travel/delete-item/{$pending->id}/{$second->id}");
        $this->assertSame(1, $pending->travels()->count());
    }

    public function testPrintAndDetailLeaveDriverAndEntertainmentClaimsAlone()
    {
        $driver = $this->makeTravelClaim($this->owner, 5, ['reimbursement_type' => 1, 'nominal_pengajuan' => 750000]);
        $entertainment = $this->makeTravelClaim($this->owner, 5, ['reimbursement_type' => 3, 'nominal_pengajuan' => 1250000]);
        DB::table('reimbursement_travel')->delete();
        $travel = $this->makeTravelClaim($this->owner, 5);

        $this->actingAs($this->owner);
        $this->get("reimbursement-travel-print?driver={$this->owner->id}&status=5")->assertOk()
            ->assertViewHas('datas', function ($datas) use ($travel) {
                return $datas->pluck('id')->all() === [$travel->id];
            });
        $this->get("reimbursement-travel-print?selected={$driver->id},{$entertainment->id}");
        $this->get('reimbursement-travel/' . $driver->id)->assertStatus(404);

        $this->assertEquals(750000, $driver->fresh()->nominal_pengajuan);
        $this->assertEquals(1250000, $entertainment->fresh()->nominal_pengajuan);
    }

    public function testViewingNeverLowersAnApprovedClaimOrTouchesAnUnchangedOne()
    {
        // Klaim lama: baris biayanya tidak lagi terhubung ke hari mana pun.
        $approved = $this->makeTravelClaim($this->owner, 3);
        ReimbursementTravelDetail::where('reimbursement_id', $approved->id)->update(['reimbursement_travel_id' => 999999]);
        $pending = $this->makeTravelClaim($this->owner, 0);
        DB::table('reimbursement')->update(['updated_at' => '2026-01-01 00:00:00']);

        $this->actingAs($this->owner);
        foreach ([$approved, $pending] as $claim) {
            $this->get('reimbursement-travel/' . $claim->id)->assertOk();
            $this->get('reimbursement-travel-print?selected=' . $claim->id)->assertOk();
            $this->assertEquals(650000, $claim->fresh()->nominal_pengajuan);
            $this->assertSame('2026-01-01 00:00:00', (string) $claim->fresh()->updated_at);
        }

        // Total yang salah pada klaim yang masih berjalan tetap diperbaiki.
        $pending->update(['nominal_pengajuan' => 1]);
        $this->get('reimbursement-travel/' . $pending->id)->assertOk();
        $this->assertEquals(650000, $pending->fresh()->nominal_pengajuan);
    }

    public function testEmployeeCannotViewOrPrintSomeoneElsesClaim()
    {
        $claim = $this->makeTravelClaim($this->owner, 0);

        $this->actingAs($this->other);
        $this->get('reimbursement-travel/' . $claim->id)->assertStatus(403);
        $this->get('reimbursement-travel-print?selected=' . $claim->id)->assertStatus(403);
        $this->get("reimbursement-travel-print?driver={$this->owner->id}&status=0")->assertSee('Data not found');

        $this->actingAs($this->head)->get('reimbursement-travel/' . $claim->id)->assertOk();
        $this->actingAs($this->head)->get('reimbursement-travel-print?selected=' . $claim->id)->assertOk();
    }

    public function testBulkApprovalIsPostAndOnlyTouchesTravelClaims()
    {
        $travel = $this->makeTravelClaim($this->owner, 0);
        $driver = $this->makeTravelClaim($this->owner, 0, ['reimbursement_type' => 1]);
        $url = "reimbursement-travel/approve_multiple/{$travel->id},{$driver->id}";

        $this->actingAs($this->head)->get($url)->assertStatus(405);
        $this->actingAs($this->head)->postJson($url)->assertOk();
        $this->assertSame(1, (int) $travel->fresh()->status);
        $this->assertSame(0, (int) $driver->fresh()->status);
    }

    public function testSaveIsRefusedWhenTheStatusMovedOnMeanwhile()
    {
        $claim = $this->makeTravelClaim($this->owner, 2);
        $lock = new ReflectionMethod(TravelReimbursementController::class, 'lockClaimAtStatus');
        $lock->setAccessible(true);
        $controller = $this->app->make(TravelReimbursementController::class);

        $lock->invoke($controller, $claim->id, 2);
        $this->expectException(ValidationException::class);
        $lock->invoke($controller, $claim->id, 1);
    }
}
