<?php

namespace Tests\Unit;

use App\Http\Controllers\TravelReimbursementController;
use App\ReimbursementAttachment;
use Illuminate\Support\Facades\Schema;
use ReflectionMethod;
use Tests\TestCase;

/**
 * A kept file tagged to a row that was NOT saved (row removed / blank cost
 * type) must survive the edit as a day-level file instead of being purged.
 * Runs on in-memory SQLite so the real database is never touched.
 */
class TravelRescueKeptAttachmentsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        \DB::purge('sqlite');
        Schema::create('reimbursement_attachments', function ($t) {
            $t->increments('id');
            $t->integer('reimbursement_id')->nullable();
            $t->string('module')->nullable();
            $t->string('detail_type')->nullable();
            $t->integer('detail_id')->nullable();
            $t->string('file_name')->nullable();
            $t->string('original_name')->nullable();
            $t->string('doc_type')->nullable();
            $t->string('mime_type')->nullable();
            $t->integer('file_size')->nullable();
            $t->integer('created_by')->nullable();
            $t->timestamps();
        });
    }

    private function att($detailId, $name, $type = 'reimbursement_travel_details')
    {
        return ReimbursementAttachment::create([
            'reimbursement_id' => 7, 'module' => 'travel', 'detail_type' => $type,
            'detail_id' => $detailId, 'file_name' => $name, 'original_name' => $name,
            'doc_type' => 'proof', 'file_size' => 5,
        ]);
    }

    private function run_($keep, $saved)
    {
        $m = new ReflectionMethod(TravelReimbursementController::class, 'rescueKeptAttachmentsOfUnsavedRows');
        $m->setAccessible(true);
        $m->invoke((new \ReflectionClass(TravelReimbursementController::class))->newInstanceWithoutConstructor(), $keep, $saved, 7, 99);
    }

    public function testFileOfUnsavedRowMovesToDayLevel()
    {
        $a = $this->att(10, 'a.pdf');
        $c = $this->att(12, 'c.pdf');
        // row 2 (file c) no longer exists in the posted details; row 0 does.
        $this->run_([0 => [$a->id], 2 => [$c->id]], ['0' => true]);

        $day = ReimbursementAttachment::where('detail_type', 'reimbursement_travel')->where('detail_id', 99)->get();
        $this->assertCount(1, $day);
        $this->assertSame('c.pdf', $day[0]->file_name);
        $this->assertSame('proof', $day[0]->doc_type);
    }

    public function testSavedRowsAndRepeatCallsAddNothing()
    {
        $a = $this->att(10, 'a.pdf');
        $this->run_([0 => [$a->id]], ['0' => true]);
        $this->assertSame(0, ReimbursementAttachment::where('detail_type', 'reimbursement_travel')->count());

        $c = $this->att(12, 'c.pdf');
        $this->run_([2 => [$c->id]], []);
        $this->run_([2 => [$c->id]], []);
        $this->assertSame(1, ReimbursementAttachment::where('detail_type', 'reimbursement_travel')->count());
    }

    private function promote($ids)
    {
        $m = new ReflectionMethod(TravelReimbursementController::class, 'promoteRowAttachmentsToDay');
        $m->setAccessible(true);
        $m->invoke((new \ReflectionClass(TravelReimbursementController::class))->newInstanceWithoutConstructor(), $ids, 7, 99);
    }

    public function testRowFileKeptAsDayLevelIsPromotedOnce()
    {
        $row = $this->att(10, 'row.pdf');
        $day = $this->att(99, 'day.pdf', 'reimbursement_travel');
        $other = $this->att(11, 'other.pdf'); // not in the kept list -> untouched

        $this->promote([$row->id, $day->id]);
        $this->promote([$row->id, $day->id]); // idempotent

        $names = ReimbursementAttachment::where('detail_type', 'reimbursement_travel')->where('detail_id', 99)->pluck('file_name')->sort()->values()->all();
        $this->assertSame(['day.pdf', 'row.pdf'], $names);
        $this->assertSame('proof', ReimbursementAttachment::where('file_name', 'row.pdf')->where('detail_type', 'reimbursement_travel')->value('doc_type'));
        $this->assertNotContains('other.pdf', $names);
    }

    public function testPromoteWithNoIdsDoesNothing()
    {
        $this->att(10, 'row.pdf');
        $this->promote([]);
        $this->assertSame(0, ReimbursementAttachment::where('detail_type', 'reimbursement_travel')->count());
    }
}
