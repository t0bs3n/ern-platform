@extends('admin.layout', ['tab' => 'teaching', 'pageTitle' => 'Preview | Teaching | Admin area'])

@php
    use App\Teaching\Lines;
    use App\Teaching\WithheldTalks;
@endphp

@section('panel')
    @include('admin.teaching._nav', ['part' => 'library'])
    @if ($withheld)
        <div class="x-card x-stack" style="gap:1rem;max-width:44rem">
            <p style="margin:0">{{ WithheldTalks::MESSAGE }}</p>
            <a class="x-link" href="{{ route('admin.teaching.library') }}">Back to the teaching library</a>
        </div>
    @else
        <div class="x-stack" style="gap:1rem;max-width:44rem">
            <div class="x-row x-between">
                <h2 class="x-h2" style="margin:0">Preview</h2>
                <a class="x-link" href="{{ route('admin.teaching.units.edit', $unit) }}">Back to the editor</a>
            </div>
            <div class="x-mail">
                <p class="x-small x-muted" style="margin:0 0 .375rem">Preview: what teachers will see after publishing</p>
                <h3 style="margin:0 0 .25rem">{{ $content['title'] }}</h3>
                @if (filled($content['speaker_line']))
                    <p class="x-small" style="margin:0 0 .5rem">{{ $content['speaker_line'] }}</p>
                @endif
                <p class="x-small" style="margin:0 0 .5rem">
                    @if (filled($content['topic']))<span class="x-tag x-grey">{{ $content['topic'] }}</span>@endif
                    @if (filled($content['level']))<span class="x-tag x-grey">{{ $content['level'] }}</span>@endif
                </p>
                @if (filled($content['prerequisites']))
                    <p class="x-small" style="margin:0 0 .5rem"><strong>Prerequisites:</strong> {{ $content['prerequisites'] }}</p>
                @endif
                @if (filled($content['brief_start']) || filled($content['brief_purpose']) || filled($content['brief_conclusion']))
                    <p class="x-small" style="margin:0 0 .25rem"><strong>In brief</strong></p>
                    <ul class="x-small x-botlist" style="margin:0 0 .5rem">
                        @if (filled($content['brief_start']))<li><strong>Starting point:</strong> {{ $content['brief_start'] }}</li>@endif
                        @if (filled($content['brief_purpose']))<li><strong>Purpose:</strong> {{ $content['brief_purpose'] }}</li>@endif
                        @if (filled($content['brief_conclusion']))<li><strong>Conclusion:</strong> {{ $content['brief_conclusion'] }}</li>@endif
                    </ul>
                @endif
                @foreach (['outcomes' => 'Students will be able to', 'questions_before' => 'Before the lecture', 'questions_seminar' => 'In the seminar'] as $key => $heading)
                    @php $items = Lines::split(is_string($content[$key]) ? $content[$key] : null); @endphp
                    @if ($items !== [])
                        <p class="x-small" style="margin:0 0 .25rem"><strong>{{ $heading }}</strong></p>
                        <ul class="x-small x-botlist" style="margin:0 0 .5rem">
                            @foreach ($items as $item)<li>{{ $item }}</li>@endforeach
                        </ul>
                    @endif
                @endforeach
                @if (filled($content['activity']))
                    <p class="x-small" style="margin:0 0 .25rem"><strong>Activity</strong></p>
                    <p class="x-small" style="margin:0 0 .5rem">{{ $content['activity'] }}</p>
                @endif
                @php
                    $chapterCount = is_array($content['chapters']) ? count($content['chapters']) : 0;
                    $length = is_numeric($content['recording_minutes']) ? (int) $content['recording_minutes'] : 0;
                @endphp
                @if ($length > 0)
                    <p class="x-small" style="margin:0 0 .5rem">Recording: {{ $length }} {{ $length === 1 ? 'minute' : 'minutes' }}, {{ $chapterCount }} {{ $chapterCount === 1 ? 'chapter' : 'chapters' }}.</p>
                @endif
                <p class="x-small" style="margin:0">Version 1.{{ $next }}</p>
            </div>
        </div>
    @endif
@endsection
