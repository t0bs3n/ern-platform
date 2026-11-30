<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Mail\TestMail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/** Helpers for the hosting test (R0-11): the test e-mail and the scheduler address. */
class SystemController extends Controller
{
    /** Sends the test e-mail to the signed-in admin's own address, and to nobody else. */
    public function testMail(Request $request): RedirectResponse
    {
        try {
            Mail::to($request->user()->email)->send(new TestMail(app()->environment()));
        } catch (\Throwable $e) {
            Log::warning('The test e-mail could not be sent.', ['exception' => $e::class]);

            return back()->with('status', 'The e-mail could not be sent. Check the mail settings in the server\'s .env file.');
        }

        return back()->with('status', 'Test e-mail sent to your address.');
    }

    /**
     * Runs the scheduler, for hostings whose cron can only call a web address (docs/DEPLOY.md).
     * Without a long secret token in ERN_SCHEDULE_TOKEN this address does not exist.
     */
    public function runSchedule(string $token): Response
    {
        $expected = (string) config('ern.schedule_token');

        abort_if(strlen($expected) < 32 || ! hash_equals($expected, $token), 404);

        // A cron caller that hangs up early must not cut off the nightly jobs.
        ignore_user_abort(true);
        set_time_limit(600);
        // The jobs run as their own PHP processes. On a web request PHP cannot tell which
        // command-line PHP to use, and the hosting's default may be too old (docs/DEPLOY.md).
        if (filled(config('ern.php_cli'))) {
            putenv('PHP_BINARY='.config('ern.php_cli'));
        }

        Artisan::call('schedule:run');

        return response()->noContent();
    }
}
