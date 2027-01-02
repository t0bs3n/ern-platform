@extends('layouts.site', ['title' => 'Too many tries'])

@section('content')
    @include('errors._page', ['heading' => 'Too many tries', 'text' => 'Too many requests. Please try again later.'])
@endsection
