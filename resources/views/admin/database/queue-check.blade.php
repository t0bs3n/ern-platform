@extends('admin.layout', ['tab' => 'database', 'pageTitle' => 'Check before publishing | Database | Admin area'])

@section('panel')
    @include('admin.database._nav', ['part' => 'queue'])
    <div class="x-stack" style="gap:1rem;max-width:44rem">
        <div class="x-row x-between">
            <h2 class="x-h2" style="margin:0">Check before publishing</h2>
            <a class="x-link" href="{{ route('admin.database.queue', $pages) }}">Back to the queue</a>
        </div>
        <div class="x-card x-stack" style="gap:.75rem">
            @include('admin.database._candidate', ['candidate' => $candidate])
            @if ($sameTitle !== null)
                @include('admin.database._same-title', ['entry' => $sameTitle])
            @endif
        </div>
        <form class="x-card x-stack" style="gap:1rem" method="POST" novalidate action="{{ route('admin.database.queue.publish', ['candidate' => $candidate] + $pages) }}">
            @csrf
            @if ($entry->exists)
                <input type="hidden" name="seen" value="{{ \App\Support\SeenStamp::field($entry, \App\Database\CandidateQueue::FORM_COLUMNS, $entry->atlasStamp()) }}">
            @endif
            @include('admin.database._fields', ['entry' => $entry, 'noSummary' => true, 'suggestedTopics' => $candidate->suggestedTopics()])
            <div class="x-row"><button class="btn btn-primary" type="submit">Publish</button></div>
        </form>
        <form method="POST" action="{{ route('admin.database.queue.reject', ['candidate' => $candidate] + $pages) }}">
            @csrf
            <button class="btn btn-outline x-btn-sm" type="submit">Not esports</button>
        </form>
    </div>
@endsection
