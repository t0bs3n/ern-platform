@extends('admin.layout', ['tab' => 'conference', 'pageTitle' => 'Sponsors of '.$conference->name.' | Admin area'])

@section('panel')
    <div class="x-card x-stack" style="gap:1rem">
        <div class="x-row x-between">
            <h2 class="x-card-h" style="margin:0">Sponsors of {{ $conference->name }}</h2>
            <a class="btn btn-primary x-btn-sm" href="{{ route('admin.conference.sponsors.create', $conference) }}">Add a sponsor</a>
        </div>
        <a class="x-link" href="{{ route('admin.conference.index') }}">Back to the conferences</a>

        @if ($conference->isDraft())
            <p class="x-small x-muted" style="margin:0">This conference is a draft. Nothing shows on the site until it is published.</p>
        @endif

        @foreach (\App\Models\ConferenceSponsor::LEVELS as $key => $label)
            @continue (! isset($groups[$key]))
            <div class="x-stack" style="gap:.5rem">
                <h3 class="x-h3" style="margin:0">{{ $label }}</h3>
                <ul class="x-admlist">
                    @foreach ($groups[$key] as $sponsor)
                        <li>
                            <span>{{ $sponsor->name }}
                                <span class="x-tag {{ $sponsor->shown ? '' : 'x-grey' }}">{{ $sponsor->shown ? 'Shown' : 'Not shown' }}</span>
                                @if ($sponsor->logo_path === null)
                                    <small class="x-muted">No logo</small>
                                @elseif (! $sponsor->hasLogoFile())
                                    <small class="x-muted">Logo file missing: upload it again</small>
                                @endif
                            </span>
                            <a class="x-link" href="{{ route('admin.conference.sponsors.edit', [$conference, $sponsor]) }}">Edit<span class="x-vh"> {{ $sponsor->name }}</span></a>
                        </li>
                    @endforeach
                </ul>
            </div>
        @endforeach

        @if ($groups->isEmpty())
            <p class="x-muted" style="margin:0">No sponsors yet.</p>
        @endif
    </div>
@endsection
