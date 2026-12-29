<?php

namespace Tests\Feature;

use App\Reimbursement;
use App\ReimbursementEntertaiment;
use Tests\InMemorySchema;
use Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class EntertainmentClaimTest extends TestCase
{
    use InMemorySchema;

    private $head;
    private $submitter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createInMemorySchema();
        $this->head = $this->makeUser(['name' => 'Kepala', 'jabatan' => 'Direktur Operasional']);
        $this->submitter = $this->makeUser(['name' => 'Ani', 'id_approval' => $this->head->id]);
    }

    private function claim(int $status, array $extra = []): Reimbursement
    {
        return Reimbursement::create(array_merge([
            'id_user' => $this->submitter->id,
            'created_by' => 'Ani',
            'no_reimbursement' => 'UUDP-E-1',
            'reimbursement_type' => 3,
            'status' => $status,
            'date' => '2026-07-15',
            'nominal_pengajuan' => 100000,
            'mengetahui_op' => '-',
            'mengetahui_finance' => '-',
            'mengetahui_owner' => '-',
        ], $extra));
    }

    private function row(Reimbursement $claim, array $extra = []): ReimbursementEntertaiment
    {
        return ReimbursementEntertaiment::create(array_merge([
            'reimbursement_id' => $claim->id, 'guest' => 'Tamu', 'amount' => '100000.00', 'payment_type' => 'Cash', 'status' => 1,
        ], $extra));
    }

    private function form(array $amounts, array $extra = [], $idDetail = ''): array
    {
        $form = ['date' => '2026-07-15', 'reimbursement_department_id' => 1, 'remark_parent' => 'jamuan', 'total_pengajuan' => '1'];
        foreach ($amounts as $i => $amount) {
            foreach (['empty_zone', 'attendance', 'position', 'place', 'guest', 'guest_position', 'company', 'type', 'remark'] as $field) {
                $form[$field][$i] = 'x';
            }
            $form['payment_type'][$i] = 'Cash';
            $form['amount'][$i] = $amount;
            $form['id_detail'][$i] = $idDetail;
        }

        return array_merge($form, $extra);
    }

    #[DataProvider('updateUrls')]
    public function test_another_employee_cannot_touch_the_claim($url)
    {
        foreach ([0, 3, 5, 9, 10] as $status) {
            $claim = $this->claim($status);
            foreach (['save', 'save_draft'] as $button) {
                $this->actingAs($this->makeUser(['name' => 'Budi']))
                    ->put($url . $claim->id, $this->form(['9.000.000'], [$button => '']))
                    ->assertSessionHasErrors();
            }

            $claim = $claim->fresh();
            $this->assertSame([$this->submitter->id, $status, 100000], [(int) $claim->id_user, (int) $claim->status, (int) $claim->nominal_pengajuan]);
        }
    }

    #[DataProvider('updateUrls')]
    public function test_a_claim_of_another_type_or_past_approval_is_not_editable($url)
    {
        $travel = $this->claim(9, ['reimbursement_type' => 2]);
        $approved = $this->claim(3);
        $paid = $this->claim(5);

        foreach ([$travel, $approved, $paid] as $claim) {
            foreach ([$this->submitter, $this->makeUser(['jabatan' => 'Finance'])] as $user) {
                $this->actingAs($user)->put($url . $claim->id, $this->form(['9.000.000'], ['save' => '']))->assertSessionHasErrors();
            }
            $this->assertSame($claim->only(['status', 'reimbursement_type']), array_map('intval', $claim->fresh()->only(['status', 'reimbursement_type'])));
            $this->assertSame(100000, (int) $claim->fresh()->nominal_pengajuan);
        }
    }

    public static function updateUrls(): array
    {
        return ['update' => ['reimbursement-entertaiment/'], 'update-approval' => ['reimbursement-entertaiment/update-approval/']];
    }

    public function test_approver_edit_keeps_the_submitter_and_moves_one_step()
    {
        $claim = $this->claim(1, ['mengetahui_op' => 'Kepala']);
        $row = $this->row($claim);

        $this->actingAs($this->makeUser(['name' => 'Hr', 'jabatan' => 'Finance']))
            ->put("reimbursement-entertaiment/update-approval/{$claim->id}", $this->form(['75.000,50'], ['save' => '', 'current_status' => 1], $row->id))
            ->assertSessionHas('success');

        $claim = $claim->fresh();
        $this->assertSame([$this->submitter->id, 'Ani', 2], [(int) $claim->id_user, $claim->created_by, (int) $claim->status]);
        $this->assertSame(['Kepala', 'Hr'], [$claim->mengetahui_op, $claim->mengetahui_finance]);
        $this->assertSame(1, $claim->entertaiments()->count());
    }

    public function test_resubmitting_starts_the_approval_over()
    {
        $claim = $this->claim(9, ['mengetahui_op' => 'Kepala', 'mengetahui_finance' => 'Hr', 'menyetujui_finance_supervisor' => 'Spv', 'reject_reason' => 'salah']);
        $row = $this->row($claim);

        $this->actingAs($this->submitter)->put("reimbursement-entertaiment/update-approval/{$claim->id}", $this->form(['80.000'], ['save' => ''], $row->id))->assertSessionHas('success');

        $claim = $claim->fresh();
        $this->assertSame([0, 80000], [(int) $claim->status, (int) $claim->nominal_pengajuan]);
        $this->assertSame(['-', '-', null, null], [$claim->mengetahui_op, $claim->mengetahui_finance, $claim->menyetujui_finance_supervisor, $claim->reject_reason]);
    }

    public function test_invoice_number_survives_an_edit_while_ocr_is_off()
    {
        $claim = $this->claim(10);
        $row = $this->row($claim, ['no_invoice' => 'INV-9']);

        $this->actingAs($this->submitter)->put("reimbursement-entertaiment/update-approval/{$claim->id}", $this->form(['100.000'], ['save_draft' => ''], $row->id));

        $this->assertSame(['INV-9'], $claim->entertaiments()->pluck('no_invoice')->all());
    }

    public function test_resubmit_is_blocked_when_the_receipt_was_paid_on_another_claim()
    {
        \App\AppSetting::set('entertainment_ocr_check_enabled', '1');
        $rejected = $this->claim(9);
        $row = $this->row($rejected, ['no_invoice' => 'INV-1']);
        $this->row($this->claim(5), ['no_invoice' => 'INV-1']);

        $this->actingAs($this->submitter)
            ->put("reimbursement-entertaiment/update-approval/{$rejected->id}", $this->form(['100.000'], ['save' => ''], $row->id))
            ->assertSessionHasErrors('evidence');

        $this->assertSame(9, (int) $rejected->fresh()->status);
        $this->assertNotNull($row->fresh());
    }

    public function test_new_claim_stores_its_own_rows_and_total()
    {
        $this->actingAs($this->submitter)->post('reimbursement-entertaiment', $this->form(['100.000', '50.000'], ['save' => '']))->assertSessionHas('success');

        $claim = Reimbursement::first();
        $this->assertSame([0, 150000, 2], [(int) $claim->status, (int) $claim->nominal_pengajuan, $claim->entertaiments()->count()]);

        // Gagal di tengah jalan: tidak ada yang tersimpan dan user kembali ke form dengan pesan.
        $this->actingAs($this->submitter)->post('reimbursement-entertaiment', ['save' => '', 'date' => '2026-07-15'])->assertRedirect()->assertSessionHasErrors();
        $this->assertSame(1, Reimbursement::count());
    }

    public function test_print_uses_the_transaction_date_and_ticked_rows_and_hides_other_employees()
    {
        // Transaksi Juli, baru diinput Agustus.
        $claim = $this->claim(0, ['remark' => 'jamuan-juli', 'created_at' => '2026-08-02 09:00:00']);
        $this->row($claim);
        $finance = $this->makeUser(['jabatan' => 'Finance']);
        $july = 'start=2026-07-01&end=2026-07-31&status=ALL';

        $this->actingAs($finance)->get("reimbursement-entertaiment-print?{$july}")->assertOk()->assertSee('UUDP-E-1');
        $this->actingAs($finance)->get("reimbursement-entertaiment-print?selected={$claim->id}&start=2026-01-01&end=2026-01-31")->assertOk()->assertSee('UUDP-E-1');

        $stranger = $this->makeUser(['name' => 'Budi']);
        foreach (["selected={$claim->id}", $july . "&driver={$this->submitter->id}"] as $query) {
            $this->actingAs($stranger)->get("reimbursement-entertaiment-print?{$query}")->assertDontSee('UUDP-E-1');
        }
        $this->actingAs($stranger)->get("reimbursement-entertaiment/{$claim->id}")->assertStatus(403);
    }

    public function test_text_typed_by_the_submitter_is_not_compiled_by_vue()
    {
        $claim = $this->claim(0);
        $this->row($claim, ['guest' => '{{ constructor.constructor("alert(1)")() }}']);

        $html = $this->actingAs($this->head)->get("reimbursement-entertaiment/{$claim->id}")->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<div[^>]*id="app"[^>]*\sv-pre\b/', $html);
        $this->assertStringNotContainsString('dieksekusi Vue', $html);
    }

    public function test_bulk_approve_needs_post_and_the_right_step()
    {
        $claim = $this->claim(1);
        $url = "reimbursement-entertaiment/approve_multiple/{$claim->id}";

        $this->actingAs($this->makeUser(['jabatan' => 'Finance']))->get($url)->assertStatus(405);
        $this->actingAs($this->makeUser(['jabatan' => 'Finance Supervisor']))->post($url)->assertStatus(422);
        $this->actingAs($this->makeUser(['jabatan' => 'Finance']))->post($url)->assertOk();

        $this->assertSame(2, (int) $claim->fresh()->status);
    }
}
