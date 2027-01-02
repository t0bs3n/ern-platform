@extends('layouts.site', ['title' => 'No access'])

@section('content')
    @include('errors._page', ['heading' => 'No access', 'text' => 'Your account does not have the right to open this page.'])
@endsection
