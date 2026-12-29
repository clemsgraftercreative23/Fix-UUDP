<?php

namespace Tests\Feature;

use App\Reimbursement;
use App\Support\ApprovalStep;
use Illuminate\Support\Facades\DB;
use Tests\InMemorySchema;
use Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** Approve/reject/rollback klaim lewat ReimbursementController (dipakai Driver, Travel, Entertainment, Medical). */
class ClaimApprovalTest extends TestCase
{
    use InMemorySchema;

    private $head;
    private $submitter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createInMemorySchema(['users', 'reimbursement', 'reimbursement_driver', 'activity_logs', 'approval_reminders']);
        $this->head = $this->makeUser(['name' => 'Kepala', 'jabatan' => 'Direktur Operasional']);
        $this->submitter = $this->makeUser(['name' => 'Ani', 'id_approval' => $this->head->id]);
    }

    private function claim(int $status, int $type = 1, array $extra = []): Reimbursement
    {
        return Reimbursement::create(array_merge([
            'id_user' => $this->submitter->id,
            'created_by' => 'Ani',
            'no_reimbursement' => 'UUDP-1',
            'reimbursement_type' => $type,
            'status' => $status,
            'nominal_pengajuan' => 100000,
            'mengetahui_op' => '-',
            'mengetahui_finance' => '-',
            'mengetahui_owner' => '-',
        ], $extra));
    }

    public function test_employee_cannot_reject_another_employees_claim()
    {
        $claim = $this->claim(2);

        $this->actingAs($this->makeUser())->post("reimbursement/reject/{$claim->id}", ['reason' => 'x'])->assertSessionHasErrors();

        $this->assertSame(2, (int) $claim->fresh()->status);
    }

    #[DataProvider('closedStatuses')]
    public function test_nobody_can_reject_a_claim_that_left_the_approval_line($status)
    {
        $claim = $this->claim($status, 1, ['tgl_pencairan' => '2026-12-01 10:00:00']);

        foreach (['Owner', 'Finance Supervisor', 'superadmin'] as $jabatan) {
            $this->actingAs($this->makeUser(['jabatan' => $jabatan]))
                ->post("reimbursement/reject/{$claim->id}", ['reason' => 'x'])
                ->assertSessionHasErrors();
        }

        $this->assertSame($status, (int) $claim->fresh()->status);
    }

    public static function closedStatuses(): array
    {
        return ['siap cair' => [3], 'sudah dibayar' => [5], 'draft' => [10]];
    }

    #[DataProvider('approverPerStep')]
    public function test_each_step_can_be_rejected_only_by_its_own_approver($status, $allowed, $denied)
    {
        $claim = $this->claim($status);

        $this->actingAs($this->makeUser(['jabatan' => $denied]))->post("reimbursement/reject/{$claim->id}", ['reason' => 'x']);
        $this->assertSame($status, (int) $claim->fresh()->status);

        $user = $allowed === 'head' ? $this->head : $this->makeUser(['jabatan' => $allowed]);
        $this->actingAs($user)->post("reimbursement/reject/{$claim->id}", ['reason' => 'nota buram'])->assertSessionHas('success');

        $claim = $claim->fresh();
        $this->assertSame(9, (int) $claim->status);
        $this->assertSame('nota buram', $claim->reject_reason);
    }

    public static function approverPerStep(): array
    {
        return [
            'head dept' => [0, 'head', 'Direktur Operasional'],
            'hr ga' => [1, 'Finance', 'Finance Supervisor'],
            'finance supervisor' => [2, 'Finance Supervisor', 'Finance'],
            'finance manager' => [11, 'Owner', 'Finance Supervisor'],
        ];
    }

    public function test_double_click_does_not_advance_two_steps()
    {
        $claim = $this->claim(0);
        $admin = $this->makeUser(['jabatan' => 'superadmin']);

        $this->actingAs($admin)->post("reimbursement/approve/{$claim->id}", ['current_status' => 0])->assertSessionHas('success');
        $this->actingAs($admin)->post("reimbursement/approve/{$claim->id}", ['current_status' => 0])->assertSessionHasErrors();

        $this->assertSame(ApprovalStep::STALE_MESSAGE, session('errors')->first());
        $this->assertSame(1, (int) $claim->fresh()->status);
    }

    public function test_status_only_moves_when_the_database_still_has_the_old_status()
    {
        $claim = $this->claim(1);
        $stale = $claim->fresh();
        DB::table('reimbursement')->where('id', $claim->id)->update(['status' => 9]);

        $this->assertFalse(ApprovalStep::move($stale, ['status' => 2]));
        $this->assertSame(9, (int) $claim->fresh()->status);
    }

    public function test_owner_can_finally_approve_a_medical_claim()
    {
        $claim = $this->claim(2, 4);

        $this->actingAs($this->makeUser(['name' => 'Bos', 'jabatan' => 'Owner']))->post("reimbursement/approve/{$claim->id}")->assertSessionHas('success');

        $this->assertSame(3, (int) $claim->fresh()->status);
        $this->assertSame('Bos', $claim->fresh()->mengetahui_owner);
    }

    public function test_approve_and_reject_survive_a_deleted_submitter_and_an_unknown_id()
    {
        $admin = $this->makeUser(['jabatan' => 'superadmin']);
        foreach ([0, 1, 2, 11] as $status) {
            $claim = $this->claim($status, 3, ['id_user' => 9999]);
            $this->actingAs($admin)->post("reimbursement/approve/{$claim->id}")->assertSessionHas('success');
        }
        $claim = $this->claim(0, 3, ['id_user' => 9999]);
        $this->actingAs($admin)->post("reimbursement/reject/{$claim->id}", ['reason' => 'x'])->assertSessionHas('success');

        $this->actingAs($admin)->post('reimbursement/approve/123456')->assertSessionHasErrors();
        $this->actingAs($admin)->post('reimbursement/reject/123456')->assertSessionHasErrors();
    }

    public function test_approver_cannot_approve_their_own_claim()
    {
        $claim = $this->claim(2, 1, ['id_user' => $this->makeUser(['jabatan' => 'Owner'])->id]);

        $this->actingAs(\App\User::find($claim->id_user))->post("reimbursement/approve/{$claim->id}")->assertSessionHasErrors();

        $this->assertSame(2, (int) $claim->fresh()->status);
    }
}
