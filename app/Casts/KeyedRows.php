<?php

namespace App\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * A JSON list of rows whose keys come back in a fixed order.
 *
 * MySQL's JSON type stores object keys sorted by length, so a row saved as
 * {heading, text} reads back as {text, heading}. This cast puts the named keys
 * first, in the order given (for example `KeyedRows::class.':heading,text'`),
 * and keeps any other keys after them. Lists that are not rows pass through.
 *
 * @implements CastsAttributes<array<int|string, mixed>|null, mixed>
 */
class KeyedRows implements CastsAttributes
{
    /** @var list<string> */
    private array $keys;

    public function __construct(string ...$keys)
    {
        $this->keys = array_values($keys);
    }

    public function get(Model $model, string $key, mixed $value, array $attributes): ?array
    {
        if ($value === null) {
            return null;
        }
        $decoded = json_decode((string) $value, true);
        if (! is_array($decoded)) {
            return null;
        }

        return array_map(fn ($row) => is_array($row) ? $this->ordered($row) : $row, $decoded);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        return json_encode($value, JSON_THROW_ON_ERROR);
    }

    /**
     * @param  array<int|string, mixed>  $row
     * @return array<int|string, mixed>
     */
    private function ordered(array $row): array
    {
        $first = [];
        foreach ($this->keys as $name) {
            if (array_key_exists($name, $row)) {
                $first[$name] = $row[$name];
                unset($row[$name]);
            }
        }

        return $first + $row;
    }
}
