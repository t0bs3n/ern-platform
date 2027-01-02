@extends('admin.layout', ['tab' => 'content', 'pageTitle' => 'Press sources | Admin area'])

@section('panel')
    <div class="x-stack" style="max-width:48rem">
        <div class="x-card x-stack" style="gap:1rem">
            <div class="x-row x-between">
                <h2 class="x-card-h" style="margin:0">Press sources</h2>
                @unless ($full)
                    <a class="btn btn-primary x-btn-sm" href="{{ route('admin.content.press.sources.create') }}">Add a source</a>
                @endunless
            </div>
            <a class="x-link" href="{{ route('admin.tab', 'content') }}">Back to the content</a>
            <a class="x-link" href="{{ route('admin.content.press.index') }}">Check the press headlines</a>
            <p class="x-small x-muted" style="margin:0">The platform reads the public feed of each active source once a day. Headlines may link only to these sites.</p>
            @if ($full)
                <p style="margin:0">There are 10 sources already. Remove one first.</p>
            @endif

            @forelse ($sources as $source)
                <div class="x-stack" style="gap:.25rem;border-top:1px solid hsl(var(--border));padding-top:.75rem">
                    <div>
                        <strong>{{ $source->name }}</strong>
                        <small class="x-muted">{{ $source->feedHost() }} · {{ $source->isPaused() ? 'Paused' : 'collected every day' }}</small>
                    </div>
                    <small class="x-muted">{{ $source->last_success_at ? 'Last collected '.$source->last_success_at->format('j F Y') : 'Not collected yet' }}</small>
                    @if ($source->problemSentence())
                        <small>{{ $source->problemSentence() }}</small>
                    @endif
                    <div class="x-row">
                        @unless ($source->isPaused())
                            <form method="POST" action="{{ route('admin.content.press.sources.fetch', $source) }}">
                                @csrf
                                <button class="btn btn-outline x-btn-sm" type="submit">Collect now<span class="x-vh"> {{ $source->name }}</span></button>
                            </form>
                        @endunless
                        <a class="x-link" href="{{ route('admin.content.press.sources.edit', $source) }}">Edit<span class="x-vh"> {{ $source->name }}</span></a>
                        <form method="POST" action="{{ route('admin.content.press.sources.'.($source->isPaused() ? 'resume' : 'pause'), $source) }}">
                            @csrf
                            <button class="btn btn-outline x-btn-sm" type="submit">{{ $source->isPaused() ? 'Resume' : 'Pause' }}<span class="x-vh"> {{ $source->name }}</span></button>
                        </form>
                        <a class="x-link" href="{{ route('admin.content.press.sources.delete', $source) }}">Remove<span class="x-vh"> {{ $source->name }}</span></a>
                    </div>
                </div>
            @empty
                <p class="x-muted" style="margin:0">No sources yet.</p>
            @endforelse
        </div>
    </div>
@endsection
