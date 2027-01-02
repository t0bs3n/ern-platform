@extends('layouts.site', ['title' => 'This address only takes a form'])

@section('content')
    @include('errors._page', ['heading' => 'This address only takes a form', 'text' => 'The browser asked for a page that exists only after a form was sent. Nothing was changed. Open the page with the form again.'])
@endsection
