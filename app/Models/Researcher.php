<?php

namespace App\Models;

use App\Atlas\PersonMatch;
use Database\Factories\ResearcherFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * One person who wrote works in the database (R9-08). Not a member and not an account: public bibliographic data about
 * somebody who was not asked. A page or a file reads people only through App\Atlas\People, which knows who is public.
 *
 * `state` is never set by a form. A person who objected keeps this row without works: it is the only thing that stops
 * them from coming back at the next import.
 */
// What serves only to tell people apart, whether somebody is held or objected, and loaded works (hidden ones among them)
// never leave through toArray or JSON.
#[Fillable(['name', 'family_name', 'institution'])]
#[Hidden(['literature_key', 'match_name', 'family_name', 'orcid', 'state', 'objected_at', 'map_x', 'map_y', 'created_at', 'updated_at', 'pivot', 'publications', 'abstracts'])]
class Researcher extends Model
{
    /** @use HasFactory<ResearcherFactory> */
    use HasFactory;

    public const SHOWN = 'shown';

    /** Perhaps a person who objected: hidden until the Database Lead has looked. */
    public const HELD = 'held';

    public const OBJECTED = 'objected';

    public const STATES = [self::SHOWN, self::HELD, self::OBJECTED];

    /** A person without any work is deleted after this many days. Never one who objected. */
    public const KEEP_WITHOUT_WORKS_DAYS = 90;

    /** @var array<string, mixed> */
    protected $attributes = ['state' => self::SHOWN];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['objected_at' => 'datetime', 'map_x' => 'float', 'map_y' => 'float'];
    }

    protected static function booted(): void
    {
        static::saving(function (self $person): void {
            if (! in_array($person->state, self::STATES, true)) {
                throw new InvalidArgumentException('This state of a person does not exist.');
            }
            // Every rule about an objection may read either mark, so there is never one without the other.
            if (($person->state === self::OBJECTED) !== ($person->objected_at !== null)) {
                throw new InvalidArgumentException('An objection needs the state and the time.');
            }
            // Without them the person could not be recognized again after an objection.
            if (blank($person->name) || blank($person->family_name)) {
                throw new InvalidArgumentException('A person needs a name and a family name.');
            }
            // Both are unique: an empty text would be taken after the first person.
            $person->orcid = blank($person->orcid) ? null : $person->orcid;
            $person->literature_key = blank($person->literature_key) ? null : $person->literature_key;
            if ($person->orcid !== null && preg_match('/\A\d{4}-\d{4}-\d{4}-\d{3}[\dX]\z/', $person->orcid) !== 1) {
                throw new InvalidArgumentException('This is not an ORCID.');
            }
            $person->match_name = PersonMatch::matchName((string) $person->name, (string) $person->family_name);
        });
        static::creating(function (self $person): void {
            $person->slug = $person->slug ?: self::uniqueSlug((string) $person->name);
        });
        static::updating(function (self $person): void {
            if ($person->isDirty('slug')) {
                throw new InvalidArgumentException('The address of a person never changes.');
            }
        });
    }

    /** @return MorphToMany<Publication, $this> */
    public function publications(): MorphToMany
    {
        return $this->morphedByMany(Publication::class, 'work', 'work_researchers');
    }

    /** @return MorphToMany<ConferenceAbstract, $this> */
    public function abstracts(): MorphToMany
    {
        return $this->morphedByMany(ConferenceAbstract::class, 'work', 'work_researchers');
    }

    /** "alex-example", then "alex-example-2", "alex-example-3" and so on. */
    public static function uniqueSlug(string $name, bool $again = false): string
    {
        // After a clash the check must see what others saved since our transaction began: only a locking read does.
        $taken = fn (string $slug): bool => self::where('slug', $slug)->when($again, fn ($query) => $query->sharedLock())->exists();
        $base = rtrim(Str::limit(Str::slug(PersonMatch::fold($name)), 110, ''), '-') ?: 'person';
        for ($slug = $base, $n = 2; $taken($slug); $n++) {
            $slug = $base.'-'.$n;
        }

        return $slug;
    }

    /**
     * Creates a person. If somebody else took the same address at the same moment, the address is made again.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $guarded  Fields that no form can set: key, ORCID, state.
     */
    public static function createWithUniqueSlug(array $attributes, array $guarded = []): self
    {
        for ($try = 1; ; $try++) {
            try {
                $person = (new self)->fill($attributes)->forceFill($guarded);
                if ($try > 1) {
                    $person->slug = self::uniqueSlug((string) $person->name, again: true);
                }
                $person->save();

                return $person;
            } catch (UniqueConstraintViolationException $e) {
                if ($try >= 3 || ! str_contains($e->getMessage(), 'researchers_slug_unique') && ! str_contains($e->getMessage(), 'researchers.slug')) {
                    throw $e;
                }
            }
        }
    }
}
