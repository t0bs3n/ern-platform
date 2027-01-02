<?php

namespace App\Models;

use App\Enums\Role;
use App\Mail\PasswordResetLink;
use App\Members\MembershipKind;
use App\Members\ProfilePhoto;
use App\Support\FormMailCap;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Throwable;

// approved_at, imported_at and invited_at are deliberately not fillable: only the approval (R1-10) and the
// import and invitations (R1-19) set them. The same holds for membership_kind and honorary: only the admin form,
// the approval, R8-02 and R8-16. invite_by_post and invite_by_post_at (R8-04) are set only by App\Members\InviteByPost.
#[Fillable([
    'first_name', 'last_name', 'slug', 'email', 'password', 'institution', 'country', 'city',
    'career_stage', 'interests', 'orcid', 'discord_name', 'listed_in_directory',
    'open_to_collaboration', 'members_may_write', 'show_discord_in_directory',
])]
#[Hidden(['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes', 'photo_path', 'researcher_id'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, TwoFactorAuthenticatable;

    /** Career stages, as on the application form. */
    public const CAREER_STAGES = [
        'PhD student',
        'Researcher with a PhD',
        'Professor',
        'Student',
        'Practitioner in industry',
        'Other',
    ];

    /** Addresses under /members that a member's page (R1-13) can never use as its slug. */
    public const RESERVED_SLUGS = ['sign-in', 'sign-out', 'forgot-password', 'reset-password', 'directory', 'profile', 'activate', 'confirm-password', 'two-factor', 'two-factor-challenge', 'assemblies', 'articles', 'press'];

    /**
     * The address of a member's page: the name and a random ending, "tomas-herrera-k3x9qa". Every address has the ending (R1-77): one
     * that is added only when the name is taken would tell whoever takes a name that a hidden member has it.
     */
    public static function uniqueSlug(string $firstName, string $lastName): string
    {
        $base = Str::limit(Str::slug($firstName.' '.$lastName), 150, '') ?: 'member';

        do {
            $slug = $base.'-'.Str::lower(Str::random(6));
        } while (in_array($slug, self::RESERVED_SLUGS, true) || static::where('slug', $slug)->exists());

        return $slug;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'approved_at' => 'datetime',
            'imported_at' => 'datetime',
            'invited_at' => 'datetime',
            'listed_in_directory' => 'boolean',
            'open_to_collaboration' => 'boolean',
            'members_may_write' => 'boolean',
            'show_discord_in_directory' => 'boolean',
            'show_photo_on_about' => 'boolean',
            'membership_kind' => MembershipKind::class,
            'honorary' => 'boolean',
            'invite_by_post' => 'boolean',
            'invite_by_post_at' => 'datetime',
            'photo_updated_at' => 'datetime',
            'pending_email_requested_at' => 'datetime',
            'membership_end_requested_at' => 'datetime',
            'membership_ended_at' => 'datetime',
            'password' => 'hashed',
            'two_factor_confirmed_at' => 'datetime',
        ];
    }

    /** E-mail addresses are stored in lower case, so look-ups match on SQLite and MySQL alike. */
    protected function email(): Attribute
    {
        return Attribute::make(set: fn (?string $value) => $value === null ? null : Str::lower(trim($value)));
    }

    protected function fullName(): Attribute
    {
        return Attribute::make(get: fn () => trim($this->first_name.' '.$this->last_name));
    }

    /** Two-factor sign-in is required for admins only (R1-29, docs/DECISIONS.md). One place for the rule. */
    public function mustUseTwoFactor(): bool
    {
        return $this->hasRole(Role::Admin);
    }

    public function isApproved(): bool
    {
        return $this->approved_at !== null && $this->membership_ended_at === null;
    }

    /** The membership was ended by an admin (R1-31). The row is anonymized. */
    public function isEnded(): bool
    {
        return $this->membership_ended_at !== null;
    }

    /** Admins who can still act: approved, membership not ended, holding the admin role. */
    public function scopeApprovedAdmins(Builder $query): void
    {
        $query->whereNotNull('approved_at')->whereNull('membership_ended_at')
            ->whereHas('roles', fn ($q) => $q->where('role', Role::Admin->value));
    }

    /**
     * The lecture proposals sent while signed in (R3-15). The only way "My lectures" reaches a member's proposals.
     *
     * @return HasMany<LectureProposal, $this>
     */
    public function lectureProposals(): HasMany
    {
        return $this->hasMany(LectureProposal::class);
    }

    /**
     * The submissions sent or drafted while signed in (R5-16), found by `user_id` only, never by the address.
     *
     * @return HasMany<Submission, $this>
     */
    public function submissions(): HasMany
    {
        return $this->hasMany(Submission::class);
    }

    /**
     * The reviews this member wrote or was asked to write (R5-16, for "Download my data").
     *
     * @return HasMany<SubmissionReview, $this>
     */
    public function reviewsWritten(): HasMany
    {
        return $this->hasMany(SubmissionReview::class, 'reviewer_id');
    }

    /**
     * @return HasMany<UserRole, $this>
     */
    public function roles(): HasMany
    {
        return $this->hasMany(UserRole::class);
    }

    /**
     * True if the user holds at least one of the roles. A user who is not
     * approved (or no longer approved) holds no rights at all.
     */
    public function hasRole(Role ...$roles): bool
    {
        if (! $this->isApproved()) {
            return false;
        }

        return $this->roles->contains(fn (UserRole $held) => in_array($held->role, $roles, true));
    }

    /** Columns a directory page may read. Never the e-mail address. */
    public const DIRECTORY_COLUMNS = [
        'id', 'slug', 'first_name', 'last_name', 'institution', 'country', 'career_stage',
        'interests', 'orcid', 'discord_name', 'show_discord_in_directory', 'open_to_collaboration', 'members_may_write',
        // Only to know whether there is a photo (R8-17). The path is never printed.
        'photo_path',
    ];

    /** The same rule as scopeInDirectory(), for one member. A link to the member's page may only show when this is true. */
    public function isInDirectory(): bool
    {
        return $this->isApproved() && $this->membership_end_requested_at === null && (bool) $this->listed_in_directory;
    }

    /**
     * Approved members who chose to be listed (R1-13). Every directory query starts here. Whoever sent "End my membership"
     * disappears at once, not only when an admin confirms it (R1-72).
     *
     * @param  Builder<User>  $query
     */
    public function scopeInDirectory(Builder $query): void
    {
        $query->whereNotNull('approved_at')->whereNull('membership_end_requested_at')->where('listed_in_directory', true);
    }

    /**
     * Whether the member has a profile photo (R8-17): a path made by the platform and a file that is there. After a restore of
     * the database the files can be missing (they are not in the backup), and then the initials show, not an empty circle.
     */
    public function hasPhoto(): bool
    {
        if (! ProfilePhoto::isStoredPath($this->photo_path)) {
            return false;
        }

        try {
            return Storage::disk(ProfilePhoto::DISK)->exists($this->photo_path);
        } catch (Throwable $e) {
            Log::warning('A profile photo file could not be checked.', ['error' => $e::class]);

            return false;
        }
    }

    /** The Discord name, only if the member released it for the directory. */
    public function directoryDiscord(): ?string
    {
        return $this->show_discord_in_directory && filled($this->discord_name) ? $this->discord_name : null;
    }

    /**
     * Whether other members may write to this member through ERN: open to collaboration (R1-54) and "Members may write to me"
     * (R1-47, SEC-25), both. The researcher page and the send action ask this one method.
     */
    public function acceptsMessages(): bool
    {
        return $this->open_to_collaboration && $this->members_may_write;
    }

    /** @return list<string> the research interests as tags */
    public function interestTags(): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) $this->interests)), fn ($tag) => $tag !== ''));
    }

    public function initials(): string
    {
        return Str::upper(Str::substr($this->first_name, 0, 1).Str::substr($this->last_name, 0, 1));
    }

    /** The member's saved library (R2-10). */
    public function savedPublications(): BelongsToMany
    {
        return $this->belongsToMany(Publication::class, 'saved_publications')->withPivot('created_at');
    }

    /** The member's claims to be an author of an abstract (R4-35). Always read through the signed-in member. */
    public function abstractClaims(): HasMany
    {
        return $this->hasMany(ConferenceAbstractClaim::class);
    }

    /** The member's saved searches (R2-12). */
    public function savedSearches(): HasMany
    {
        return $this->hasMany(SavedSearch::class);
    }

    /** Give the user a role. Does nothing if they hold it already. */
    public function giveRole(Role $role): void
    {
        $this->roles()->firstOrCreate(['role' => $role]);
        $this->unsetRelation('roles');
    }

    /**
     * Our own e-mail with ERN wording, in place of the framework's notification.
     * Only approved members get it. The person asking sees the same answer either way.
     */
    public function sendPasswordResetNotification($token): void
    {
        if (! $this->isApproved()) {
            return;
        }

        // Sent after the answer, so that it takes as long for a member's address as for any other.
        defer(function () use ($token) {
            try {
                if (! FormMailCap::allow()) {
                    return;
                }
                Mail::to($this->email)->send(new PasswordResetLink($this, $token));
            } catch (Throwable $e) {
                Log::warning('A password link could not be sent.', ['member' => $this->id, 'error' => $e::class]);
            }
        });
    }
}
