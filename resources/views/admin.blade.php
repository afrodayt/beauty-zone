<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="robots" content="noindex, nofollow">
    <title>Beauté Zone — Админка</title>
    @include('partials.favicon')
    @vite(['resources/css/admin.less', 'resources/js/admin/app.js'])
    <script>
        window.__ADMIN_USER__ = {{ \Illuminate\Support\Js::from([
            'name' => auth()->user()?->name,
            'email' => auth()->user()?->email,
            'role' => auth()->user()?->role?->value,
        ]) }};
    </script>
</head>
<body>
<div id="admin-app"></div>
</body>
</html>
