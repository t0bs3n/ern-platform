<?php

namespace App\Members;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The member list as a spreadsheet file (R1-15, R8-03). Approved members whose membership has not ended
 * and who have not asked to end it. A few columns, with the e-mail address (the board invites members
 * to the General Assembly with it). The file is streamed and never stored on the server.
 * Cells that a spreadsheet would read as a formula are made harmless.
 */
final class MemberListCsv
{
    public const COLUMNS = ['First name', 'Last name', 'E-mail', 'Status', 'Institution', 'Country', 'Member since', 'Kind', 'Honorary', 'Invitation by post', 'Roles'];

    public function count(): int
    {
        return $this->members()->count();
    }

    /** Approved, not ended, and no end of membership requested (decided by Tobi, 9 December 2026). */
    private function members(): Builder
    {
        return User::whereNotNull('approved_at')->whereNull('membership_ended_at')->whereNull('membership_end_requested_at');
    }

    public function download(): StreamedResponse
    {
        return response()->streamDownload(function () {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, self::COLUMNS, ',', '"', '');

            $this->members()->with('roles')->orderBy('last_name')->orderBy('first_name')->orderBy('id')
                ->chunk(200, function ($members) use ($out) {
                    foreach ($members as $member) {
                        fputcsv($out, array_map([self::class, 'safe'], [
                            $member->first_name,
                            $member->last_name,
                            $member->email,
                            $member->career_stage,
                            $member->institution,
                            $member->country,
                            $member->approved_at?->toDateString(),
                            $member->membership_kind?->short() ?? 'Not set',
                            $member->honorary ? 'Yes' : 'No',
                            $member->invite_by_post ? 'Yes' : 'No',
                            $member->roles->sortBy(fn ($r) => array_search($r->role, Role::cases(), true))->map(fn ($r) => $r->role->label())->implode(', '),
                        ]), ',', '"', '');
                    }
                });

            fclose($out);
        }, 'ern-members-'.now()->toDateString().'.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    /**
     * A leading =, +, -, @, tab or carriage return would start a formula in Excel: add an apostrophe. The same after a semicolon or
     * a line break inside the text (R1-83): a German Excel splits a file with commas at the semicolons, so a new cell can start there.
     */
    public static function safe(?string $value): string
    {
        $value = (string) $value;
        // A text that is not valid UTF-8 is checked byte by byte.
        $value = preg_replace('/([;\n\r][\s\x{00A0}\x{3000}"]*)(?=[=+\-@＝＋－＠])/u', "$1'", $value)
            ?? (string) preg_replace('/([;\n\r][\s"]*)(?=[=+\-@])/', "$1'", $value);
        if ($value === '' || in_array($value[0], ["\t", "\r"], true)) {
            return $value === '' ? '' : "'".$value;
        }
        // Spreadsheet programs skip leading spaces and also read the full-width signs as formulas.
        // A value that is not valid UTF-8 keeps its raw start, so it is still checked.
        $first = mb_substr(preg_replace('/^[\s\x{00A0}\x{3000}]+/u', '', $value) ?? $value, 0, 1);

        return in_array($first, ['=', '+', '-', '@', '＝', '＋', '－', '＠'], true) ? "'".$value : $value;
    }
}
