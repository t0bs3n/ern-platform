<?php

namespace App\Database\Sources;

/**
 * What a source says about one DOI when only the abstract is wanted (R2-27): the title, to check that the DOI
 * belongs to the entry, and the abstract as plain text, or null when the source has none.
 */
final readonly class DoiAbstract
{
    public function __construct(
        public string $title,
        public ?string $abstract,
    ) {}
}
