<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * An address our mail server can really send to (R1-83). The framework's rule also accepts "jörg@example.org" and "jorg@gmail",
 * which are allowed on paper only: such an address would hold up an e-mail to all members. The part before the @ needs plain
 * letters, and the part after it needs a dot. A domain with an umlaut is fine, the framework rewrites it.
 */
final class SendableAddress implements ValidationRule
{
    /** @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! self::accepts($value)) {
            // Own words: the messages of a form for "email" do not reach a rule object. A form with other words names this class.
            $fail('Enter an e-mail address, for example you@university.edu.');
        }
    }

    public static function accepts(string $address): bool
    {
        return preg_match('/\A[A-Za-z0-9.!#$%&\'*+\/=?^_`{|}~-]+@(?:[\p{L}\p{N}](?:[\p{L}\p{M}\p{N}-]*[\p{L}\p{M}\p{N}])?\.)+[\p{L}\p{N}](?:[\p{L}\p{M}\p{N}-]*[\p{L}\p{M}\p{N}])\z/u', trim($address)) === 1;
    }
}
