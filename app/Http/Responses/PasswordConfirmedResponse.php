<?php

namespace App\Http\Responses;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Laravel\Fortify\Contracts\PasswordConfirmedResponse as PasswordConfirmedResponseContract;

class PasswordConfirmedResponse implements PasswordConfirmedResponseContract
{
    public function toResponse($request): JsonResponse|RedirectResponse
    {
        if ($request->wantsJson()) {
            return new JsonResponse('', 201);
        }

        // The framework does not replay the form that was refused: the member presses the button again.
        // Only an address on this site is followed (the framework would follow any stored address).
        $intended = (string) $request->session()->pull('url.intended', '');
        $target = $intended !== '' && parse_url($intended, PHP_URL_HOST) === $request->getHost()
            ? $intended
            : route('members');

        return redirect()->to($target)
            ->with('status', 'Password confirmed. Nothing has been saved or done yet. If you changed something on this page, change it again. Then press the button.');
    }
}
