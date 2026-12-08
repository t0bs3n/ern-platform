<?php

namespace App\Support;

/**
 * R1-52: the ids of the fields that show an error message in this request, in page order.
 * The notice at the top of the page (components/form-errors) links to the first one.
 * It lives on the request object, so every request starts with an empty list.
 */
final class FormErrorTargets
{
    private const KEY = 'form-error-targets';

    public static function mark(string $id): void
    {
        $all = self::all();
        if (! in_array($id, $all, true)) {
            $all[] = $id;
            request()->attributes->set(self::KEY, $all);
        }
    }

    /** @return list<string> */
    public static function all(): array
    {
        $all = request()->attributes->get(self::KEY, []);

        return is_array($all) ? array_values($all) : [];
    }
}
