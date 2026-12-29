{{-- Layout untuk halaman reset password (auth/passwords/*). --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ config('app.name', 'UUDP') }}</title>
    <link href="{{ asset('css/app.css') }}" rel="stylesheet">
</head>
<body>
    <main class="py-5">
        @yield('content')
        <p class="text-center mt-3"><a href="{{ route('login') }}">Login</a></p>
    </main>
</body>
</html>
