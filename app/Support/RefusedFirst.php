<?php

namespace App\Support;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Throwable;

/**
 * The framework looks up the records of an address before it asks for the role (R1-83). A person without the right would then get
 * "not found" for a missing record and "no permission" for an existing one, and could count reviews or submissions. So a missing
 * record answers with the refusal of the role or policy, whenever one of them refuses anyway.
 */
final class RefusedFirst
{
    public static function instead(ModelNotFoundException $missing): Throwable
    {
        $route = request()->route();
        if (! $route instanceof Route || request()->user() === null) {
            return $missing;
        }
        foreach ($route->gatherMiddleware() as $middleware) {
            if (! is_string($middleware) || ! str_starts_with($middleware, 'can:')) {
                continue;
            }
            $words = explode(',', Str::after($middleware, 'can:'));
            $ability = array_shift($words);
            $about = array_map(fn (string $word) => str_contains($word, '\\') ? $word : $route->parameter($word), $words);
            // A rule about the missing record itself cannot be asked.
            if (array_filter($about, fn (mixed $value) => ! $value instanceof Model && ! (is_string($value) && class_exists($value))) !== []) {
                continue;
            }
            try {
                Gate::authorize($ability, $about);
            } catch (AuthorizationException $refused) {
                return $refused;
            }
        }

        return $missing;
    }
}
