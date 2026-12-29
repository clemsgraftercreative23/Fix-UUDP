<?php

namespace Tests\Feature;

use App\Reimbursement;
use App\Services\Accurate\AccurateApiTokenClient;
use Illuminate\Support\Facades\DB;
use Tests\InMemorySchema;
use Tests\TestCase;

class AccurateSyncTest extends TestCase
{
    use InMemorySchema;

    private $accurate;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createInMemorySchema(['users', 'reimbursement', 'activity_logs']);

        $this->accurate = new class extends AccurateApiTokenClient {
            public $responses = [];
            public $requests = [];
            public $onRequest;

            public function isConfigured()
            {
                return true;
            }

            public function request($method, $pathWithQuery, $rawBody = null)
            {
                $this->requests[] = [$method, $pathWithQuery, json_decode((string) $rawBody, true)];
                if ($this->onRequest) {
                    ($this->onRequest)();
                }

                return array_shift($this->responses) + ['ok' => false, 'status' => 200, 'body' => '', 'error' => null, 'outcome_unknown' => false];
            }
        };
        $this->app->instance(AccurateApiTokenClient::class, $this->accurate);
    }

    private function settledClaim(array $attributes = []): Reimbursement
    {
        return Reimbursement::create(array_merge([
            'id_user' => 1,
            'no_reimbursement' => 'UUDP-REIMBURSE-E-001',
            'reimbursement_type' => 3,
            'status' => 5,
            'nominal_pengajuan' => 250000,
            'accurate_sync_status' => 'pending',
            'accurate_payload_json' => json_encode([
                'bankNo' => '11101',
                'detailAccount' => [['accountNo' => '6-2021', 'amount' => 250000, 'departmentName' => 'IT']],
                'transDate' => '01/12/2026',
            ]),
        ], $attributes));
    }

    private function accepted(): array
    {
        return ['ok' => true, 'body' => '{"s":true,"d":[{"id":76854,"number":"001/BANK/12/2026"}]}'];
    }

    private function timedOut(): array
    {
        return ['status' => 0, 'error' => 'Operation timed out', 'outcome_unknown' => true];
    }

    private function sync(Reimbursement $claim, string $jabatan = 'Owner')
    {
        return $this->actingAs($this->makeUser(['jabatan' => $jabatan]))
            ->post("/pencairan-reimbursement/{$claim->id}/sync-accurate");
    }

    public function test_successful_sync_stores_the_accurate_reference_and_logs_it(): void
    {
        $claim = $this->settledClaim();
        $this->accurate->responses = [$this->accepted()];

        $this->sync($claim)->assertSessionHas('success');

        $claim->refresh();
        $this->assertSame('synced', $claim->accurate_sync_status);
        $this->assertSame('76854', $claim->accurate_record_id);
        $this->assertSame(1, DB::table('activity_logs')->where('action', 'sync_accurate')->count());
    }

    public function test_timeout_blocks_another_sync_and_a_reset(): void
    {
        $claim = $this->settledClaim();
        $this->accurate->responses = [$this->timedOut(), $this->accepted()];

        $this->sync($claim)->assertSessionHasErrors();
        $this->assertSame('unknown', $claim->refresh()->accurate_sync_status);

        $this->sync($claim)->assertSessionHasErrors();
        $this->post("/pencairan-reimbursement/{$claim->id}/reset-settlement")->assertSessionHasErrors();

        $this->assertCount(1, $this->accurate->requests, 'Pembayaran tidak boleh dikirim dua kali.');
        $this->assertSame(5, (int) $claim->refresh()->status);
        $this->assertSame('unknown', $claim->accurate_sync_status);
    }

    public function test_second_click_while_the_first_is_still_running_is_rejected(): void
    {
        $claim = $this->settledClaim();
        $this->accurate->responses = [$this->accepted(), $this->accepted()];
        $this->accurate->onRequest = function () use ($claim) {
            $this->accurate->onRequest = null;
            $this->assertSame('syncing', $claim->fresh()->accurate_sync_status);
            $this->post("/pencairan-reimbursement/{$claim->id}/sync-accurate");
        };

        $this->sync($claim);

        $this->assertCount(1, $this->accurate->requests);
        $this->assertSame('synced', $claim->refresh()->accurate_sync_status);
    }

    public function test_failed_local_save_after_accurate_accepted_is_not_marked_failed(): void
    {
        $claim = $this->settledClaim();
        $this->accurate->responses = [$this->accepted()];
        Reimbursement::updating(function (Reimbursement $model) {
            if ($model->accurate_sync_status === 'synced') {
                throw new \RuntimeException('database is gone');
            }
        });

        try {
            $this->sync($claim)->assertSessionHasErrors();
        } finally {
            Reimbursement::flushEventListeners();
        }

        $this->assertSame('unknown', $claim->refresh()->accurate_sync_status);
    }

    public function test_definite_rejection_can_be_retried(): void
    {
        $claim = $this->settledClaim();
        $this->accurate->responses = [['body' => '{"s":false,"d":["Akun tidak valid"]}'], $this->accepted()];

        $this->sync($claim)->assertSessionHasErrors();
        $this->assertSame('failed', $claim->refresh()->accurate_sync_status);
        $this->assertSame('Akun tidak valid', $claim->accurate_sync_message);

        $this->sync($claim);
        $this->assertSame('synced', $claim->refresh()->accurate_sync_status);
    }

    public function test_sync_left_running_by_a_killed_process_becomes_unknown_after_15_minutes(): void
    {
        $claim = $this->settledClaim(['accurate_sync_status' => 'syncing']);
        DB::table('reimbursement')->update(['updated_at' => now()->subMinutes(16)]);

        $this->sync($claim)->assertSessionHasErrors();
        $this->assertCount(0, $this->accurate->requests);

        $this->post("/pencairan-reimbursement/{$claim->id}/resolve-accurate", ['outcome' => 'missing'])->assertSessionHas('success');
        $this->assertSame('failed', $claim->refresh()->accurate_sync_status);

        $this->accurate->responses = [$this->accepted()];
        $this->sync($claim);
        $this->assertSame('synced', $claim->refresh()->accurate_sync_status);
    }

    public function test_running_sync_cannot_be_resolved_manually(): void
    {
        $claim = $this->settledClaim(['accurate_sync_status' => 'syncing']);

        $this->actingAs($this->makeUser(['jabatan' => 'Owner']))
            ->post("/pencairan-reimbursement/{$claim->id}/resolve-accurate", ['outcome' => 'missing'])
            ->assertSessionHasErrors();

        $this->assertSame('syncing', $claim->refresh()->accurate_sync_status);
    }

    public function test_only_owner_or_admin_can_record_that_accurate_already_has_the_payment(): void
    {
        $claim = $this->settledClaim(['accurate_sync_status' => 'unknown']);
        $url = "/pencairan-reimbursement/{$claim->id}/resolve-accurate";
        $answer = ['outcome' => 'exists', 'accurate_record_no' => '001/BANK/12/2026'];

        $this->actingAs($this->makeUser(['jabatan' => 'Finance']))->post($url, $answer)->assertSessionHasErrors();
        $this->assertSame('unknown', $claim->refresh()->accurate_sync_status);

        $this->actingAs($this->makeUser(['jabatan' => 'Owner']))->post($url, $answer)->assertSessionHas('success');
        $claim->refresh();
        $this->assertSame('synced', $claim->accurate_sync_status);
        $this->assertSame('001/BANK/12/2026', $claim->accurate_record_no);
        $this->assertNotNull($claim->accurate_synced_at);
    }

    public function test_department_rejection_is_retried_without_department_and_reported(): void
    {
        $claim = $this->settledClaim();
        $this->accurate->responses = [
            ['body' => '{"s":false,"d":["Departemen IT tidak ditemukan atau sudah dihapus"]}'],
            $this->accepted(),
        ];

        $this->sync($claim)->assertSessionHas('success')->assertSessionHas('warning');

        $stored = json_decode($claim->refresh()->accurate_payload_json, true);
        $this->assertArrayNotHasKey('departmentName', $stored['detailAccount'][0]);
        $this->assertSame($this->accurate->requests[1][2], $stored);
    }

    public function test_timeout_on_the_retry_without_department_is_unknown(): void
    {
        $claim = $this->settledClaim();
        $this->accurate->responses = [['body' => '{"s":false,"d":["Departemen IT tidak ditemukan"]}'], $this->timedOut()];

        $this->sync($claim);

        $this->assertSame('unknown', $claim->refresh()->accurate_sync_status);
    }

    public function test_reverse_can_be_repeated_after_a_lost_answer(): void
    {
        $claim = $this->settledClaim(['accurate_sync_status' => 'synced', 'accurate_record_id' => '76854']);
        $this->accurate->responses = [$this->timedOut(), ['body' => '{"s":false,"d":["Pembayaran tidak ditemukan atau sudah dihapus"]}']];
        $this->actingAs($this->makeUser(['jabatan' => 'Owner']));
        $url = "/pencairan-reimbursement/{$claim->id}/reverse-accurate";

        $this->post($url)->assertSessionHasErrors();
        $this->assertSame('synced', $claim->refresh()->accurate_sync_status);

        $this->post($url)->assertSessionHas('success');
        $this->assertSame('reversed', $claim->refresh()->accurate_sync_status);
        $this->assertSame(1, DB::table('activity_logs')->where('action', 'reverse_accurate')->count());
    }

    public function test_reverse_rejected_for_another_reason_stays_synced(): void
    {
        $claim = $this->settledClaim(['accurate_sync_status' => 'synced', 'accurate_record_id' => '76854']);
        $this->accurate->responses = [['body' => '{"s":false,"d":["Periode akuntansi sudah ditutup"]}']];

        $this->actingAs($this->makeUser(['jabatan' => 'Owner']))
            ->post("/pencairan-reimbursement/{$claim->id}/reverse-accurate")
            ->assertSessionHasErrors();

        $this->assertSame('synced', $claim->refresh()->accurate_sync_status);
    }
}
