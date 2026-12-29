<?php

namespace App\Support;

use App\Reimbursement;

/**
 * Nominal yang dibayarkan saat settlement, selalu dihitung dari DB. Dipakai form
 * settlement dan payload Accurate, supaya angka yang dikirim tidak bisa diubah
 * dari browser. BDC dibayar kartu perusahaan, jadi tidak ikut jurnal Accurate.
 */
class SettlementAmounts
{
    const TRAVEL_COST_LABELS = [
        'allowance' => 'Allowance',
        'simcard' => 'SIM Card',
        'flight' => 'Flight',
        'rentalcar' => 'Rental Car',
        'hotel' => 'Hotel',
        'toll' => 'Toll',
        'gasoline' => 'Gasoline',
        'taxi' => 'Taxi',
        'train' => 'Train',
        'others' => 'Others',
    ];

    /** @param string $paymentType 'Cash' atau 'Fleet' */
    public static function driver(Reimbursement $claim, string $paymentType): int
    {
        return (int) $claim->drivers()->where('payment_type', $paymentType)->sum('subtotal');
    }

    public static function entertainmentCash(Reimbursement $claim): int
    {
        $computed = EntertainmentTotal::computeForReimbursement((int) $claim->id);
        $rowCount = EntertainmentTotal::detailRowCount((int) $claim->id);

        // Klaim lama tanpa baris detail: pakai total yang tersimpan.
        return EntertainmentTotal::shouldSyncStoredTotals((int) $claim->nominal_pengajuan, $computed, $rowCount)
            ? (int) $computed['total_cash']
            : (int) $claim->total_cash;
    }

    /**
     * @return array<string, array<int, array{key: string, label: string, amount: int}>>
     *   per grup BDC / ALLOWANCE / CASH, hanya nominal di atas 0
     */
    public static function travel(Reimbursement $claim): array
    {
        $groups = ['BDC' => [], 'ALLOWANCE' => [], 'CASH' => []];

        foreach (self::TRAVEL_COST_LABELS as $key => $label) {
            $groups['BDC'][] = ['key' => $key, 'label' => $label, 'amount' => (int) $claim->{$key . '_bdc'}];
            if ($key !== 'allowance') {
                $groups['CASH'][] = ['key' => $key, 'label' => $label, 'amount' => (int) $claim->{$key . '_cash'}];
            }
        }
        $groups['ALLOWANCE'][] = [
            'key' => 'allowance',
            'label' => self::TRAVEL_COST_LABELS['allowance'],
            'amount' => (int) $claim->travels()->sum('allowance'),
        ];

        return array_map(function ($items) {
            return array_values(array_filter($items, function ($item) {
                return $item['amount'] > 0;
            }));
        }, $groups);
    }
}
