<?php

namespace Tests\Feature;

use App\Http\Middleware\VerifyCsrfToken;
use App\Services\Accurate\AccurateApiTokenClient;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\InMemorySchema;
use Tests\TestCase;

/** Pengajuan (cash advance) -> pencairan -> pertanggungjawaban, lewat route asli. */
class CashAdvanceTest extends TestCase
{
    use InMemorySchema;

    private $publicPath;
    private $accurate;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createInMemorySchema();
        $this->withoutMiddleware(VerifyCsrfToken::class);

        $this->publicPath = sys_get_temp_dir() . '/uudp-test-' . uniqid();
        mkdir($this->publicPath . '/images/file_bukti', 0777, true);
        mkdir($this->publicPath . '/images/pertanggungjawaban', 0777, true);
        $this->app->bind('path.public', function () {
            return $this->publicPath;
        });

        // Accurate palsu: mencatat panggilan, tidak pernah ke jaringan.
        $this->accurate = new class extends AccurateApiTokenClient {
            public $calls = [];
            public $accept = true;
            public $answer;
            public function __construct() {}
            public function isConfigured() { return true; }
            public function request($method, $path, $rawBody = null)
            {
                $this->calls[] = [$method, $path, json_decode((string) $rawBody, true)];

                if ($this->answer) {
                    return $this->answer;
                }

                return $this->accept
                    ? ['ok' => true, 'status' => 200, 'body' => '{"s":true}', 'error' => null]
                    : ['ok' => false, 'status' => 200, 'body' => '{"s":false,"d":["Periode sudah ditutup"]}', 'error' => null];
            }
        };
        $this->app->instance(AccurateApiTokenClient::class, $this->accurate);

        DB::table('master_project')->insert(['id' => 1, 'no_project' => 'P1', 'nama' => 'Proyek', 'keterangan' => '-', 'id_project' => 77]);
        DB::table('departemen')->insert(['id' => 3, 'id_dep' => 1700, 'nama_departemen' => 'Sales']);
    }

    private function pengajuan(array $attributes = []): int
    {
        return DB::table('pengajuan')->insertGetId($attributes + [
            'no_pengajuan' => 'UUDP.P1.0000', 'id_project' => 1, 'id_user' => 0, 'nominal_pengajuan' => 1000000, 'status' => 0,
        ]);
    }

    private function pengajuanStatus(int $id)
    {
        return (int) DB::table('pengajuan')->find($id)->status;
    }

    public function test_employee_cannot_approve_at_any_step()
    {
        $budi = $this->makeUser();
        $this->makeUser(['jabatan' => 'Finance Supervisor']);
        $this->makeUser(['jabatan' => 'Owner']);

        foreach (['update' => 0, 'approvefinace' => 1, 'approvefinancesupervisor' => 2, 'approveowner' => 3] as $action => $status) {
            $id = $this->pengajuan(['id_user' => $budi->id, 'status' => $status]);
            $this->actingAs($budi)->postJson('/pengajuan/' . $action, [
                'id_pengajuan' => $id, 'total_pengajuan' => '1', 'nominal_termin' => ['100'], 'date' => ['2026-01-01'],
            ])->assertStatus(403);
            $this->assertSame($status, $this->pengajuanStatus($id), $action);
        }
        $this->assertSame(0, DB::table('pencairan')->count());
    }

    public function test_full_flow_moves_one_step_at_a_time_and_only_once()
    {
        $budi = $this->makeUser();
        $head = $this->makeUser(['jabatan' => 'Direktur Operasional']);
        $finance = $this->makeUser(['jabatan' => 'Finance']);
        $supervisor = $this->makeUser(['jabatan' => 'Finance Supervisor']);
        $owner = $this->makeUser(['jabatan' => 'Owner']);
        $id = $this->pengajuan(['id_user' => $budi->id]);
        $line = DB::table('list_pengajuan')->insertGetId(['id_pengajuan' => $id, 'nominal_pengajuan' => 1000000]);
        $foreign = DB::table('list_pengajuan')->insertGetId(['id_pengajuan' => 999, 'nominal_pengajuan' => 5]);
        $termin = ['id_pengajuan' => $id, 'nominal_termin' => ['60', '40'], 'date' => ['2026-01-01', '2026-02-01']];

        // Owner tidak bisa melompati tahap.
        $this->actingAs($owner)->postJson('/pengajuan/approveowner', $termin)->assertStatus(422);

        $this->actingAs($head)->postJson('/pengajuan/update', [
            'id_pengajuan' => $id, 'total_pengajuan' => '9.999.999', 'id_list' => [$line, $foreign], 'nominal_pengajuan' => ['750.000,00', '0'],
        ])->assertStatus(200);
        $this->assertSame(1, $this->pengajuanStatus($id));
        $this->assertEquals(750000, DB::table('pengajuan')->find($id)->nominal_pengajuan);
        $this->assertEquals(5, DB::table('list_pengajuan')->find($foreign)->nominal_pengajuan);

        $this->actingAs($finance)->postJson('/pengajuan/approvefinace', ['id_pengajuan' => $id])->assertStatus(200);
        $this->actingAs($supervisor)->postJson('/pengajuan/approvefinancesupervisor', ['id_pengajuan' => $id])->assertStatus(200);
        $this->actingAs($owner)->postJson('/pengajuan/approveowner', $termin)->assertStatus(200);
        $this->actingAs($owner)->postJson('/pengajuan/approveowner', $termin)->assertStatus(422);

        $this->assertSame(4, $this->pengajuanStatus($id));
        $this->assertEquals(100, DB::table('pencairan')->where('id_pengajuan', $id)->sum('nominal'));
    }

    public function test_termin_may_not_exceed_100_percent()
    {
        $owner = $this->makeUser(['jabatan' => 'Owner']);
        $id = $this->pengajuan(['status' => 3]);

        $this->actingAs($owner)->postJson('/pengajuan/approveowner', ['id_pengajuan' => $id, 'nominal_termin' => ['80', '80'], 'date' => ['', '']])->assertStatus(422);
        $this->assertSame(3, $this->pengajuanStatus($id));
    }

    public function test_numbers_are_unique_and_total_comes_from_the_lines()
    {
        $budi = $this->makeUser();
        $form = [
            'id_project' => 1, 'no_pengajuan' => 'UUDP.P1.0000', 'total_pengajuan' => '99.000.000',
            'id_kelompok' => [1, 2], 'id_daftar' => [1, 2], 'id_budget' => ['0', '0'], 'keterangan_pengajuan' => ['a', 'b'],
            'nominal_pengajuan' => ['100.000', '50.000'],
        ];
        $this->actingAs($budi)->postJson('/pengajuan/add', $form)->assertStatus(200);
        $this->actingAs($budi)->postJson('/pengajuan/add', $form)->assertStatus(200);

        $rows = DB::table('pengajuan')->get();
        $this->assertCount(2, $rows->pluck('no_pengajuan')->unique());
        $this->assertEquals([150000, 150000], $rows->pluck('nominal_pengajuan')->all());
        $this->assertSame(4, DB::table('list_pengajuan')->count());
    }

    private function paymentForm(int $terminId, UploadedFile $file): array
    {
        return [
            'id' => $terminId, 'metode' => '11100', 'sumber' => '11101', 'penerima' => 'Budi', 'bank' => 'BCA', 'no_rek' => '1',
            'transDate' => '05/03/2026', 'ammount' => '99.000.000', 'description' => 'x', 'departmentName' => 'UMUM PROYEK', 'file_bukti' => $file,
        ];
    }

    public function test_payment_is_finance_only_and_rejects_scripts()
    {
        $id = $this->pengajuan(['status' => 4]);
        $termin = DB::table('pencairan')->insertGetId(['id_pengajuan' => $id, 'nominal' => 40, 'status' => 0]);
        file_put_contents($this->publicPath . '/x.php', '<?php echo 1;');
        $script = new UploadedFile($this->publicPath . '/x.php', 'x.php', null, null, true);

        $this->actingAs($this->makeUser())->post('/storePayment', $this->paymentForm($termin, UploadedFile::fake()->image('a.jpg')))->assertStatus(403);
        $this->actingAs($this->makeUser(['jabatan' => 'Finance']))->post('/storePayment', $this->paymentForm($termin, $script))->assertJsonStructure(['errors']);

        $this->assertSame([], glob($this->publicPath . '/images/file_bukti/*'));
        $this->assertSame([], $this->accurate->calls);
    }

    public function test_payment_uses_stored_amount_and_posts_once()
    {
        $budi = $this->makeUser(['username' => 'E.001']);
        $finance = $this->makeUser(['jabatan' => 'Finance']);
        $id = $this->pengajuan(['id_user' => $budi->id, 'status' => 4]);
        $termin = DB::table('pencairan')->insertGetId(['id_pengajuan' => $id, 'nominal' => 40, 'status' => 0]);

        $this->actingAs($finance)->post('/storePayment', $this->paymentForm($termin, UploadedFile::fake()->image('a.jpg')))->assertJson(['success' => true]);
        $this->actingAs($finance)->post('/storePayment', $this->paymentForm($termin, UploadedFile::fake()->image('a.jpg')))->assertStatus(422);

        $this->assertCount(1, $this->accurate->calls);
        $this->assertEquals(400000, $this->accurate->calls[0][2]['detailJournalVoucher'][0]['amount']);
        $this->assertSame('E.001', $this->accurate->calls[0][2]['detailJournalVoucher'][0]['employeeNo']);
        $detail = DB::table('detail_pencairan')->get();
        $this->assertCount(1, $detail);
        $this->assertSame('2026-03-05', $detail[0]->tgl_pencairan);
        $this->assertEquals(600000, DB::table('pengajuan')->find($id)->sisa_pengajuan);
    }

    public function test_payment_is_rolled_back_when_accurate_rejects_it()
    {
        $this->accurate->accept = false;
        $id = $this->pengajuan(['status' => 4]);
        $termin = DB::table('pencairan')->insertGetId(['id_pengajuan' => $id, 'nominal' => 100, 'status' => 0]);

        $response = $this->actingAs($this->makeUser(['jabatan' => 'Finance']))->post('/storePayment', $this->paymentForm($termin, UploadedFile::fake()->image('a.jpg')));

        $this->assertStringContainsString('Periode sudah ditutup', $response->json('errors')[0]);
        $this->assertSame('0', (string) DB::table('pencairan')->find($termin)->status);
        $this->assertSame(0, DB::table('detail_pencairan')->count());
        $this->assertSame([], glob($this->publicPath . '/images/file_bukti/*'));
    }

    public function test_payment_warns_before_retrying_when_the_accurate_answer_is_lost()
    {
        $this->accurate->answer = ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'timeout', 'outcome_unknown' => true];
        $id = $this->pengajuan(['status' => 4]);
        $termin = DB::table('pencairan')->insertGetId(['id_pengajuan' => $id, 'nominal' => 100, 'status' => 0]);

        $response = $this->actingAs($this->makeUser(['jabatan' => 'Finance']))->post('/storePayment', $this->paymentForm($termin, UploadedFile::fake()->image('a.jpg')));

        $this->assertStringContainsString('Cek dulu di Accurate', $response->json('errors')[0]);
        $this->assertCount(1, $this->accurate->calls);
    }

    public function test_paid_termin_cannot_be_deleted_or_changed()
    {
        $id = $this->pengajuan(['status' => 4]);
        $paid = DB::table('pencairan')->insertGetId(['id_pengajuan' => $id, 'nominal' => 60, 'status' => 1]);
        $open = DB::table('pencairan')->insertGetId(['id_pengajuan' => $id, 'nominal' => 40, 'status' => 0]);
        $owner = $this->makeUser(['jabatan' => 'Owner']);

        $this->actingAs($this->makeUser())->postJson("/pencairan/deletetermin/$open")->assertStatus(403);
        $this->actingAs($owner)->postJson("/pencairan/deletetermin/$paid")->assertStatus(422);
        $this->actingAs($owner)->getJson("/pencairan/deletetermin/$open")->assertStatus(405);
        $this->actingAs($owner)->postJson('/pencairan/termin', ['id_termins' => [$paid, $open], 'nominal_termin' => ['10', '40'], 'status' => ['0', '1'], 'date' => ['', '']])->assertStatus(200);

        $this->assertEquals([60, 40], DB::table('pencairan')->orderBy('id')->pluck('nominal')->all());
        $this->assertEquals([1, 0], DB::table('pencairan')->orderBy('id')->pluck('status')->all());
    }

    public function test_new_evidence_stays_on_the_report_being_edited()
    {
        $budi = $this->makeUser(['departmentId' => 3]);
        $id = $this->pengajuan(['id_user' => $budi->id, 'status' => 4]);
        $list = DB::table('list_pengajuan')->insertGetId(['id_pengajuan' => $id, 'nominal_pengajuan' => 1000000]);
        $mine = DB::table('pertanggungjawaban')->insertGetId(['id_pengajuan' => $id, 'id_listpengajuan' => $list, 'deskripsi' => 'lama']);
        DB::table('pertanggungjawaban')->insert(['id_pengajuan' => 999, 'id_listpengajuan' => 999, 'deskripsi' => 'milik orang lain']);

        // Tanpa field id_departemen, persis seperti form-nya.
        $this->actingAs($budi)->post('/pertanggungjawaban/change', [
            'id_pertanggungjawaban' => $mine, 'deskripsi' => 'baru', 'nominal_realisasi' => ['250.000'], 'images' => [UploadedFile::fake()->image('nota.png')],
        ])->assertJson(['success' => true]);

        $row = DB::table('detail_pertanggungjawaban')->first();
        $this->assertEquals($mine, $row->id_pertanggungjawaban);
        $this->assertEquals(250000, $row->nominal_realisasi);
        $this->assertEquals(1700, $row->id_departemen, 'harus departemen.id_dep, kunci yang dipakai saat dibaca');
    }

    public function test_accountability_belongs_to_the_submitter()
    {
        $budi = $this->makeUser();
        $id = $this->pengajuan(['id_user' => $this->makeUser()->id, 'status' => 4]);
        $list = DB::table('list_pengajuan')->insertGetId(['id_pengajuan' => $id, 'nominal_pengajuan' => 1000000]);
        $detail = DB::table('detail_pertanggungjawaban')->insertGetId(['id_pengajuan' => $id, 'nominal_realisasi' => 5]);

        $this->actingAs($budi);
        $this->post('/pertanggungjawaban', ['id_listpengajuan' => $list, 'deskripsi' => 'x', 'nominal_realisasi' => ['1'], 'images' => [UploadedFile::fake()->image('a.png')]])->assertStatus(403);
        $this->post('/pertanggungjawaban-finish', ['id_pengajuan' => $id])->assertStatus(403);
        $this->post('/pertanggungjawaban/deleteData', ['id' => $detail])->assertStatus(403);
        $this->get("/pencairan/cektermin/$id")->assertStatus(403);
        $this->get("/pengajuan/detail/$id")->assertStatus(403);
        $this->assertSame(1, DB::table('detail_pertanggungjawaban')->count());
    }

    public function test_finish_computes_the_remainder_and_runs_once()
    {
        $budi = $this->makeUser(['departmentId' => 3]);
        $id = $this->pengajuan(['id_user' => $budi->id, 'status' => 4]);
        DB::table('list_pengajuan')->insert(['id_pengajuan' => $id, 'nominal_pengajuan' => 1000000, 'status_pertanggungjawaban' => 1]);
        DB::table('detail_pertanggungjawaban')->insert(['id_pengajuan' => $id, 'nominal_realisasi' => 900000, 'status_tambahan' => 0]);
        $form = ['id_pengajuan' => $id, 'nominal_sisa' => '1', 'nominal_total' => '1', 'metode' => 'a', 'sumber' => 'b', 'judul' => 'j', 'tanggal_pertanggungjawaban' => '25-12-2026'];

        $this->actingAs($budi)->post('/pertanggungjawaban-finish', ['judul' => ''] + $form)->assertJsonStructure(['errors']);
        $this->assertSame(0, DB::table('finish_pertanggungjawaban')->count());

        $this->actingAs($budi)->post('/pertanggungjawaban-finish', $form)->assertJson(['success' => true]);
        $this->actingAs($budi)->post('/pertanggungjawaban-finish', $form)->assertStatus(422);

        $finish = DB::table('finish_pertanggungjawaban')->get();
        $this->assertCount(1, $finish);
        $this->assertEquals(100000, $finish[0]->nominal_sisa);
        $this->assertSame('2026-12-25', $finish[0]->tanggal);
    }
}
