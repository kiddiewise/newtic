@extends('layouts.store')
@section('content')
<main class="legal-content-shell container" id="content"><nav class="legal-breadcrumb" aria-label="Sayfa konumu"><a href="{{ route('home') }}">Ana sayfa</a><span aria-hidden="true">/</span>{{ $page->title }}</nav><article class="legal-paper"><h1>{{ $page->title }}</h1><div class="legal-paper-body">{{ $page->body }}</div></article></main>
@endsection
