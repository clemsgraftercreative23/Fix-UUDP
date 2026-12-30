<?php

namespace Tests\Feature;

use App\Reimbursement;
use App\ReimbursementAttachment;
use App\ReimbursementDriver;
use Illuminate\Http\UploadedFile;
use Tests\InMemorySchema;
use Tests\TestCase;

class DriverClaimTest extends TestCase
{
    use InMemorySchema;

    private $head;
    private $driver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createInMemorySchema();
        $this->head = $this->makeUser(['name' => 'Kepala', 'jabatan' => 'Direktur Operasional']);
        $this->driver = $this->makeUser(['name' => 'Dodi', 'id_approval' => $this->head->id]);
    }

    private function claim(int $status, array $extra = []): Reimbursement
    {
        return Reimbursement::create(array_merge([
            'id_user' => $this->driver->id,
            'created_by' => 'Dodi',
            'no_reimbursement' => 'UUDP-D-1',
            'reimbursement_type' => 1,
            'status' => $status,
            'date' => '2026-12-01',
            'nominal_pengajuan' => 100000,
            'mengetahui_op' => '-',
            'mengetahui_finance' => '-',
            'mengetahui_owner' => '-',
        ], $extra));
    }

    private function row(Reimbursement $claim, array $extra = []): ReimbursementDriver
    {
        return ReimbursementDriver::create(array_merge([
            'reimbursement_id' => $claim->id, 'toll' => 100000, 'parking' => 0, 'gasoline' => 0, 'others' => 0,
            'subtotal' => 100000, 'payment_type' => 'Cash', 'status' => 1,
        ], $extra));
    }

    /** @param array $rows [toll, parking, id_detail, payment_type] per baris */
    private function form(array $rows, array $extra = []): array
    {
        $form = ['date' => '2026-12-01', 'reimbursement_department_id' => 1, 'remark_parent' => 'dinas', 'total_pengajuan' => '1'];
        foreach ($rows as $i => $row) {
            $form['toll'][$i] = $row[0];
            $form['parking'][$i] = $row[1] ?? '0';
            $form['gasoline'][$i] = '0';
            $form['others'][$i] = '0';
            $form['total'][$i] = '1';
            $form['id_detail'][$i] = $row[2] ?? '';
            $form['payment_type'][$i] = $row[3] ?? 'Cash';
            $form['remark'][$i] = 'baris ' . $i;
        }

        return array_merge($form, $extra);
    }

    public function test_totals_are_calculated_on_the_server()
    {
        $this->actingAs($this->driver)
            ->post('reimbursement-driver', $this->form([['100.000', '5.000'], ['20.000']], ['save' => '1', 'total_pengajuan' => '9.000.000']))
            ->assertSessionHas('success');

        $claim = Reimbursement::first();
        $this->assertSame(125000, (int) $claim->nominal_pengajuan);
        $this->assertEquals([105000, 20000], $claim->drivers()->orderBy('id')->pluck('subtotal')->all());
        $this->assertSame('UUDP-REIMBURSE-D-00' . $claim->id, $claim->no_reimbursement);
    }

    public function test_editing_recalculates_the_total_and_keeps_the_submitter()
    {
        $claim = $this->claim(1, ['nominal_pengajuan' => 400000]);
        $row = $this->row($claim);

        $this->actingAs($this->makeUser(['name' => 'Hr', 'jabatan' => 'Finance']))
            ->put("reimbursement-driver/update-approval/{$claim->id}", $this->form([['70.000', '0', $row->id]], ['save_draft' => '1', 'total_pengajuan' => '400.000']))
            ->assertSessionHas('success');

        $claim = $claim->fresh();
        $this->assertSame(70000, (int) $claim->nominal_pengajuan);
        $this->assertSame([$this->driver->id, 'Dodi', 1], [(int) $claim->id_user, $claim->created_by, (int) $claim->status]);
    }

    public function test_driver_cannot_edit_someone_elses_or_an_approved_claim()
    {
        $claim = $this->claim(9);
        $approved = $this->claim(3);

        $this->actingAs($this->makeUser())->put("reimbursement-driver/update-approval/{$claim->id}", $this->form([['1.000']], ['save' => '1']));
        foreach (["reimbursement-driver/{$approved->id}", "reimbursement-driver/update-approval/{$approved->id}"] as $url) {
            $this->actingAs($this->driver)->put($url, $this->form([['1.000']], ['save' => '1']))->assertSessionHasErrors();
        }

        $this->assertSame([9, 3], [(int) $claim->fresh()->status, (int) $approved->fresh()->status]);
        $this->assertSame(100000, (int) $approved->fresh()->nominal_pengajuan);
    }

    public function test_draft_cannot_be_submitted_when_its_date_and_payment_type_are_already_claimed()
    {
        $this->row($this->claim(0));
        $draft = $this->claim(10);
        $row = $this->row($draft);

        $this->actingAs($this->driver)
            ->put("reimbursement-driver/update-approval/{$draft->id}", $this->form([['100.000', '0', $row->id]], ['save' => '1']))
            ->assertSessionHasErrors('date');
        $this->assertSame(10, (int) $draft->fresh()->status);
        $this->assertNotNull($row->fresh(), 'baris lama tidak boleh hilang saat submit ditolak');

        // Tanggal yang sama dengan jenis lain tetap boleh, dan klaim tidak bentrok dengan dirinya sendiri.
        $this->actingAs($this->driver)
            ->put("reimbursement-driver/update-approval/{$draft->id}", $this->form([['100.000', '0', $row->id, 'Fleet']], ['save' => '1']))
            ->assertSessionHas('success');
        $this->assertSame(0, (int) $draft->fresh()->status);
    }

    public function test_resubmitting_a_rejected_claim_checks_receipts_used_since_and_clears_old_signatures()
    {
        \App\AppSetting::set('driver_ocr_invoice_check_enabled', '1');
        $signed = ['mengetahui_op' => 'Kepala', 'mengetahui_finance' => 'Hr', 'menyetujui_finance_supervisor' => 'Spv', 'reject_reason' => 'salah', 'reject_by' => 7];
        $rejected = $this->claim(9, $signed);
        $row = $this->row($rejected, ['no_invoice' => 'INV-1']);
        $paid = $this->claim(5);
        $this->row($paid, ['no_invoice' => 'INV-1', 'payment_type' => 'Fleet']);
        $form = $this->form([['100.000', '0', $row->id]], ['save' => '1']);

        $this->actingAs($this->driver)->put("reimbursement-driver/update-approval/{$rejected->id}", $form)->assertSessionHasErrors('evidence');
        $this->assertSame(9, (int) $rejected->fresh()->status);

        $paid->delete();
        $this->actingAs($this->driver)->put("reimbursement-driver/update-approval/{$rejected->id}", $form)->assertSessionHas('success');
        $claim = $rejected->fresh();
        $this->assertSame(0, (int) $claim->status);
        $this->assertSame(['-', '-', '-'], [$claim->mengetahui_op, $claim->mengetahui_finance, $claim->mengetahui_owner]);
        $this->assertSame([null, null, null], [$claim->menyetujui_finance_supervisor, $claim->reject_reason, $claim->reject_by]);
    }

    public function test_rows_after_a_removed_row_keep_their_evidence()
    {
        $claim = $this->claim(10);
        $form = $this->form([], ['save_draft' => '1']);
        $ids = [];
        foreach (['A', 'B', 'C', 'D'] as $name) {
            $row = $this->row($claim, ['evidence' => $name . '.jpg']);
            $ids[$name] = [$row->id, ReimbursementAttachment::create([
                'reimbursement_id' => $claim->id, 'module' => 'driver', 'detail_type' => 'reimbursement_driver',
                'detail_id' => $row->id, 'file_name' => $name . '.jpg',
            ])->id];
        }
        // Baris B dihapus di browser; reindexRows() menyamakan nomor keep_attachment_ids dengan baris yang tersisa.
        $rows = [];
        foreach (['A', 'C', 'D'] as $i => $name) {
            $rows[] = ['100.000', '0', $ids[$name][0]];
            $form['keep_attachment_ids_present'][$i] = '1';
            $form['keep_attachment_ids'][$i] = [$ids[$name][1]];
        }

        $this->actingAs($this->driver)->put("reimbursement-driver/update-approval/{$claim->id}", $this->form($rows, $form));

        $this->assertSame(['A.jpg', 'C.jpg', 'D.jpg'], $claim->drivers()->orderBy('id')->pluck('evidence')->all());
        $this->assertSame(300000, (int) $claim->fresh()->nominal_pengajuan);
    }

    public function test_a_row_id_from_another_claim_does_not_copy_its_evidence()
    {
        $other = $this->row($this->claim(5, ['id_user' => $this->head->id]), ['evidence' => 'orang-lain.jpg']);
        $claim = $this->claim(10);
        $this->row($claim);

        $this->actingAs($this->driver)->put("reimbursement-driver/update-approval/{$claim->id}", $this->form([['1.000', '0', $other->id]], ['save_draft' => '1']));

        $this->assertSame([''], $claim->drivers()->pluck('evidence')->all());
        $this->assertNotNull($other->fresh());
    }

    public function test_nothing_is_saved_when_uploaded_files_did_not_all_arrive()
    {
        $this->actingAs($this->driver)
            ->post('reimbursement-driver', $this->form([['1.000']], ['save' => '1', 'attachments_expected' => 2]))
            ->assertSessionHasErrors('evidence');

        $tooBig = new UploadedFile(__FILE__, 'besar.pdf', 'application/pdf', UPLOAD_ERR_INI_SIZE, true);
        $this->actingAs($this->driver)
            ->post('reimbursement-driver', $this->form([['1.000']], ['save' => '1', 'attachments' => [[$tooBig]]]))
            ->assertSessionHasErrors('file');

        // Isinya teks walau namanya .jpg: Finance tidak akan bisa membukanya.
        $notAnImage = new UploadedFile(__FILE__, 'struk.jpg', 'image/jpeg', null, true);
        $this->actingAs($this->driver)
            ->post('reimbursement-driver', $this->form([['1.000']], ['save' => '1', 'attachments' => [[$notAnImage]]]))
            ->assertSessionHasErrors('file');

        $this->assertSame(0, Reimbursement::count());
    }

    public function test_bulk_approve_is_post_only_and_limited_to_driver_claims_and_the_right_role()
    {
        $claim = $this->claim(1);
        $travel = $this->claim(1, ['reimbursement_type' => 2]);
        $hr = $this->makeUser(['name' => 'Hr', 'jabatan' => 'Finance']);
        $url = "reimbursement-driver/approve_multiple/{$claim->id},{$travel->id}";

        $this->actingAs($hr)->get($url)->assertStatus(405);
        $this->actingAs($this->makeUser(['jabatan' => 'Finance Supervisor']))->post($url)->assertStatus(422);
        $this->assertSame(1, (int) $claim->fresh()->status);

        $this->actingAs($hr)->post($url)->assertOk();
        $this->assertSame([2, 1], [(int) $claim->fresh()->status, (int) $travel->fresh()->status]);
    }

    public function test_only_the_submitter_and_approvers_can_open_or_print_a_claim()
    {
        $claim = $this->claim(0, ['remark' => 'rahasia-dodi']);
        $this->row($claim);
        $stranger = $this->makeUser(['name' => 'Budi']);

        foreach (["reimbursement-driver/{$claim->id}", "reimbursement-driver/{$claim->id}/edit", "get-reimbursement-driver/{$claim->id}"] as $url) {
            $this->actingAs($stranger)->get($url)->assertStatus(403);
        }
        // Isi print sendiri memakai SQL khusus MySQL, jadi di sini cukup penolakannya.
        $this->actingAs($stranger)->get("reimbursement-driver-print?selected={$claim->id}")->assertOk()->assertSee('Data not found');

        foreach ([$this->driver, $this->head, $this->makeUser(['jabatan' => 'Finance'])] as $user) {
            $this->actingAs($user)->get("reimbursement-driver/{$claim->id}")->assertOk()->assertSee('rahasia-dodi');
        }
    }

    public function test_print_stamps_follow_the_claim_not_the_url()
    {
        $claim = $this->claim(0);
        $render = function () use ($claim) {
            return view('print.driver-reimbursement-checkbox', [
                'data' => [(object) $claim->fresh()->getAttributes()], 'detail' => [], 'user' => $this->driver,
                'start_date' => '-', 'end_date' => '-',
                'total_toll' => 0, 'total_parking' => 0, 'total_gasoline' => 0, 'total_others' => 0, 'total' => 0,
            ])->render();
        };

        $_GET['status'] = '5';
        $pending = $render();
        unset($_GET['status']);
        $claim->update(['status' => 1, 'mengetahui_op' => 'Kepala']);

        $this->assertStringNotContainsString('ttd.png', $pending);
        $this->assertStringContainsString('ttd.png', $render());
    }

    public function test_payment_type_typed_by_the_driver_is_escaped_in_the_lists()
    {
        $this->row($this->claim(0), ['payment_type' => '<img src=x onerror=alert(1)>']);

        foreach (['reimbursement-driver' => $this->driver, 'reimbursement-driver-approval' => $this->makeUser(['jabatan' => 'Finance'])] as $url => $user) {
            $data = $this->actingAs($user)->get($url, ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()->json('data');
            $this->assertSame('&lt;img src=x onerror=alert(1)&gt;', $data[0]['payment_type']);
        }
    }
}
