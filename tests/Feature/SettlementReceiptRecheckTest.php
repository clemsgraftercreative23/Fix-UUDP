<?php

namespace Tests\Feature;

use App\Support\GeminiOcrClient;
use App\Support\ReceiptOcrVerifier;
use Illuminate\Support\Facades\DB;
use Tests\InMemorySchema;
use Tests\TestCase;

class SettlementReceiptRecheckTest extends TestCase
{
    use InMemorySchema;

    private $file;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createInMemorySchema(['reimbursement_attachments']);

        $this->file = 'test_' . uniqid() . '.png';
        file_put_contents(public_path('images/file_bukti/' . $this->file), base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
    }

    protected function tearDown(): void
    {
        @unlink(public_path('images/file_bukti/' . $this->file));
        parent::tearDown();
    }

    private function recheck(string $status, $checkedAt): string
    {
        DB::table('reimbursement_attachments')->insert([
            'reimbursement_id' => 1, 'module' => 'travel', 'detail_type' => 'reimbursement_travel_details', 'detail_id' => 9,
            'file_name' => $this->file, 'ocr_status' => $status, 'ocr_checked_at' => $checkedAt,
        ]);
        $client = $this->createMock(GeminiOcrClient::class);
        $client->method('isConfigured')->willReturn(true);
        $client->method('extract')->willReturn(['ok' => true, 'no_invoice' => 'INV-77', 'amount' => 1000.0, 'transaction_date' => '2026-12-01']);

        return (new ReceiptOcrVerifier($client))->backfillUncheckedAttachment('reimbursement_travel_details', 9);
    }

    public function test_receipt_skipped_while_ocr_was_down_is_checked_later(): void
    {
        $this->assertNotSame('', $this->recheck('unavailable', now()->subHours(2)));
        $this->assertSame('read', DB::table('reimbursement_attachments')->value('ocr_status'));
    }

    public function test_receipt_is_not_rechecked_right_away_or_after_a_real_result(): void
    {
        $this->assertSame('', $this->recheck('unavailable', now()->subMinutes(5)));
        DB::table('reimbursement_attachments')->delete();
        $this->assertSame('', $this->recheck('not_receipt', now()->subDays(2)));
    }
}
