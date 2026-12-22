@extends('admin.layout', ['tab' => 'conference', 'pageTitle' => ($sponsor->exists ? 'Edit '.$sponsor->name : 'Add a sponsor').' | Admin area'])

@section('panel')
    @php($isNew = ! $sponsor->exists)
    <form class="x-card x-stack" style="gap:1rem;max-width:48rem" method="POST" enctype="multipart/form-data" novalidate
        action="{{ $isNew ? route('admin.conference.sponsors.store', $conference) : route('admin.conference.sponsors.update', [$conference, $sponsor]) }}">
        @csrf
        @unless ($isNew)
            @method('PUT')
            <input type="hidden" name="seen" value="{{ \App\Support\SeenStamp::field($sponsor, \App\Http\Controllers\Admin\ConferenceSponsorController::FORM_COLUMNS) }}">
        @endunless
        <div class="x-row x-between">
            <h2 class="x-card-h" style="margin:0">{{ $isNew ? 'Add a sponsor to '.$conference->name : 'Edit '.$sponsor->name }}</h2>
            <a class="x-link" href="{{ route('admin.conference.sponsors.index', $conference) }}">Back to the sponsors</a>
        </div>

        <x-field name="name" label="Name" :value="old('name', $sponsor->name)" mark="required" />
        <x-select name="level" label="Level" :options="\App\Models\ConferenceSponsor::LEVELS" :value="old('level', $sponsor->level)" mark="required" />
        <x-field name="link" label="Link to the sponsor's website" type="url" :value="old('link', $sponsor->link)" help="Starts with https://. At most 500 characters." />

        <x-field name="logo" label="Logo" type="file" accept="image/png,image/jpeg" help="PNG or JPEG, at most 2 MB. It is shown at most 800 by 400 pixels." />
        @if ($sponsor->logo_path !== null)
            <p class="x-small x-muted" style="margin:0">A logo is stored ({{ $sponsor->logo_width }} by {{ $sponsor->logo_height }} pixels).</p>
        @endif

        <x-field name="agreed_on" label="The sponsor agreed to be shown on" type="date" :value="old('agreed_on', $sponsor->agreed_on?->format('Y-m-d'))" help='Needed before you can tick "Show on the site".' />
        <div class="x-stack" style="gap:.25rem">
            <label class="x-check" for="f-shown"><input type="checkbox" id="f-shown" name="shown" value="1" @checked(session()->hasOldInput() ? old('shown') === '1' : $sponsor->shown)><span>Show on the site</span></label>
        </div>
        <x-field name="position" label="Position" type="number" min="0" max="65535" :value="old('position', $sponsor->position ?? 0)" help="Order inside the level, smallest first" />

        <div class="x-row">
            <button class="btn btn-primary x-btn-sm" type="submit">{{ $isNew ? 'Add the sponsor' : 'Save' }}</button>
            <a class="btn btn-outline x-btn-sm" href="{{ route('admin.conference.sponsors.index', $conference) }}">Cancel</a>
        </div>
    </form>

    @unless ($isNew)
        <div class="x-card x-stack" style="gap:1rem;max-width:48rem">
            @if ($sponsor->logo_path !== null)
                <form method="POST" action="{{ route('admin.conference.sponsors.logo.destroy', [$conference, $sponsor]) }}">
                    @csrf
                    @method('DELETE')
                    <button class="btn btn-outline x-btn-sm" type="submit">Remove the logo</button>
                </form>
            @endif
            <a class="x-link" href="{{ route('admin.conference.sponsors.delete', [$conference, $sponsor]) }}">Remove this sponsor</a>
        </div>
    @endunless
@endsection
