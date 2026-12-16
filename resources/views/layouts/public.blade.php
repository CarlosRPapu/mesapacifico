<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="csrf-token" content="{{ csrf_token() }}">
<meta name="theme-color" content="#060c0b">
@php($menuCssV = @filemtime(public_path('css/menu.css')) ?: '1')
<link rel="stylesheet" href="{{ asset('css/menu.css') }}?v={{ $menuCssV }}">
<title>@yield('title','Menú')</title>
@stack('head')
</head>
<body>
@yield('content')
@include('public.partials.legal_footer')
@include('partials.error-focus')
@stack('scripts')
</body>
</html>
