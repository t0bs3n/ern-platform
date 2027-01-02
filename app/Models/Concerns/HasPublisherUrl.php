<?php

namespace App\Models\Concerns;

/** The link to the publisher of an entry of the research database, and of an article that waits for the Database Lead. */
trait HasPublisherUrl
{
    /** Where "Open at the publisher" leads: the DOI, or else an https address, or nowhere. */
    public function publisherUrl(): ?string
    {
        if ($this->doi) {
            return 'https://doi.org/'.implode('/', array_map('rawurlencode', explode('/', $this->doi)));
        }

        return $this->url && str_starts_with(strtolower($this->url), 'https://') ? $this->url : null;
    }
}
