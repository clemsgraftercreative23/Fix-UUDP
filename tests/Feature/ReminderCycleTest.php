<?php

namespace Tests\Feature;

use App\Repositories\ApprovalReminderRepository;
use App\Services\ApprovalReminder\ApprovalReminderService;
use App\Services\ApprovalReminder\FonnteClient;
use App\Support\FonnteMessenger;
use App\Reimbursement;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\InMemorySchema;
use Tests\TestCase;

class ReminderCycleTest extends TestCase
{
    use InMemorySchema;

    private $fonnte;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createInMemorySchema(['users', 'reimbursement', 'approval_reminders', 'approval_reminder_logs']);
        // Di produksi index ini yang mencegah satu jadwal terkirim dua kali.
        DB::statement('CREATE UNIQUE INDEX approval_reminder_logs_unique_schedule ON approval_reminder_logs (approval_reminder_id, scheduled_for)');
        config([
            'approval_reminder.initial_delay_minutes' => 30,
            'approval_reminder.repeat_interval_minutes' => 30,
            'approval_reminder.max_duration_minutes' => 720,
        ]);

        $this->fonnte = new class extends FonnteClient {
            public $sent = [];

            public function send(string $target, string $message): array
            {
                if (FonnteMessenger::normalizePhone($target) === null) {
                    throw new \RuntimeException('invalid phone');
                }
                $this->sent[] = Carbon::now()->format('H:i') . ' ' . $target;

                return ['status' => true];
            }
        };
        $this->app->instance(FonnteClient::class, $this->fonnte);

        $head = $this->makeUser(['jabatan' => 'Direktur Operasional', 'phoneNumber' => '0811111111']);
        $this->makeUser(['jabatan' => 'Finance', 'phoneNumber' => '0822222222']);
        $this->makeUser(['id' => 100, 'phoneNumber' => '0833333333', 'id_approval' => $head->id]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function claim(string $createdAt, int $status, ?string $updatedAt = null): void
    {
        DB::table('reimbursement')->insert([
            'id' => 1, 'id_user' => 100, 'status' => $status, 'reimbursement_type' => 3, 'no_reimbursement' => 'R-1',
            'created_at' => $createdAt, 'updated_at' => $updatedAt ?: $createdAt,
        ]);
    }

    private function moveTo(int $status, string $at): void
    {
        DB::table('reimbursement')->where('id', 1)->update(['status' => $status, 'updated_at' => $at]);
    }

    /** Menjalankan scheduler tiap 5 menit pada rentang waktu itu; mengembalikan reminder yang terkirim. */
    private function runScheduler(string $from, string $to): array
    {
        $this->fonnte->sent = [];
        for ($time = Carbon::parse($from); $time <= Carbon::parse($to); $time->addMinutes(5)) {
            Carbon::setTestNow($time->copy());
            $this->app->make(ApprovalReminderService::class)->processReimbursementReminders();
        }

        return $this->fonnte->sent;
    }

    public function test_next_approver_is_reminded_even_when_the_claim_is_older_than_12_hours(): void
    {
        $this->claim('2026-12-01 16:00:00', 0);
        $this->runScheduler('2026-12-01 16:00', '2026-12-02 05:55');

        $this->moveTo(1, '2026-12-02 06:00:00');

        $this->assertSame(
            ['06:30 0822222222', '07:00 0822222222'],
            $this->runScheduler('2026-12-02 06:00', '2026-12-02 07:05')
        );
    }

    public function test_reminders_stop_after_the_maximum_duration_and_do_not_restart(): void
    {
        $this->claim('2026-12-01 08:00:00', 0);
        $this->runScheduler('2026-12-01 08:00', '2026-12-01 20:00');

        $this->assertSame([], $this->runScheduler('2026-12-01 20:05', '2026-12-03 08:00'));
    }

    public function test_resubmitted_claim_is_reminded_again(): void
    {
        $this->claim('2026-12-01 09:00:00', 0);
        $this->runScheduler('2026-12-01 09:00', '2026-12-01 09:40');
        $this->moveTo(9, '2026-12-01 09:45:00');
        $this->runScheduler('2026-12-01 09:45', '2026-12-01 10:00');
        $this->moveTo(0, '2026-12-01 10:05:00');

        $this->assertSame(['10:35 0811111111'], $this->runScheduler('2026-12-01 10:05', '2026-12-01 10:40'));
    }

    public function test_claim_resubmitted_after_its_reminder_expired_is_reminded_again(): void
    {
        $this->claim('2026-12-01 08:00:00', 0);
        $this->runScheduler('2026-12-01 08:00', '2026-12-01 21:00');
        $this->moveTo(9, '2026-12-02 08:00:00');
        $this->runScheduler('2026-12-02 08:00', '2026-12-02 08:05');
        $this->moveTo(0, '2026-12-02 09:00:00');

        $this->assertSame(['09:30 0811111111'], $this->runScheduler('2026-12-02 09:00', '2026-12-02 09:35'));
    }

    public function test_draft_submitted_days_later_is_reminded(): void
    {
        $this->claim('2026-12-01 09:00:00', 0, '2026-12-05 09:00:00');

        $this->assertSame(['09:30 0811111111'], $this->runScheduler('2026-12-05 09:00', '2026-12-05 09:35'));
    }

    public function test_rolled_back_claim_is_reminded_again(): void
    {
        $this->claim('2026-12-01 08:00:00', 1);
        $this->runScheduler('2026-12-01 08:00', '2026-12-01 21:00');
        Carbon::setTestNow('2026-12-02 09:00:00');
        $this->moveTo(0, '2026-12-02 09:00:00');
        (new ApprovalReminderRepository())->restartAfterRollback(Reimbursement::find(1));

        $this->assertSame(['09:30 0811111111'], $this->runScheduler('2026-12-02 09:00', '2026-12-02 09:35'));
    }

    public function test_one_malformed_phone_does_not_repeat_messages_to_the_others(): void
    {
        $this->makeUser(['name' => 'Tanpa Nomor', 'jabatan' => 'Finance', 'phoneNumber' => '-']);
        $this->claim('2026-12-01 09:00:00', 1);

        $this->assertSame(['09:30 0822222222'], $this->runScheduler('2026-12-01 09:00', '2026-12-01 09:35'));

        $log = DB::table('approval_reminder_logs')->first();
        $this->assertSame('sent', $log->status);
        $this->assertEquals(1, $log->recipient_count);
        $this->assertSame('Tanpa Nomor: invalid phone', $log->error_message);
    }

    public function test_message_rejected_by_fonnte_is_not_recorded_as_sent(): void
    {
        $this->app->instance(FonnteClient::class, new FonnteClient());
        config(['services.fonnte.token' => 'x']);
        \Curl::shouldReceive('to->withHeaders->withData->post')->andReturn('{"status":false,"reason":"invalid token"}');
        $this->claim('2026-12-01 09:00:00', 1);

        $this->runScheduler('2026-12-01 09:00', '2026-12-01 09:35');

        $log = DB::table('approval_reminder_logs')->first();
        $this->assertSame('failed', $log->status);
        $this->assertStringContainsString('invalid token', $log->error_message);
        $this->assertEquals(0, DB::table('approval_reminders')->value('send_count'));
    }
}
