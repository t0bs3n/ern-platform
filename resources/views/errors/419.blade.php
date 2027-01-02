@extends('layouts.site', ['title' => 'This form has expired'])

@section('content')
    @include('errors._page', ['heading' => 'This form has expired', 'text' => 'The page was open for a long time, so the form can no longer be sent. Go back, reload the page and send it again.'])
@endsection
