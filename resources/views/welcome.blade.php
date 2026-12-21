<!DOCTYPE html>
<html lang="sk">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Beauty Zone Poprad | Estetická starostlivosť o tvár a telo</title>
    <meta
        name="description"
        content="Beauty Zone v Poprade: laserová epilácia, ošetrenia tváre a tela, úprava obočia a permanentný make-up na jednom mieste."
    >
    @include('partials.favicon')
</head>
<body>
<div id="app"></div>
<script type="application/json" id="bz-page-data">@json($pageData)</script>
@vite(['resources/css/app.less', 'resources/js/app.js'])
</body>
</html>
