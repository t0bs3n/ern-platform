<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Response;

/**
 * Text that no browser sends (R1-81): bytes that are no UTF-8 would crash a page or the database, so such a request is refused
 * with a plain "Bad request". A null character can come with pasted text: it is taken out, so that nobody loses what they typed.
 */
class CleanBrokenInput
{
    public function handle(Request $request, Closure $next): Response
    {
        $this->clean($request->query);
        // A form is in the same bag as the address when the request is a GET.
        if ($request->request !== $request->query) {
            $this->clean($request->request);
        }

        // The framework's own sign-in and password forms expect one e-mail address, never a list.
        if ($request->is('members/sign-in', 'members/forgot-password', 'members/reset-password')) {
            foreach ([$request->request, $request->query] as $bag) {
                if (is_array($bag->all()['email'] ?? null)) {
                    $bag->remove('email');
                }
            }
        }

        return $next($request);
    }

    private function clean(InputBag $bag): void
    {
        $values = $bag->all();
        $changed = false;
        array_walk_recursive($values, function (mixed &$value, int|string $key) use (&$changed): void {
            abort_unless(mb_check_encoding((string) $key, 'UTF-8'), 400);
            if (is_string($value)) {
                abort_unless(mb_check_encoding($value, 'UTF-8'), 400);
                if (str_contains($value, "\0")) {
                    $value = str_replace("\0", '', $value);
                    $value = $value === '' ? null : $value;
                    $changed = true;
                }
            }
        });
        if ($changed) {
            $bag->replace($values);
        }
    }
}
