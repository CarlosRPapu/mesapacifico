<!doctype html>
@php($themeRestaurant = $restaurant ?? (isset($order) ? ($order->restaurant ?? null) : null))
@php($themePalette = \App\Support\RestaurantTheme::resolve($themeRestaurant?->theme_palette ?? null))
@php($themeVars = \App\Support\RestaurantTheme::cssVars($themePalette['key']))
<html lang="es" data-theme="{{ $themePalette['key'] }}" data-theme-mode="{{ $themePalette['mode'] }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="csrf-token" content="{{ csrf_token() }}">
<meta name="theme-color" content="{{ $themePalette['vars']['--bg-main'] }}">
@php($menuCssV = @filemtime(public_path('css/menu.css')) ?: '1')
<link rel="stylesheet" href="{{ asset('css/menu.css') }}?v={{ $menuCssV }}">
<style id="restaurant-theme">:root{@foreach($themeVars as $name => $value){{ $name }}:{{ $value }};@endforeach}</style>
<script>document.documentElement.classList.add('has-hero-entry');window.setTimeout(function(){document.documentElement.classList.add('hero-ready');},1100);</script>
<title>@yield('title','Menǧ')</title>
@stack('head')
</head>
<body>
<div class="ambient-scene" aria-hidden="true">
    <span class="ambient-beam ambient-beam-a"></span>
    <span class="ambient-beam ambient-beam-b"></span>
    <span class="ambient-glow ambient-glow-a"></span>
    <span class="ambient-glow ambient-glow-b"></span>
    <span class="ambient-ring ambient-ring-a"></span>
    <span class="ambient-ring ambient-ring-b"></span>
    <span class="ambient-plane ambient-plane-a"></span>
    <span class="ambient-plane ambient-plane-b"></span>
</div>
@yield('content')
@include('public.partials.legal_footer')
@include('partials.error-focus')
@stack('scripts')
</body>
</html>
