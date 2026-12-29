<?php

namespace App\Console\Commands;

use App\Reimbursement;
use App\Support\ActivityLogger;
use App\Support\EntertainmentTotal;
use Illuminate\Console\Command;

class RepairEntertainmentTotals extends Command
{
    protected $signature = 'reimbursement:repair-entertainment-totals
                            {--dry-run : List rows that would be updated without writing}
                            {--id= : Repair a single reimbursement id}';

    protected $description = 'Sync nominal_pengajuan / total_bdc / total_cash from entertainment line items';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $idFilter = $this->option('id');

        $query = Reimbursement::query()
            ->where('reimbursement_type', 3)
            ->orderBy('id');

        if ($idFilter !== null && $idFilter !== '') {
            $query->where('id', (int) $idFilter);
        }

        $repaired = 0;
        $skipped = 0;
        $query->chunkById(200, function ($rows) use ($dryRun, &$repaired, &$skipped) {
            foreach ($rows as $row) {
                $detailRowCount = EntertainmentTotal::detailRowCount((int) $row->id);
                $computed = EntertainmentTotal::computeForReimbursement((int) $row->id);

                $stored = $row->only(array_keys($computed));
                foreach ($computed as $column => $value) {
                    if ((float) $value == 0.0 && (float) $stored[$column] > 0) {
                        $this->warn(sprintf('id=%d no=%s dilewati: %s %s akan menjadi 0, cek manual', $row->id, $row->no_reimbursement, $column, $stored[$column]));
                        $skipped++;
                        continue 2;
                    }
                }

                if (!EntertainmentTotal::shouldSyncStoredTotals((int) $row->nominal_pengajuan, $computed, $detailRowCount)) {
                    continue;
                }

                $needsUpdate = (int) $row->nominal_pengajuan !== (int) $computed['nominal_pengajuan']
                    || (int) ($row->total_bdc ?? 0) !== (int) $computed['total_bdc']
                    || (int) ($row->total_cash ?? 0) !== (int) $computed['total_cash'];

                if (!$needsUpdate) {
                    continue;
                }

                $this->line(sprintf(
                    'id=%d no=%s nominal %d -> %d (bdc %d, cash %d)',
                    $row->id,
                    $row->no_reimbursement,
                    (int) $row->nominal_pengajuan,
                    (int) $computed['nominal_pengajuan'],
                    (int) $computed['total_bdc'],
                    (int) $computed['total_cash']
                ));

                if (!$dryRun) {
                    Reimbursement::whereId($row->id)->update($computed);
                    ActivityLogger::log(
                        'reimbursement-entertaiment',
                        'repair_totals',
                        'Total diperbaiki dari baris detail',
                        $row->no_reimbursement,
                        'reimbursement',
                        $row->id,
                        ['sebelum' => $stored, 'sesudah' => $computed],
                        'System',
                        'system'
                    );
                }

                $repaired++;
            }
        });

        if ($skipped > 0) {
            $this->warn(sprintf('%d klaim dilewati.', $skipped));
        }

        if ($repaired === 0) {
            $this->info('No entertainment reimbursement totals needed repair.');

            return 0;
        }

        $this->info($dryRun
            ? sprintf('Dry run: %d row(s) would be updated.', $repaired)
            : sprintf('Repaired %d row(s).', $repaired));

        return 0;
    }
}
