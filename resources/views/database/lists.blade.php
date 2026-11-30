@extends('layouts.site', ['nav' => 'database', 'title' => 'Reading lists', 'description' => 'Reading lists collect the publications on one subject.'])

@section('content')
    @include('database._header', ['tab' => 'lists'])
    <div class="container-ern content-wrap x-stack" style="padding-top:1.25rem">
        <p class="x-muted x-lead" style="margin:0">Reading lists collect the publications on one subject. Your own list holds what you saved.</p>
        <div class="quick-actions-grid">
            @foreach ($lists as $list)
                <a href="{{ route('database.list', $list->slug) }}" class="action-card focus-ring">
                    <div class="action-icon"><x-icon name="book" /></div>
                    <h2 class="x-h3">{{ $list->name }}</h2>
                    <p>{{ $list->note }}</p>
                    <span class="action-link">{{ (int) $list->entries_count }} {{ (int) $list->entries_count === 1 ? 'publication' : 'publications' }} <x-icon name="arrow" class="x-ic-sm" /></span>
                </a>
            @endforeach
            <a href="{{ url('/saved') }}" class="action-card focus-ring">
                <div class="action-icon"><x-icon name="save" /></div>
                <h2 class="x-h3">My saved publications</h2>
                <p>What you saved with “Save”. Kept in your saved library.</p>
                {{-- R2-10: the number saved, for members. --}}
                <span class="action-link">Open my saved library <x-icon name="arrow" class="x-ic-sm" /></span>
            </a>
        </div>
    </div>
@endsection
