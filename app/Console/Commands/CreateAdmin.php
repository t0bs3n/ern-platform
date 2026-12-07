<?php

namespace App\Console\Commands;

use App\Enums\Role;
use App\Events\AdminRoleChanged;
use App\Models\MemberAdminLog;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Creates the first admin on the server (R0-11), started by the GitHub button "Create the first
 * admin". The address comes on standard input, so it never appears in a process list or a log,
 * and the output never repeats it. The admin has no password and sets one with "Forgot your
 * password?". The member role is given too, so the admin can use the member area and directory.
 */
#[Signature('ern:create-admin {email? : For local use. On the server the address comes on standard input.}')]
#[Description('Create an approved admin without a password (the first admin on a new server)')]
class CreateAdmin extends Command
{
    /** @var resource|null Where the address is read from; tests may replace it. */
    public static $addressStream = null;

    public function handle(): int
    {
        $email = Str::lower(trim((string) ($this->argument('email') ?? fgets(self::$addressStream ?? STDIN))));

        if (Validator::make(['email' => $email], ['email' => ['required', 'email:rfc', 'max:255']])->fails()) {
            $this->error('This is not a valid e-mail address. Nothing was created.');

            return self::FAILURE;
        }

        // A database error would repeat the address in its message, so only a fixed text is shown.
        try {
            if (User::where('email', $email)->exists()) {
                $this->error('A user with this address already exists. Nothing was created.');

                return self::FAILURE;
            }

            DB::transaction(function () use ($email) {
                $admin = new User(['first_name' => 'ERN', 'last_name' => 'Admin', 'email' => $email, 'listed_in_directory' => false]);
                $admin->slug = User::uniqueSlug('ERN', 'Admin');
                $admin->forceFill(['password' => null, 'approved_at' => now(), 'email_verified_at' => now()])->save();
                $admin->giveRole(Role::Member);
                $admin->giveRole(Role::Admin);
                MemberAdminLog::write(MemberAdminLog::ADMIN_CREATED, null, $admin->id, Role::Admin->value);
                AdminRoleChanged::dispatch($admin->id, null, true, CarbonImmutable::now('UTC'));
            });
        } catch (\Throwable $e) {
            $this->error('The database could not be used ('.class_basename($e).'). Nothing was created. Check the database lines in shared/.env.');

            return self::FAILURE;
        }

        $this->info('Admin created. Set the password with "Forgot your password?" on the sign-in page.');

        return self::SUCCESS;
    }
}
