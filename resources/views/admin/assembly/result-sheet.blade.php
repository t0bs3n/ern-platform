@extends('admin.layout', ['tab' => 'assembly', 'pageTitle' => 'Result sheet | Admin area'])

@section('panel')
    <div class="x-stack" style="gap:1rem;max-width:48rem">
        <div class="x-row x-between x-noprint">
            <p class="x-small" style="margin:0">Print it or save it as PDF with your browser's print function.</p>
            <a class="x-link" href="{{ route('admin.assembly.edit', $assembly) }}">Back to the assembly</a>
        </div>
        <h2 class="x-card-h" style="margin:0">Result sheet</h2>
        @include('assembly._record', ['sheet' => true])
    </div>
@endsection
