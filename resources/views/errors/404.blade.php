@extends('layouts.site', ['title' => 'Page not found'])

@section('content')
    @include('errors._page', ['heading' => 'Page not found', 'text' => 'The address does not match a page on this site.'])
@endsection
