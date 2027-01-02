@extends('layouts.site', ['title' => 'Bad request'])

@section('content')
    @include('errors._page', ['heading' => 'Bad request', 'text' => 'The page could not read what was sent. Please go back and try again.'])
@endsection
