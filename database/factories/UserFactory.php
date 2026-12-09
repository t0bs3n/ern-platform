<?php

namespace Database\Factories;

use App\Enums\Role;
use App\Members\MembershipKind;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Fortify\Fortify;
use PragmaRX\Google2FA\Google2FA;

/**
 * Invented members only. Institutions always carry "(example)".
 *
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    protected static ?string $password;

    /** The secret every test user with two-factor has (base32, tests only). A code comes from currentCode(). */
    public const TEST_TWO_FACTOR_SECRET = 'JBSWY3DPEHPK3PXP';

    /** The eight recovery codes of every test user with two-factor (invented). */
    public const TEST_RECOVERY_CODES = [
        'aaaaaaaaaa-1111111111', 'bbbbbbbbbb-2222222222', 'cccccccccc-3333333333', 'dddddddddd-4444444444',
        'eeeeeeeeee-5555555555', 'ffffffffff-6666666666', 'gggggggggg-7777777777', 'hhhhhhhhhh-8888888888',
    ];

    /** The six-digit code the authenticator app of a test user shows right now. */
    public static function currentCode(): string
    {
        return app(Google2FA::class)->getCurrentOtp(self::TEST_TWO_FACTOR_SECRET);
    }

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $first = fake()->firstName();
        $last = fake()->lastName();

        return [
            'first_name' => $first,
            'last_name' => $last,
            'slug' => Str::slug($first.' '.$last).'-'.Str::lower(Str::random(6)),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'institution' => fake()->city().' University (example)',
            'country' => fake()->country(),
            'career_stage' => fake()->randomElement(User::CAREER_STAGES),
            'listed_in_directory' => false,
            'approved_at' => now(),
        ];
    }

    /** Every user made by the factory is a member. */
    public function configure(): static
    {
        return $this->afterCreating(fn (User $user) => $user->giveRole(Role::Member));
    }

    /**
     * Extra roles on top of member. Admins in tests have confirmed two-factor sign-in, as on the live site
     * (R1-29); use ->withoutTwoFactor() after this to test the gate.
     */
    public function withRoles(Role ...$roles): static
    {
        $factory = $this->afterCreating(function (User $user) use ($roles) {
            foreach ($roles as $role) {
                $user->giveRole($role);
            }
        });

        return in_array(Role::Admin, $roles, true) ? $factory->withTwoFactor() : $factory;
    }

    /** Two-factor sign-in on and confirmed, with the public test secret. */
    public function withTwoFactor(): static
    {
        return $this->state(fn () => [
            'two_factor_secret' => Fortify::currentEncrypter()->encrypt(self::TEST_TWO_FACTOR_SECRET),
            'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(json_encode(self::TEST_RECOVERY_CODES)),
            'two_factor_confirmed_at' => now(),
        ]);
    }

    /** No two-factor sign-in at all. */
    public function withoutTwoFactor(): static
    {
        return $this->state(fn () => ['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null]);
    }

    /** An applicant who has not been approved yet. */
    public function unapproved(): static
    {
        return $this->state(fn () => ['approved_at' => null]);
    }

    /** A member who has not set a password yet. */
    public function withoutPassword(): static
    {
        return $this->state(fn () => ['password' => null]);
    }

    /** An ordinary member (R8-01). A factory user has no kind unless a state sets it. */
    public function ordinary(): static
    {
        return $this->state(fn () => ['membership_kind' => MembershipKind::Ordinary]);
    }

    public function extraordinary(): static
    {
        return $this->state(fn () => ['membership_kind' => MembershipKind::Extraordinary]);
    }

    public function honorary(): static
    {
        return $this->state(fn () => ['honorary' => true]);
    }

    /** A member who excluded e-mail for assembly invitations (R8-04). */
    public function byPost(): static
    {
        return $this->state(fn () => ['invite_by_post' => true, 'invite_by_post_at' => now()]);
    }

    public function unverified(): static
    {
        return $this->state(fn () => ['email_verified_at' => null]);
    }
}
