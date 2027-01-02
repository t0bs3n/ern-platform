<?php

namespace App\Models;

use App\Atlas\Topics;
use App\Models\Concerns\HasPublisherUrl;
use Database\Factories\PublicationCandidateFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An article found by the nightly search, waiting for the Database Lead (R2-16). Never public:
 * no controller outside the Database tab reads this table.
 */
class PublicationCandidate extends Model
{
    /** @use HasFactory<PublicationCandidateFactory> */
    use HasFactory;

    use HasPublisherUrl;

    public const NEW = 'new';

    public const PUBLISHED = 'published';

    public const REJECTED = 'rejected';

    public const DUPLICATE = 'duplicate';

    /** A decided candidate is deleted this many days after the decision. */
    public const KEEP_DECIDED_DAYS = 180;

    public $timestamps = false;

    protected $guarded = ['*'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'open_access' => 'boolean',
            'esports' => 'boolean',
            'classify_attempts' => 'integer',
            'classified_at' => 'immutable_datetime',
            'decided_at' => 'immutable_datetime',
            'found_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Publication, $this> */
    public function publication(): BelongsTo
    {
        return $this->belongsTo(Publication::class);
    }

    /** @return list<string> The topics the article check suggested (R9-06), the best one first. None for an article that is not about esports. */
    public function suggestedTopics(): array
    {
        return $this->esports === true ? array_values(array_filter(explode(';', (string) $this->suggested_topics), Topics::exists(...))) : [];
    }

    public function sourceLabel(): string
    {
        return ['crossref' => 'Crossref', 'openalex' => 'OpenAlex', 'pubmed' => 'PubMed'][$this->source] ?? ucfirst((string) $this->source);
    }
}
