<!DOCTYPE html>
<html lang="sk">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }}</title>
    <meta name="description" content="{{ $description }}">
    @include('partials.favicon')
</head>
<body>
<div id="app"></div>
<script type="application/json" id="bz-page-data">@json($pageData)</script>
@vite(['resources/css/app.less', 'resources/js/site.js'])
</body>
</html>
