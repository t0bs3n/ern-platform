<?php

namespace Tests\Support;

use App\Press\HostResolver;
use Closure;

/** A host lookup for tests (R6-03): no name server is asked. Counts every call; answers can change from call to call (a rebinding). */
class FakeHostResolver implements HostResolver
{
    /** @var list<string> the hosts asked, in order */
    public array $calls = [];

    /** @var array<string, list<list<string>>> */
    private array $queued = [];

    /** @param array<string, list<string>> $map host => addresses (always the same answer) */
    public function __construct(private array $map = [], public ?Closure $onCall = null) {}

    /** @param list<string> $addresses */
    public function set(string $host, array $addresses): self
    {
        $this->map[$host] = $addresses;

        return $this;
    }

    /** Answers for the next calls for this host, one list per call; after them the fixed answer is used again. @param list<string> ...$answers */
    public function queue(string $host, array ...$answers): self
    {
        $this->queued[$host] = array_merge($this->queued[$host] ?? [], $answers);

        return $this;
    }

    public function addresses(string $host): array
    {
        $this->calls[] = $host;
        if ($this->onCall !== null) {
            ($this->onCall)($host);
        }
        if (! empty($this->queued[$host])) {
            return array_shift($this->queued[$host]);
        }

        return $this->map[$host] ?? [];
    }
}
