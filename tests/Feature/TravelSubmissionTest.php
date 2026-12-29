<?php

namespace Tests\Feature;

use App\Http\Controllers\TravelReimbursementController;
use App\Reimbursement;
use App\ReimbursementAttachment;
use App\ReimbursementTravel;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use ReflectionMethod;
use Tests\CreatesTravelClaims;
use Tests\TestCase;

/** Uang saku, bukti, dan cek duplikat saat klaim travel disimpan/diajukan. */
class TravelSubmissionTest extends TestCase
{
    use CreatesTravelClaims;

    private $head;
    private $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTravel();
        $this->head = $this->makeUser(['name' => 'Kepala', 'jabatan' => 'Direktur Operasional']);
        $this->owner = $this->makeUser(['name' => 'Pengaju', 'id_approval' => $this->head->id]);
    }

    private function store(array $legs, string $button = 'save', array $rates = [['code' => 'IDR', 'rate' => '1']], $user = null)
    {
        return $this->submitForm($user ?? $this->owner, 'reimbursement-travel', [
            'travel_type' => 'Domestic',
            'remark' => 'Dinas',
            'reimbursement_department_id' => 1,
            'rates' => $rates,
            'reimburse' => $legs,
            $button => '',
        ]);
    }

    /** PNG 1x1; $salt membuat isi (dan hash) file berbeda. */
    private function photo(string $salt = ''): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'travel');
        file_put_contents($path, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==') . $salt);

        return new UploadedFile($path, 'struk.png', 'image/png', null, true);
    }

    private function hashOf(string $salt = ''): string
    {
        return hash_file('sha256', $this->photo($salt)->getRealPath());
    }

    private function enableOcr(): void
    {
        DB::table('app_settings')->insert(['key' => 'travel_ocr_check_enabled', 'value' => '1']);
    }

    public function testResubmittingARejectedClaimClearsTheOldSignatures()
    {
        $claim = $this->makeTravelClaim($this->owner, 9, [
            'mengetahui_op' => 'Kepala', 'mengetahui_finance' => 'HR', 'menyetujui_finance_supervisor' => 'Spv',
            'reject_reason' => 'Salah nominal', 'reject_by' => '3',
        ]);

        // Draft dulu, baru diajukan: tanda tangan lama tetap harus hilang.
        $this->updateAll($this->owner, $claim, 'save_draft')->assertOk();
        $this->updateAll($this->owner, $claim, 'save', [$this->leg($claim->travels()->first(), [], '900.000,00')])->assertOk();

        $now = $claim->fresh();
        $this->assertSame(0, (int) $now->status);
        $this->assertEquals(1050000, $now->nominal_pengajuan);
        $this->assertSame(['-', '-', '-'], [$now->mengetahui_op, $now->mengetahui_finance, $now->mengetahui_owner]);
        $this->assertNull($now->menyetujui_finance_supervisor);
        $this->assertNull($now->reject_reason);
        $this->assertNull($now->reject_by);
    }

    public function testAllowanceComesFromTheMasterRateNotTheBrowser()
    {
        $this->store([$this->leg(null, ['allowance' => '20.000.000,00', 'total' => '20.500.000,00'])])->assertOk();
        $claim = Reimbursement::first();
        $this->assertEquals(150000, $claim->travels()->value('allowance'));
        $this->assertEquals(650000, $claim->nominal_pengajuan);
        $this->assertEquals(150000, $claim->allowance_cash);

        // Kurs dikoreksi setelah trip type dipilih: uang saku ikut kurs yang disimpan.
        $rates = [['code' => 'IDR', 'rate' => '1'], ['code' => 'USD', 'rate' => '16.500,00']];
        $this->store([$this->leg(null, ['date' => '2026-10-02', 'trip_type_id' => '2', 'allowance' => '750.000,00'])], 'save', $rates)->assertOk();
        $this->assertEquals(50 * 16500, ReimbursementTravel::orderByDesc('id')->value('allowance'));

        // Trip type "None" tidak punya uang saku, juga saat hari yang sudah ada diedit.
        $draft = $this->makeTravelClaim($this->owner, 10, [], '2026-10-03');
        $this->updateAll($this->owner, $draft, 'save_draft', [$this->leg($draft->travels()->first(), ['trip_type_id' => '0', 'allowance' => '5.000.000,00'])])->assertOk();
        $this->assertEquals(0, $draft->travels()->value('allowance'));
    }

    public function testMissingExchangeRateBlocksSubmitButNotDraft()
    {
        $rates = [['code' => 'IDR', 'rate' => '1'], ['code' => 'USD', 'rate' => '']];
        $leg = $this->leg(null);
        $leg['detail'][0]['currency'] = 'USD';

        $this->store([$leg], 'save', $rates)->assertStatus(422)->assertJsonValidationErrors('rates');
        $this->assertSame(0, Reimbursement::count());
        $this->store([$leg], 'save_draft', $rates)->assertOk();
    }

    public function testAllowanceOnlyChoiceSurvivesTheFirstSave()
    {
        $this->store([$this->leg(null, ['allowance_only' => '1', 'detail' => [['cost_type_id' => '']]])], 'save_draft')->assertOk();
        $this->assertEquals(1, ReimbursementTravel::value('allowance_only'));
    }

    public function testTripDatesAreCheckedAgainstTheClaimOwner()
    {
        // Kepala ikut perjalanan yang sama; itu tidak menghalangi koreksinya.
        $this->makeTravelClaim($this->head, 1);
        $claim = $this->makeTravelClaim($this->owner, 0);
        $this->updateAll($this->head, $claim, 'save')->assertOk();

        // Tanggal yang sudah diklaim pemilik klaim tetap ditolak, juga oleh approver.
        $this->makeTravelClaim($this->owner, 0, [], '2026-10-09');
        $this->updateAll($this->head, $claim, 'save', [$this->leg($claim->travels()->first(), ['date' => '2026-10-09'])])->assertStatus(422);
        $this->assertSame('2026-10-01', substr((string) $claim->travels()->value('date'), 0, 10));
    }

    public function testTwoDraftsWithTheSameInvoiceCannotBothBeSubmitted()
    {
        $this->enableOcr();
        $colleague = $this->makeUser(['name' => 'Sekamar', 'id_approval' => $this->head->id]);
        $first = $this->makeTravelClaim($this->owner, 10);
        $second = $this->makeTravelClaim($colleague, 10);
        ReimbursementTravel::query()->update(['no_invoice' => 'INV-77']);

        $this->updateAll($this->owner, $first, 'save')->assertOk();
        $this->updateAll($colleague, $second, 'save')->assertStatus(422)->assertJsonValidationErrors('evidence');
        $this->assertSame(10, (int) $second->fresh()->status);

        // Nominal lain dari nota yang sama (nota dibagi) bukan duplikat.
        $this->updateAll($colleague, $second, 'save', [$this->leg($second->travels()->first(), [], '250.000,00')])->assertOk();
        // Klaim yang sudah jalan tidak menabrak dirinya sendiri.
        $this->updateAll($this->head, $first, 'save')->assertOk();
    }

    public function testReceiptOfARejectedOrDraftClaimCanBeUsedAgain()
    {
        foreach ([9 => 200, 10 => 200, 0 => 422] as $status => $expected) {
            Reimbursement::query()->delete();
            ReimbursementAttachment::query()->delete();
            $old = $this->makeTravelClaim($this->owner, $status, [], '2026-08-01');
            $this->attach($old, 'reimbursement_travel', $old->travels()->value('id'), ['file_hash' => $this->hashOf()]);

            $this->store([$this->leg(null, ['files' => [$this->photo()], 'file_types' => ['invoice']])])->assertStatus($expected);
        }
    }

    public function testTwoDraftsWithTheSamePhotoCannotBothBeSubmitted()
    {
        $first = $this->makeTravelClaim($this->owner, 10);
        $second = $this->makeTravelClaim($this->owner, 10, [], '2026-10-02');
        foreach ([$first, $second] as $claim) {
            $file = $this->attach($claim, 'reimbursement_travel', $claim->travels()->value('id'), ['file_hash' => 'sama']);
            $legs[$claim->id] = [$this->leg($claim->travels()->first(), ['keep_day_attachment_ids' => [$file->id]])];
        }

        $this->updateAll($this->owner, $first, 'save', $legs[$first->id])->assertOk();
        $this->updateAll($this->owner, $second, 'save', $legs[$second->id])->assertStatus(422);
        $this->assertSame(10, (int) $second->fresh()->status);
    }

    public function testRemovedReceiptCanBeUploadedAgainOnTheSameDayButNotOnAnother()
    {
        $claim = $this->makeTravelClaim($this->owner, 10);
        $day = $claim->travels()->first();
        $this->attach($claim, 'reimbursement_travel', $day->id, ['file_hash' => $this->hashOf()]);

        // Lampiran lama tidak dikirim balik (dihapus user), foto yang sama diunggah ulang.
        $this->updateAll($this->owner, $claim, 'save_draft', [$this->leg($day, ['files' => [$this->photo()], 'file_types' => ['invoice']])])->assertOk();
        $this->assertSame(1, ReimbursementAttachment::where('detail_id', $day->id)->count());

        $kept = ReimbursementAttachment::first()->id;
        $this->updateAll($this->owner, $claim, 'save_draft', [
            $this->leg($day, ['keep_day_attachment_ids' => [$kept]]),
            $this->leg(null, ['date' => '2026-10-02', 'files' => [$this->photo()], 'file_types' => ['invoice']]),
        ])->assertStatus(422);
    }

    public function testKeptReceiptKeepsItsHashAndOcrResult()
    {
        $claim = $this->makeTravelClaim($this->owner, 10);
        $day = $claim->travels()->first();
        $file = $this->attach($claim, 'reimbursement_travel_details', $day->details()->value('id'), [
            'file_hash' => 'abc', 'ocr_status' => 'read', 'ocr_extracted_no_invoice' => 'INV-1', 'doc_type' => 'proof',
        ]);

        $leg = $this->leg($day, ['keep_attachment_ids' => [[$file->id]], 'keep_attachment_present' => ['1']]);
        $this->updateAll($this->owner, $claim, 'save_draft', [$leg])->assertOk();

        $copy = ReimbursementAttachment::where('detail_type', 'reimbursement_travel_details')->first();
        $this->assertSame((int) $day->details()->value('id'), (int) $copy->detail_id);
        $this->assertSame(['abc', 'read', 'INV-1', 'proof'], [$copy->file_hash, $copy->ocr_status, $copy->ocr_extracted_no_invoice, $copy->doc_type]);
    }

    public function testDeletedDayTakesItsReceiptWithIt()
    {
        $claim = $this->makeTravelClaim($this->owner, 10);
        $kept = $claim->travels()->first();
        $deleted = $this->addTravelDay($claim, '2026-10-02');
        $row = $this->attach($claim, 'reimbursement_travel_details', $deleted->details()->value('id'));
        $general = $this->attach($claim, 'reimbursement_travel', $deleted->id);
        $shared = $this->attach($claim, 'reimbursement_travel', $deleted->id);
        $this->attach($claim, 'reimbursement_travel', $kept->id, ['file_name' => $shared->file_name]);
        foreach ([$row, $general, $shared] as $file) {
            touch(public_path('images/file_bukti/' . $file->file_name));
        }

        $this->actingAs($this->owner)->post("reimbursement-travel/delete-item/{$claim->id}/{$deleted->id}");
        // Halaman edit yang dibuka sesudahnya dulu menempelkan nota itu ke hotel di hari lain.
        $this->get("reimbursement-travel/add-item/{$claim->id}/{$kept->id}")->assertOk();

        $this->assertSame([$shared->file_name], ReimbursementAttachment::where('reimbursement_id', $claim->id)->pluck('file_name')->all());
        $this->assertSame('', (string) $kept->details()->value('evidence'));
        $this->assertFileDoesNotExist(public_path('images/file_bukti/' . $row->file_name));
        $this->assertFileDoesNotExist(public_path('images/file_bukti/' . $general->file_name));
        $this->assertFileExists(public_path('images/file_bukti/' . $shared->file_name));
    }

    public function testSupportingProofIsLeftOutOfTheOcrCheck()
    {
        $request = Request::create('/', 'POST',
            ['reimburse' => [['file_types' => ['invoice', 'proof']]]], [],
            ['reimburse' => [['files' => [$this->photo('a'), $this->photo('b')]]]]
        );
        $collect = new ReflectionMethod(TravelReimbursementController::class, 'collectAllSubmissionFiles');
        $collect->setAccessible(true);

        $this->assertCount(1, $collect->invoke($this->app->make(TravelReimbursementController::class), $request));
    }
}
