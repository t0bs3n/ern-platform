<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One change of the presenters' agreement on an abstract (R4-09, decided by Tobi on 12 December 2026). Written only
 * by the recording action of the Conference tab, in the same transaction as the change. Never shown to visitors.
 * No names are shown anywhere: `changed_by` is an id, emptied when that membership ends.
 */
class ConferenceAbstractAgreement extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['*'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['agreed' => 'boolean', 'agreed_on' => 'date'];
    }

    /** @return BelongsTo<ConferenceAbstract, $this> */
    public function conferenceAbstract(): BelongsTo
    {
        return $this->belongsTo(ConferenceAbstract::class);
    }

    /** "Agreed at registration on 10 December 2026, recorded 12 December 2026" or "Withdrawn, recorded 12 December 2026". */
    public function line(string $timezone): string
    {
        $recorded = $this->created_at?->copy()->timezone($timezone)->format('j F Y');
        if (! $this->agreed) {
            return 'Withdrawn, recorded '.$recorded;
        }
        $source = ConferenceAbstract::AGREEMENT_SOURCES[$this->source] ?? null;
        $on = $this->agreed_on?->format('j F Y');

        return 'Agreed'.($source === null ? '' : ' '.lcfirst($source)).($on === null ? '' : ' on '.$on).', recorded '.$recorded;
    }
}
