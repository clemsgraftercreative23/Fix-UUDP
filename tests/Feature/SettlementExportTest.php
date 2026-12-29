<?php

namespace Tests\Feature;

use App\Reimbursement;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use Tests\InMemorySchema;
use Tests\TestCase;

class SettlementExportTest extends TestCase
{
    use InMemorySchema;

    private $employee;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createInMemorySchema();
        $this->employee = $this->makeUser();
    }

    private function claim(int $type, array $attributes = []): Reimbursement
    {
        return Reimbursement::create($attributes + [
            'id_user' => $this->employee->id, 'no_reimbursement' => "CLAIM-$type", 'reimbursement_type' => $type,
            'status' => 5, 'nominal_pengajuan' => 90000, 'remark' => 'Header',
        ]);
    }

    private function export($user, string $query = '')
    {
        $response = $this->actingAs($user)->get('/export-settlement' . $query)->assertStatus(200);

        // Callback-nya menutup semua output buffer (termasuk milik PHPUnit), jadi periksa workbook-nya langsung.
        $callback = new \ReflectionProperty($response->baseResponse, 'callback');
        // Laravel membungkus callback aslinya dengan penangkap exception.
        $wrapper = (new \ReflectionFunction($callback->getValue($response->baseResponse)))->getStaticVariables();
        $used = (new \ReflectionFunction($wrapper['callback']))->getStaticVariables();

        return $used['spreadsheet']->getActiveSheet();
    }

    private function rows($sheet): array
    {
        return array_slice($sheet->toArray(null, false, false), 4);
    }

    public function test_every_claim_type_is_exported_in_the_right_columns(): void
    {
        $driver = $this->claim(1, ['date' => '2026-12-01']);
        DB::table('reimbursement_driver')->insert(['reimbursement_id' => $driver->id, 'payment_type' => 'Fleet', 'subtotal' => 90000, 'remark' => 'Tol']);
        $travel = $this->claim(2);
        DB::table('travel_types')->insert(['id' => 1, 'name' => 'Hotel']);
        DB::table('reimbursement_travel')->insert(['id' => 5, 'reimbursement_id' => $travel->id, 'date' => '2026-12-02', 'allowance' => 40000]);
        DB::table('reimbursement_travel_details')->insert([
            'reimbursement_id' => $travel->id, 'reimbursement_travel_id' => 5, 'cost_type_id' => 1, 'payment_type' => 'Cash', 'status' => '1',
            'destination' => 'Osaka', 'currency' => 'USD', 'amount' => 3, 'idr_rate' => 50000, 'remarks' => 'Malam 1',
        ]);
        $this->claim(3);

        $rows = $this->rows($this->export($this->makeUser(['jabatan' => 'Owner'])));

        // [Inquiry No, Payment Type, Detail Date, Place, Amount, Remark Header, Remark Detail, Watermark]
        $seen = array_map(function ($row) {
            return [$row[1], $row[7], $row[8], $row[11], $row[13], $row[14], $row[15], $row[16]];
        }, $rows);
        $this->assertEquals([
            ['CLAIM-3', null, null, null, 90000, 'Header', null, 'PAID'],
            ['CLAIM-2', 'Cash', '2026-12-02', null, 40000, 'Header', 'Allowance', 'PAID'],
            ['CLAIM-2', 'Cash', '2026-12-02', 'Osaka', 50000, 'Header', 'Hotel - Malam 1', 'PAID'],
            ['CLAIM-1', 'Fleet', '2026-12-01', null, 90000, 'Header', 'Tol', 'PAID'],
        ], $seen);
    }

    public function test_type_filter_works_for_driver_claims(): void
    {
        $this->claim(1);
        $this->claim(3);

        $rows = $this->rows($this->export($this->makeUser(['jabatan' => 'Owner']), '?type=1'));

        $this->assertSame(['CLAIM-1'], array_column($rows, 1));
    }

    public function test_employee_text_is_never_exported_as_a_formula(): void
    {
        $this->claim(3, ['remark' => '=HYPERLINK("http://evil.test","klik")']);

        $cell = $this->export($this->makeUser(['jabatan' => 'Owner']))->getCell('O5');

        $this->assertSame(DataType::TYPE_STRING, $cell->getDataType());
        $this->assertSame('=HYPERLINK("http://evil.test","klik")', $cell->getValue());
    }

    public function test_employee_only_exports_own_claims(): void
    {
        $this->claim(3);

        $this->assertSame(['CLAIM-3'], array_column($this->rows($this->export($this->employee)), 1));
        $this->assertSame([], array_filter(array_column($this->rows($this->export($this->makeUser())), 1)));
    }
}
