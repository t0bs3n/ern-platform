<?php

namespace App\Conference;

use App\Models\Conference;
use App\Models\ConferenceSponsor;
use Illuminate\Support\Collection;

/**
 * What the sponsor band of a conference shows (R4-20): the host, the partners, then the logos of the levels Main sponsor
 * and Sponsors, and the link "All sponsors". Only shown sponsors. Supporters are on the Sponsors tab only. When there is
 * nothing to put in the band, `for()` returns null and the page shows no band at all (no empty shell).
 */
final class SponsorBand
{
    /**
     * @param  Collection<int, ConferenceSponsor>  $hosts
     * @param  Collection<int, ConferenceSponsor>  $partners
     * @param  Collection<int, ConferenceSponsor>  $logos
     */
    private function __construct(
        public readonly Collection $hosts,
        public readonly Collection $partners,
        public readonly Collection $logos,
    ) {}

    public static function for(Conference $conference): ?self
    {
        $shown = $conference->shownSponsors();
        $band = new self(
            $shown->where('level', 'host')->values(),
            $shown->where('level', 'partner')->values(),
            $shown->whereIn('level', ['main', 'sponsor'])->values(),
        );

        return $band->hosts->isEmpty() && $band->partners->isEmpty() && $band->logos->isEmpty() ? null : $band;
    }
}
