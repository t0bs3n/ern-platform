<?php

namespace App\Conference;

use App\Models\Conference;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * Whether the platform takes submissions for a conference and until when (R5-01). The formats and the six headings stay in code.
 */
class SubmissionWindow
{
    /** The words of conference_abstracts.format, with their labels. */
    public const FORMATS = ['talk' => 'Presentation, in person', 'online' => 'Presentation, online', 'poster' => 'Poster'];

    public const HEADINGS = ['Introduction', 'Purpose', 'Methods', 'Results', 'Practical Implications', 'Conclusion'];

    public function __construct(private readonly Conference $conference) {}

    /** The conference is upcoming, the switch is on and a deadline is set. */
    public function takesSubmissions(): bool
    {
        return $this->conference->status === Conference::UPCOMING
            && $this->conference->submissions_on_platform
            && $this->conference->submission_deadline_at !== null;
    }

    /** Takes submissions, and now is before the deadline. */
    public function isOpen(): bool
    {
        return $this->takesSubmissions() && now()->lessThan($this->conference->submission_deadline_at);
    }

    /** The deadline has passed, whether the abstracts came through this site or the form on the old website (R1-64). */
    public function callIsOver(): bool
    {
        return $this->conference->submission_deadline_at !== null && now()->greaterThanOrEqualTo($this->conference->submission_deadline_at);
    }

    /**
     * The Submit tab leads to the form on the old website: the switch is off, the call is not over, and that address is not on this
     * site. After the move the old address belongs to the platform and leads back to the tab, so without the last check it would go in a circle.
     */
    public function leadsToOldForm(): bool
    {
        return ! $this->takesSubmissions() && ! $this->callIsOver() && ! self::oldFormIsHere();
    }

    /** "Submit an abstract" may be offered: the form of this site is open, or the old one is still the way. */
    public function invites(): bool
    {
        return $this->isOpen() || $this->leadsToOldForm();
    }

    private static function oldFormIsHere(): bool
    {
        $host = static fn (string $url): string => (string) preg_replace('/^www\./', '', strtolower((string) parse_url($url, PHP_URL_HOST)));
        $old = $host((string) config('ern.submission_url'));

        return $old === '' || $old === $host((string) config('app.url'));
    }

    /**
     * "Monday 8 January 2029, 23:59 (Raleigh time)": the deadline in the conference's zone, with the zone's name. A deadline at the
     * end of a day anywhere on Earth (23:59 in UTC-12) is said so: "Monday 4 January 2027, 23:59 (anywhere on Earth)" (R1-68).
     */
    public function deadlineText(): ?string
    {
        $deadline = $this->conference->submission_deadline_at;
        if ($deadline === null) {
            return null;
        }
        $local = CarbonImmutable::instance($deadline)->setTimezone($this->conference->timezone);
        // Not where 23:59 is what the team typed: in Auckland it can be the same moment. "Etc/GMT+12" is the zone twelve hours behind UTC: the sign in these names is turned around.
        $anywhere = CarbonImmutable::instance($deadline)->setTimezone('Etc/GMT+12');
        if ($anywhere->format('H:i') === '23:59' && $local->format('H:i') !== '23:59') {
            return $anywhere->format('l j F Y, H:i').' (anywhere on Earth)';
        }

        return $local->format('l j F Y, H:i').' ('.$this->conference->time_label.')';
    }

    /** "07:00 (Raleigh time)", or with the date "07:00 on 1 March 2027 (Raleigh time)": a moment in the conference's zone. */
    public function momentText(DateTimeInterface $moment, bool $withDate = false): string
    {
        $local = CarbonImmutable::instance($moment)->setTimezone($this->conference->timezone);

        return $local->format('H:i').($withDate ? ' on '.$local->format('j F Y') : '').' ('.$this->conference->time_label.')';
    }
}
