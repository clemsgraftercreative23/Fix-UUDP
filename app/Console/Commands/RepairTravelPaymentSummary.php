<?php

namespace App\Console\Commands;

use App\Reimbursement;
use App\ReimbursementTravelDetail;
use App\Support\ActivityLogger;
use App\Support\TravelPaymentSummary;
use Illuminate\Console\Command;

class RepairTravelPaymentSummary extends Command
{
    protected $signature = 'reimbursement:repair-travel-summary
                            {--dry-run : List rows that would be updated without writing}
                            {--id= : Repair a single reimbursement id}';

    protected $description = "Re-sync the travel Checker's Sheet columns (total/hotel/taxi/... BDC & Cash) from the detail rows each claim shows";

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $idFilter = $this->option('id');

        $query = Reimbursement::query()
            ->where('reimbursement_type', 2)
            ->orderBy('id');

        if ($idFilter !== null && $idFilter !== '') {
            $query->where('id', (int) $idFilter);
        }

        $repaired = 0;
        $skipped = 0;
        $query->chunkById(200, function ($rows) use ($dryRun, &$repaired, &$skipped) {
            foreach ($rows as $row) {
                $computed = TravelPaymentSummary::compute((int) $row->id);

                $stored = $row->only(array_keys($computed));

                $changes = [];
                $zeroed = [];
                foreach ($computed as $column => $value) {
                    if (abs((float) ($row->{$column} ?? 0) - $value) > 0.005) {
                        $changes[] = sprintf('%s %s -> %s', $column, (float) ($row->{$column} ?? 0), $value);
                        if ($value == 0.0 && (float) $row->{$column} > 0) {
                            $zeroed[] = $column;
                        }
                    }
                }

                if (empty($changes)) {
                    continue;
                }

                // Baris detail klaim lama bisa hilang; jangan pernah menimpa nominal yang ada dengan 0.
                $hasDetailRows = ReimbursementTravelDetail::where('reimbursement_id', $row->id)->where('status', '1')->exists();
                if (!$hasDetailRows || $zeroed) {
                    $this->warn(sprintf(
                        'id=%d no=%s dilewati (%s), cek manual: %s',
                        $row->id,
                        $row->no_reimbursement,
                        $hasDetailRows ? implode(', ', $zeroed) . ' akan menjadi 0' : 'tidak ada baris detail',
                        implode(', ', $changes)
                    ));
                    $skipped++;
                    continue;
                }

                $this->line(sprintf('id=%d no=%s status=%s: %s', $row->id, $row->no_reimbursement, $row->status, implode(', ', $changes)));

                if (!$dryRun) {
                    Reimbursement::whereId($row->id)->update($computed);
                    ActivityLogger::log(
                        'reimbursement-travel',
                        'repair_totals',
                        'Ringkasan pembayaran diperbaiki dari baris detail',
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
            $this->info('No travel reimbursement summaries needed repair.');

            return 0;
        }

        $this->info($dryRun
            ? sprintf('Dry run: %d row(s) would be updated.', $repaired)
            : sprintf('Repaired %d row(s).', $repaired));

        return 0;
    }
}
