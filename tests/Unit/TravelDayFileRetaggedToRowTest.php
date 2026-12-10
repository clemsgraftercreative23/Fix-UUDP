<?php

namespace Tests\Unit;

use App\Http\Controllers\TravelReimbursementController;
use App\ReimbursementAttachment;
use Illuminate\Support\Facades\Schema;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Claim 2036: a day-level file re-tagged to a row ("+" / row dropdown) was
 * deleted before it could be copied onto the row. In-memory SQLite only.
 */
class TravelDayFileRetaggedToRowTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        \DB::purge('sqlite');
        Schema::create('reimbursement_attachments', function ($t) {
            $t->increments('id');
            foreach (['module', 'detail_type', 'file_name', 'original_name', 'doc_type', 'mime_type'] as $c) {
                $t->string($c)->nullable();
            }
            foreach (['reimbursement_id', 'detail_id', 'file_size', 'created_by'] as $c) {
                $t->integer($c)->nullable();
            }
            $t->timestamps();
        });
    }

    private function invokePrivate($method, ...$args)
    {
        $m = new ReflectionMethod(TravelReimbursementController::class, $method);
        $m->setAccessible(true);
        return $m->invoke((new \ReflectionClass(TravelReimbursementController::class))->newInstanceWithoutConstructor(), ...$args);
    }

    private function dayFile($name)
    {
        return ReimbursementAttachment::create([
            'reimbursement_id' => 7, 'module' => 'travel', 'detail_type' => 'reimbursement_travel',
            'detail_id' => 99, 'file_name' => $name, 'original_name' => $name, 'doc_type' => 'proof', 'file_size' => 5,
        ]);
    }

    public function testDayFileRetaggedToRowSurvivesAndLandsOnRow()
    {
        $moved = $this->dayFile('wa1.jpg');
        $removed = $this->dayFile('wa2.jpg');
        $value = ['keep_day_present' => '1', 'keep_attachment_ids' => ['0' => [(string) $moved->id]]];

        $this->invokePrivate('pruneRemovedDayAttachments', $value, 99);
        $this->assertNotNull(ReimbursementAttachment::find($moved->id), 're-tagged file must survive the prune');
        $this->assertNull(ReimbursementAttachment::find($removed->id), 'file the user removed is deleted');

        $names = $this->invokePrivate('syncBulkDayRowAttachments', [(string) $moved->id], true, [], 7, 0, 500, '');
        $this->assertSame(['wa1.jpg'], $names);
        $this->assertSame(1, ReimbursementAttachment::where('detail_type', 'reimbursement_travel_details')
            ->where('detail_id', 500)->where('file_name', 'wa1.jpg')->where('doc_type', 'proof')->count());
    }

    public function testKeptDayFileStaysAndLegacyPayloadKeepsAll()
    {
        $a = $this->dayFile('a.jpg');
        $this->invokePrivate('pruneRemovedDayAttachments', ['keep_day_present' => '1', 'keep_day_attachment_ids' => [(string) $a->id]], 99);
        $this->assertNotNull(ReimbursementAttachment::find($a->id));

        $this->invokePrivate('pruneRemovedDayAttachments', [], 99); // no marker at all
        $this->assertNotNull(ReimbursementAttachment::find($a->id));
    }
}
