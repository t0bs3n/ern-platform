<?php

namespace App\Console\Commands;

use App\Enums\Role;
use App\Models\MemberAdminLog;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;

/**
 * Removes the two-factor sign-in of an admin who lost the phone and the recovery codes (R1-29), started by
 * the GitHub button "Reset two-factor sign-in". Only for the very case that no other admin can do it on the
 * member page. The address comes on standard input, so it never appears in a process list or a log, and the
 * output never repeats it. The password stays as it is: the admin signs in with it and sets two-factor up again.
 */
#[Signature('ern:reset-two-factor {email? : For local use. On the server the address comes on standard input.}')]
#[Description('Remove the two-factor sign-in of an admin who cannot sign in any more')]
class ResetTwoFactor extends Command
{
    /** @var resource|null Where the address is read from; tests may replace it. */
    public static $addressStream = null;

    public function handle(): int
    {
        $email = Str::lower(trim((string) ($this->argument('email') ?? fgets(self::$addressStream ?? STDIN))));

        if (Validator::make(['email' => $email], ['email' => ['required', 'email:rfc', 'max:255']])->fails()) {
            $this->error('This is not a valid e-mail address. Nothing was changed.');

            return self::FAILURE;
        }

        // A database error would repeat the address in its message, so only fixed texts are shown.
        try {
            $admin = User::where('email', $email)->whereNotNull('approved_at')->first();

            // One sentence for an unknown address and for a member who is not an admin: other members
            // go to an admin, who uses the member page.
            if ($admin === null || ! $admin->hasRole(Role::Admin)) {
                $this->error('No admin with this address was found. Nothing was changed.');

                return self::FAILURE;
            }
            if ($admin->two_factor_secret === null) {
                $this->error('This admin has no two-factor sign-in. Nothing was changed.');

                return self::FAILURE;
            }

            DB::transaction(function () use ($admin) {
                app(DisableTwoFactorAuthentication::class)($admin);
                MemberAdminLog::write(MemberAdminLog::TWO_FACTOR_RESET, null, $admin->id);
            });
        } catch (\Throwable $e) {
            $this->error('The database could not be used ('.class_basename($e).'). Nothing was changed. Check the database lines in shared/.env.');

            return self::FAILURE;
        }

        $this->info('Two-factor sign-in was removed. Sign in with the password and set it up again at once.');

        return self::SUCCESS;
    }
}
