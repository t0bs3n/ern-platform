<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The ERNC27 call is extended to 31 January 2027, the end of the day anywhere on Earth (Tobi, 26 December 2026, R1-91). For
 * servers that already loaded the content: only the time, the key date and the line of the call text as the platform set them.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('conferences')->where('slug', 'ernc27')->where('submission_deadline_at', '2027-01-05 11:59:00')
            ->update(['submission_deadline_at' => '2027-02-01 11:59:00', 'updated_at' => now()]);

        $conference = DB::table('conferences')->where('slug', 'ernc27')->first(['id', 'key_dates']);
        $dates = json_decode((string) $conference?->key_dates, true);
        if ($conference !== null && is_array($dates)) {
            $new = array_map(fn (mixed $entry) => is_array($entry) && ($entry['label'] ?? null) === 'Abstract deadline' && ($entry['date'] ?? null) === '2027-01-04'
                ? [...$entry, 'date' => '2027-01-31'] : $entry, $dates);
            if ($new !== $dates) {
                DB::table('conferences')->where('id', $conference->id)
                    ->update(['key_dates' => json_encode($new, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), 'updated_at' => now()]);
            }
        }

        $page = DB::table('pages')->where('slug', 'ernc27-call-for-abstracts')->first(['id', 'body']);
        $body = str_replace(
            '| Monday 4 January 2027 | Deadline for presentation and poster abstracts, panel proposals, and workshop proposals (end of the day, anywhere on Earth) |',
            '| Sunday 31 January 2027 | Extended deadline for presentation and poster abstracts, panel proposals, and workshop proposals (end of the day, anywhere on Earth) |',
            (string) $page?->body,
        );
        if ($page !== null && $body !== (string) $page->body) {
            DB::table('pages')->where('id', $page->id)->update(['body' => $body, 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        // Nothing to undo: the new date is the right one.
    }
};
