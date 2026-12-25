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
        // The site's own address with somebody else's port would go into the links of e-mails (R1-86). Only a port that is written out counts.
        if (preg_match('/:(\d+)$/D', (string) $request->headers->get('Host'), $port) === 1 && ! app()->environment('local', 'testing')) {
            abort_unless(in_array((int) $port[1], array_filter([$request->isSecure() ? 443 : 80, parse_url((string) config('app.url'), PHP_URL_PORT)]), true), 400);
        }
        $this->clean($request->query);
        // A page number that does not fit into a whole number (R1-86).
        if (is_string($page = $request->query->all()['page'] ?? null) && preg_match('/^\s*\+?\d{10,}/', $page) === 1) {
            $request->query->remove('page');
        }
        // A form is in the same bag as the address when the request is a GET.
        if ($request->request !== $request->query) {
            $this->clean($request->request);
        }

        // The framework's own sign-in and password forms expect one e-mail address and one token, never a list.
        if ($request->is('members/sign-in', 'members/forgot-password', 'members/reset-password')) {
            foreach ([$request->request, $request->query] as $bag) {
                foreach (['email', 'token'] as $name) {
                    if (is_array($bag->all()[$name] ?? null)) {
                        $bag->remove($name);
                    }
                }
            }
        }

        // Apps show the code as "123 456" (R1-86).
        if ($request->is('members/two-factor-challenge') && is_string($code = $request->request->all()['code'] ?? null)) {
            $request->request->set('code', preg_replace('/\s+/u', '', $code));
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
                // A browser counts a line break as one character and sends two: a text that just fits would be refused (R1-86).
                if (str_contains($value, "\r\n")) {
                    $value = str_replace("\r\n", "\n", $value);
                    $changed = true;
                }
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
