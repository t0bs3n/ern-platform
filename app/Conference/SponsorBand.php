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

    /**
     * The shown sponsors of the level Main sponsor, for the band on the start page (R4-34). Empty unless the conference is
     * upcoming (never a draft or a past one) and at least one of them has its logo file: then the band has nothing to show.
     *
     * @return Collection<int, ConferenceSponsor>
     */
    public static function mainSponsors(?Conference $conference): Collection
    {
        if ($conference === null || $conference->status !== Conference::UPCOMING) {
            return collect();
        }

        $main = $conference->shownSponsors()->where('level', 'main')->values();

        return $main->contains(fn (ConferenceSponsor $s) => $s->hasLogoFile()) ? $main : collect();
    }
}
