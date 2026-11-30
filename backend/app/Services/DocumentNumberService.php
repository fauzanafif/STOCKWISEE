<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Generates unique document numbers: {DOC}/{PREFIX}/{YY}/{ROMAN-MONTH}/{SEQ}
 * e.g. REQ/SDA/26/IX/001. Sequence is per (doc_type, prefix, year, month) and
 * incremented under a row lock.
 */
class DocumentNumberService
{
    private const ROMAN = [
        1 => 'I', 2 => 'II', 3 => 'III', 4 => 'IV', 5 => 'V', 6 => 'VI',
        7 => 'VII', 8 => 'VIII', 9 => 'IX', 10 => 'X', 11 => 'XI', 12 => 'XII',
    ];

    /**
     * Short "{DOC}/{roman month}/{yy}/{seq}" numbers — MO/XI/26/001, MK/VII/25/001 (maintenance), MA/… (manufaktur &
     * assembly), MJ/… (jasa). Since 2026-11-27 the month comes before the year (decided by the user); numbers made
     * before keep theirs ({DOC}/{yy}/{roman}/{seq}), the sequence of the month goes on.
     */
    public function nextShort(string $docType, ?Carbon $date = null): string
    {
        return preg_replace('#^([^/]+)/-/#', '$1/', $this->next($docType, '-', $date));
    }

    /** The number nextShort() would hand out now, without taking it (Excel's "next number" cell). */
    public function peekShort(string $docType, ?Carbon $date = null): string
    {
        $date ??= now();
        $last = (int) DB::table('document_sequences')
            ->where(['year' => (int) $date->format('y'), 'month' => (int) $date->format('n'), 'doc_type' => $docType, 'prefix' => '-'])
            ->value('last_sequence');

        return sprintf('%s/%s/%02d/%03d', $docType, self::ROMAN[(int) $date->format('n')], (int) $date->format('y'), $last + 1);
    }

    /**
     * Where a PO's goods were asked: PR (a Purchase Request), IR (a PR made from an Item Request), MO (a PR made for
     * a Manufacturing Order's shortage), MN (manual / non-PR). The source of the PO number, PO/PR/XI/26/001.
     *
     * @param  iterable<int|null>  $approvedPpbIds  the Purchase Requests of the PO's lines (null: a line without one)
     */
    public static function poSource(iterable $approvedPpbIds): string
    {
        $ids = collect($approvedPpbIds)->filter()->unique()->values();
        if ($ids->isEmpty()) {
            return 'MN';
        }
        $drafts = DB::table('ppb_draft_lines as l')->join('ppb_drafts as d', 'd.id', '=', 'l.ppb_draft_id')
            ->whereIn('l.ppb_id', $ids)->get(['d.item_request_id', 'd.keterangan']);
        if ($drafts->contains(fn ($d) => $d->item_request_id !== null)) {
            return 'IR';
        }
        if ($drafts->contains(fn ($d) => str_starts_with((string) $d->keterangan, 'Kekurangan komponen MO/'))) {
            return 'MO';
        }

        return 'PR';
    }

    public function next(string $docType, string $prefix, ?Carbon $date = null): string
    {
        $date ??= now();
        $year = (int) $date->format('y');
        $month = (int) $date->format('n');

        $seq = DB::transaction(function () use ($docType, $prefix, $year, $month) {
            $row = DB::table('document_sequences')
                ->where(compact('year', 'month'))
                ->where('doc_type', $docType)
                ->where('prefix', $prefix)
                ->lockForUpdate()
                ->first();

            if ($row) {
                $next = $row->last_sequence + 1;
                DB::table('document_sequences')->where('id', $row->id)
                    ->update(['last_sequence' => $next, 'updated_at' => now()]);

                return $next;
            }

            DB::table('document_sequences')->insert([
                'doc_type' => $docType, 'prefix' => $prefix, 'year' => $year,
                'month' => $month, 'last_sequence' => 1,
                'created_at' => now(), 'updated_at' => now(),
            ]);

            return 1;
        });

        // "{DOC}/{source}/{roman month}/{yy}/{seq}": PO/PR/XI/26/001, RI/MANUAL/XI/26/001
        return sprintf(
            '%s/%s/%s/%02d/%03d',
            $docType, $prefix, self::ROMAN[$month], $year, $seq
        );
    }
}
