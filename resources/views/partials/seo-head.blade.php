{{-- The whole search and sharing head of a public page; data from App\Services\Site\SeoPages::head(). --}}
<title>{{ $seo['title'] }}</title>
    <meta name="description" content="{{ $seo['description'] }}">
@if ($seo['robots'])
    <meta name="robots" content="{{ $seo['robots'] }}">
@endif
@if ($seo['canonical'])
    <link rel="canonical" href="{{ $seo['canonical'] }}">
@endif
    <meta property="og:type" content="website">
    <meta property="og:locale" content="sk_SK">
    <meta property="og:site_name" content="{{ $seo['siteName'] }}">
    <meta property="og:title" content="{{ $seo['title'] }}">
    <meta property="og:description" content="{{ $seo['description'] }}">
@if ($seo['canonical'])
    <meta property="og:url" content="{{ $seo['canonical'] }}">
    <meta property="og:image" content="{{ $seo['image'] }}">
    <meta name="twitter:card" content="summary_large_image">
@endif
@if ($seo['structuredData'])
    <script type="application/ld+json">{!! json_encode($seo['structuredData'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) !!}</script>
@endif
