<?php

namespace Tests;

use App\Reimbursement;
use App\ReimbursementAttachment;
use App\ReimbursementTravel;
use App\ReimbursementTravelDetail;
use App\TravelTripRate;
use App\User;
use Illuminate\Support\Facades\DB;

/** Klaim travel di SQLite in-memory + kirim form lewat route sungguhan. */
trait CreatesTravelClaims
{
    use InMemorySchema;

    /** Uang saku harian trip type 1 (IDR) dan 2 (USD). */
    protected $dailyIdr = 150000;
    protected $dailyUsd = 50;

    protected function setUpTravel(): void
    {
        $this->createInMemorySchema();

        // Bukan public/ asli: test menyimpan dan menghapus file bukti.
        $publicPath = sys_get_temp_dir() . '/uudp-travel-' . uniqid();
        mkdir($publicPath . '/images/file_bukti', 0777, true);
        $this->app->bind('path.public', function () use ($publicPath) {
            return $publicPath;
        });

        // Notifikasi WhatsApp tidak boleh keluar dari test.
        \Curl::swap(new class {
            public function __call($name, $arguments)
            {
                return $name === 'post' ? '{}' : $this;
            }
        });

        DB::table('travel_types')->insert(['id' => 1, 'name' => 'Hotel', 'type' => 'Hotel', 'tax' => 0]);
        DB::table('travel_hotel_conditions')->insert(['id' => 1, 'name' => 'Not Stay', 'allowance' => 0]);
        DB::table('travel_trip_types')->insert([
            ['id' => 1, 'name' => 'Lokal', 'type' => 'LOCAL', 'allowance' => $this->dailyIdr, 'currency' => 'IDR'],
            ['id' => 2, 'name' => 'Asia', 'type' => 'INTERNATIONAL', 'allowance' => $this->dailyUsd, 'currency' => 'USD'],
        ]);
    }

    protected function tearDown(): void
    {
        $_POST = [];
        parent::tearDown();
    }

    /** Klaim dengan satu hari: hotel $expense + uang saku harian. */
    protected function makeTravelClaim(User $owner, int $status, array $attributes = [], string $date = '2026-10-01', float $expense = 500000): Reimbursement
    {
        $claim = Reimbursement::create(array_merge([
            'id_user' => $owner->id,
            'no_reimbursement' => 'UUDP-' . uniqid(),
            'reimbursement_type' => 2,
            'travel_type' => 'Domestic',
            'status' => $status,
            'date' => $date,
            'nominal_pengajuan' => $expense + $this->dailyIdr,
            'mengetahui_op' => '-',
            'mengetahui_finance' => '-',
            'mengetahui_owner' => '-',
            'created_by' => $owner->name,
        ], $attributes));
        TravelTripRate::create(['reimbursement_id' => $claim->id, 'currency' => 'IDR', 'rate' => 1]);
        $this->addTravelDay($claim, $date, $expense);

        return $claim->fresh();
    }

    protected function addTravelDay(Reimbursement $claim, string $date, float $expense = 500000, array $attributes = []): ReimbursementTravel
    {
        $day = ReimbursementTravel::create(array_merge([
            'reimbursement_id' => $claim->id,
            'date' => $date,
            'purpose' => 'Kunjungan',
            'trip_type_id' => 1,
            'hotel_condition_id' => 1,
            'allowance' => $this->dailyIdr,
            'total' => $expense + $this->dailyIdr,
        ], $attributes));
        ReimbursementTravelDetail::create([
            'reimbursement_id' => $claim->id,
            'reimbursement_travel_id' => $day->id,
            'cost_type_id' => 1,
            'destination' => 'Hotel',
            'currency' => 'IDR',
            'amount' => $expense,
            'idr_rate' => $expense,
            'payment_type' => 'Cash',
            'evidence' => '',
        ]);

        return $day;
    }

    protected function attach(Reimbursement $claim, string $type, int $detailId, array $attributes = []): ReimbursementAttachment
    {
        return ReimbursementAttachment::create(array_merge([
            'reimbursement_id' => $claim->id,
            'module' => 'travel',
            'detail_type' => $type,
            'detail_id' => $detailId,
            'file_name' => uniqid('test_', true) . '.pdf',
            'original_name' => 'folio.pdf',
        ], $attributes));
    }

    /** Satu hari seperti yang dikirim form; $day null = hari baru. */
    protected function leg(?ReimbursementTravel $day, array $overrides = [], string $amount = '500.000,00'): array
    {
        $row = $day ? $day->details()->first() : null;

        return array_merge([
            'travel_id' => $day ? $day->id : 0,
            'date' => $day ? substr((string) $day->date, 0, 10) : '2026-10-01',
            'purpose' => 'Kunjungan',
            'trip_type_id' => '1',
            'keep_day_present' => '1',
            'detail' => [[
                'id_detail' => $row ? $row->id : '',
                'cost_type_id' => '1',
                'destination' => 'Hotel',
                'currency' => 'IDR',
                'payment_type' => 'Cash',
                'amount' => $amount,
            ]],
        ], $overrides);
    }

    /** POST lewat route sungguhan; controller membaca tombol yang ditekan dari $_POST. */
    protected function submitForm(User $user, string $uri, array $data)
    {
        $_POST = $data;

        return $this->actingAs($user)->postJson($uri, $data);
    }

    protected function updateAll(User $user, Reimbursement $claim, string $button, ?array $legs = null, array $overrides = [])
    {
        return $this->submitForm($user, 'reimbursement-travel/update-all/' . $claim->id, array_merge([
            'id_user' => $claim->id_user,
            'id_editor' => $user->id,
            'remark' => 'Dinas',
            'reimbursement_department_id' => 1,
            'reimburse' => $legs ?? [$this->leg($claim->travels()->first())],
            $button => '',
        ], $overrides));
    }
}
