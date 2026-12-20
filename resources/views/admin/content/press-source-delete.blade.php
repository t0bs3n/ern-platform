@extends('admin.layout', ['tab' => 'content', 'pageTitle' => 'Remove a source | Admin area'])

@section('panel')
    <div class="x-card x-stack" style="gap:1rem;max-width:48rem">
        <h2 class="x-card-h" style="margin:0">Remove a source</h2>
        <p style="margin:0">Remove {{ $source->name }}? Its headlines leave the member area too. This cannot be undone.</p>
        <form class="x-row" method="POST" action="{{ route('admin.content.press.sources.destroy', $source) }}">
            @csrf
            @method('DELETE')
            <button class="btn btn-primary x-btn-sm" type="submit">Remove the source</button>
            <a class="btn btn-outline x-btn-sm" href="{{ route('admin.content.press.sources.edit', $source) }}">Cancel</a>
        </form>
    </div>
@endsection
