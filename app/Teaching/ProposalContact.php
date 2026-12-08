<?php

namespace App\Teaching;

use App\Models\LectureProposal;
use App\Models\TeachingLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A new private link and a changed name or address, by the lecture team (R3-18). One transaction each, the row locked.
 * The new link is stored as a hash only; the token goes back to the caller for the e-mail and is never logged.
 * Log lines hold ids and fixed words: never a name, an address or a link.
 */
final class ProposalContact
{
    /** The hash that the contact form sends back, to see whether name or address changed in the meantime. */
    public static function contactHash(?string $name, ?string $email): string
    {
        return hash('sha256', (string) $name."\n".(string) $email);
    }

    /** Stores a new token (the old link stops at once) and returns it with the address to send it to. @return array{0: string, 1: string} */
    public static function renewLink(int $id, ?int $actor): array
    {
        return DB::transaction(function () use ($id, $actor): array {
            $row = LectureProposal::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            $token = ProposalLink::issue($row);
            TeachingLog::write(TeachingLog::LINK_RENEWED, $actor, proposal: $row->id);

            return [$token, (string) $row->email];
        });
    }

    /** @param  string  $name  Trimmed. @param  string  $email  Trimmed. */
    public static function changeContact(int $id, string $name, string $email, string $seenHash, ?int $actor): ContactChange
    {
        return DB::transaction(function () use ($id, $name, $email, $seenHash, $actor): ContactChange {
            $row = LectureProposal::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if (! hash_equals(self::contactHash($row->name, $row->email), $seenHash)) {
                throw new ProposalRefused('contact', ProposalWorkflow::STALE);
            }

            $newName = trim($name);
            $newEmail = Str::lower(trim($email));
            $oldEmail = (string) $row->email;
            $nameChanged = $newName !== (string) $row->name;
            $emailChanged = $newEmail !== Str::lower($oldEmail);

            if (! $nameChanged && ! $emailChanged) {
                return new ContactChange(false, false, $oldEmail, null);
            }

            $row->forceFill(['name' => $newName, 'email' => $emailChanged ? $newEmail : $oldEmail])->save();
            $token = $emailChanged ? ProposalLink::issue($row) : null;
            TeachingLog::write(TeachingLog::CONTACT_CHANGED, $actor, proposal: $row->id);
            if ($emailChanged) {
                TeachingLog::write(TeachingLog::LINK_RENEWED, $actor, proposal: $row->id, detail: 'address');
            }

            return new ContactChange($nameChanged, $emailChanged, $oldEmail, $token);
        });
    }
}
