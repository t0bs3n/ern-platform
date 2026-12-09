@extends('admin.layout', ['tab' => 'assembly', 'pageTitle' => 'General Assemblies | Admin area'])

@section('panel')
    <div style="min-width:0">
        <div class="x-row x-between" style="margin-bottom:1rem">
            <h2 class="x-h2" style="margin:0">General Assemblies</h2>
            <a class="btn btn-primary x-btn-sm" href="{{ route('admin.assembly.create') }}">Prepare an assembly</a>
        </div>
        @if ($assemblies->isEmpty())
            <div class="x-empty">No assembly prepared yet.</div>
        @else
            <div class="x-table">
                <table class="x-plaintable">
                    <thead><tr><th>Title</th><th>Date</th><th>Format</th><th>Status</th></tr></thead>
                    <tbody>
                        @foreach ($assemblies as $assembly)
                            <tr>
                                <td><a class="x-link" href="{{ route('admin.assembly.edit', $assembly) }}">{{ $assembly->title }}</a></td>
                                <td>{{ $assembly->whenText() }}</td>
                                <td>{{ $assembly->formatLabel() }}</td>
                                <td>{{ $assembly->statusLabel() }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
@endsection
