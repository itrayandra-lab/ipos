<?php

namespace App\Services;

use App\Models\Transaction;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class InvoiceService
{
    /** Format nomor invoice yang diterima saat input manual (sama dengan generate()). */
    public const PATTERN = '/^INV\/BL\/(I|II|III|IV|V|VI|VII|VIII|IX|X|XI|XII)\/\d{2}\/\d{4}$/';

    /**
     * Roman numeral mapping for months
     */
    private static array $romanMonths = [
        1 => 'I',
        2 => 'II',
        3 => 'III',
        4 => 'IV',
        5 => 'V',
        6 => 'VI',
        7 => 'VII',
        8 => 'VIII',
        9 => 'IX',
        10 => 'X',
        11 => 'XI',
        12 => 'XII',
    ];

    /**
     * Generate a unique invoice number with format: INV/BL/{roman_month}/{yy}/{sequence}
     * Sequence resets every month (4 digits, zero-padded).
     *
     * @param Carbon|null $date  The date to base the invoice number on (defaults to now)
     * @return string
     */
    public static function generate(Carbon $date = null): string
    {
        $date = $date ?? Carbon::now();

        $roman = self::$romanMonths[$date->month];
        $yy = $date->format('y');
        $prefix = "INV/BL/{$roman}/{$yy}/";

        // Thread-safe: lock the rows for this month to prevent duplicate sequence numbers
        // Using orderBy on a unique index is much faster than max()
        $lastRecord = DB::table('transactions')
            ->where('invoice_number', 'like', $prefix . '%')
            ->whereNotNull('invoice_number')
            ->orderBy('invoice_number', 'desc')
            ->lockForUpdate()
            ->first(['invoice_number']);

        if ($lastRecord && $lastRecord->invoice_number) {
            $parts = explode('/', $lastRecord->invoice_number);
            $lastSeq = (int)end($parts);
            $nextSeq = $lastSeq + 1;
        }
        else {
            $nextSeq = 1;
        }

        return $prefix . str_pad($nextSeq, 4, '0', STR_PAD_LEFT);
    }
}
