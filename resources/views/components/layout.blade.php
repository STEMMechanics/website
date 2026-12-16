@props([
    'id' => null,
    'bodyClass' => '',
    'title' => null,
    'description' => null,
    'keywords' => null,
    'canonical' => null,
    'ogImage' => null,
    'noindex' => false,
    'jsonLd' => null,
])

@if(request()->attributes->get('sm_fragment'))
    {{ $slot }}
@else
@php
    $siteName = 'STEMMechanics';
    $pageTitle = trim((string) ($title ?? ''));
    $fullTitle = $pageTitle !== '' ? $siteName . ' - ' . $pageTitle : $siteName;

    $defaultDescription = 'Hands-on STEM workshops, creative technology programs, and community learning experiences by STEMMechanics.';
    $metaDescription = trim((string) ($description ?? ''));
    if ($metaDescription === '') {
        $metaDescription = $defaultDescription;
    }

    $canonicalUrl = trim((string) ($canonical ?? url()->current()));
    if ($canonicalUrl === '') {
        $canonicalUrl = url()->current();
    }

    $ogImageUrl = trim((string) ($ogImage ?? asset('home-hero.webp')));
    if ($ogImageUrl === '') {
        $ogImageUrl = asset('home-hero.webp');
    }

    $robots = filter_var($noindex, FILTER_VALIDATE_BOOL) ? 'noindex, nofollow' : 'index, follow';
    $metaKeywords = trim((string) ($keywords ?? ''));

    $jsonLdBlocks = [];
    if (is_array($jsonLd)) {
        if (array_is_list($jsonLd)) {
            $jsonLdBlocks = $jsonLd;
        } else {
            $jsonLdBlocks = [$jsonLd];
        }
    } elseif (is_string($jsonLd) && trim($jsonLd) !== '') {
        $decoded = json_decode($jsonLd, true);
        if (is_array($decoded)) {
            $jsonLdBlocks = array_is_list($decoded) ? $decoded : [$decoded];
        }
    }

    $organizationSchema = [
        '@context' => 'https://schema.org',
        '@type' => 'Organization',
        'name' => $siteName,
        'url' => url('/'),
        'logo' => asset('logo.svg'),
    ];

    $webPageSchema = [
        '@context' => 'https://schema.org',
        '@type' => 'WebPage',
        'name' => $pageTitle !== '' ? $pageTitle : $siteName,
        'description' => $metaDescription,
        'url' => $canonicalUrl,
    ];
@endphp

<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="manifest" href="/manifest.webmanifest">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="gst-rate" content="{{ \App\Services\Finance\GstRate::current() }}">
    <meta name="gst-rates" content="{{ json_encode(\App\Services\Finance\GstRate::schedule()) }}">
    <meta name="smid" content="AC9E94587F163AD93174FBF3DFDF9645B886960F2F8DD6D60F81CDB6DCDA3BC3">
    <meta name="max-upload-size" content="{{ \App\Helpers::getMaxUploadSize(auth()->user()) }}">
    <meta name="media-upload-url" content="{{ auth()->check() ? route('media.store') : '' }}">

    <title>{{ $fullTitle }}</title>
    <meta name="description" content="{{ $metaDescription }}">
    @if($metaKeywords !== '')
        <meta name="keywords" content="{{ $metaKeywords }}">
    @endif
    <meta name="robots" content="{{ $robots }}">
    <link rel="canonical" href="{{ $canonicalUrl }}">

    <meta property="og:type" content="website">
    <meta property="og:site_name" content="{{ $siteName }}">
    <meta property="og:title" content="{{ $fullTitle }}">
    <meta property="og:description" content="{{ $metaDescription }}">
    <meta property="og:url" content="{{ $canonicalUrl }}">
    <meta property="og:image" content="{{ $ogImageUrl }}">

    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="{{ $fullTitle }}">
    <meta name="twitter:description" content="{{ $metaDescription }}">
    <meta name="twitter:image" content="{{ $ogImageUrl }}">

    <script nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}" type="application/ld+json">{!! json_encode($organizationSchema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}</script>
    <script nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}" type="application/ld+json">{!! json_encode($webPageSchema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}</script>
    @foreach($jsonLdBlocks as $schema)
        @if(is_array($schema))
            <script nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}" type="application/ld+json">{!! json_encode($schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}</script>
        @endif
    @endforeach

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Poppins:ital,wght@0,400;0,700;1,400;1,700&amp;display=swap">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" integrity="sha512-SnH5WK+bZxgPHs44uWIX+LLJAJ9/2PkPKZ5QiAj6Ta86w+fsb2TkcmfRyVX3pBnMFcV7oQPJkl9QevSCWr3W6A==" crossorigin="anonymous" referrerpolicy="no-referrer" />
    <script nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}" src="{{ \Illuminate\Support\Facades\Vite::asset('node_modules/sweetalert2/dist/sweetalert2.all.min.js') }}"></script>
    <script nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}" src="/popup-dismiss-guard.js?v={{ @filemtime(public_path('popup-dismiss-guard.js')) ?: time() }}"></script>
    <script nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}" src="/script.js?v={{ @filemtime(public_path('script.js')) ?: time() }}"></script>

    @livewireStyles
    @if(app()->environment('local') && \Illuminate\Support\Facades\Vite::isRunningHot())
        @viteReactRefresh
    @endif
    @stack('head')
    @vite('resources/js/app.js')
    @vite('resources/css/app.css')
    <style>
        button:not(:disabled) {
            cursor: pointer;
        }
    </style>
</head>
<body class="{{ $bodyClass }} {{ request()->routeIs('admin.*') ? 'sm-admin' : '' }} flex flex-col antialiased">
@if(trim((string)($appNotice ?? '')) !== '')
    <x-noticebar>{{ $appNotice }}</x-noticebar>
@endif
@if(session()->has('view_as'))
    <div class="w-full border-y border-amber-200 bg-amber-50 text-amber-950 shadow-sm" role="status">
        <div class="mx-auto flex max-w-7xl flex-wrap items-center justify-center gap-x-4 gap-y-2 px-4 py-2 sm:justify-between">
            <div class="flex min-w-0 flex-wrap items-center justify-center gap-2.5 text-center sm:justify-start sm:text-left">
                <span class="text-sm">Viewing the website as <strong class="font-semibold">{{ auth()->user()?->email ?? 'unknown' }}</strong></span>
            </div>
            <form method="POST" action="{{ route('view-as.exit') }}" class="inline-flex shrink-0">
                @csrf
                <button type="submit" class="inline-flex items-center gap-1.5 rounded-md border border-amber-300 bg-white px-3 py-1.5 text-xs font-semibold text-amber-950 shadow-sm transition hover:border-amber-400 hover:bg-amber-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-amber-500 focus-visible:ring-offset-2">
                    <i class="fa-solid fa-arrow-right-from-bracket" aria-hidden="true"></i>
                    Exit
                </button>
            </form>
        </div>
    </div>
@endif
<x-ui.loading-progress />
@if(! \App\Support\EndOfDays::enabled() || auth()->user()?->isAdmin())
    <x-navbar />
@endif
<div {{ $id ? 'id='.$id : '' }} class="grow">{{ $slot }}</div>
@if(! \App\Support\EndOfDays::enabled() || auth()->user()?->isAdmin())
    <x-footer />
@endif
<x-ui.flash-notifications />
<x-admin.background-run-notice />
@if(auth()->user()?->isAdmin() && !request()->routeIs('security.mfa.*') && (!config('security.admin_mfa_required') || auth()->user()->tfa_secret !== null))
    <x-push-prompt />
@endif
@stack('scripts')
@livewireScripts
</body>
</html>

@endif
