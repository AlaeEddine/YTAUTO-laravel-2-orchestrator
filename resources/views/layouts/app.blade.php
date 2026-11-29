<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title ?? 'Laravel 2 - Narration Orchestrator' }}</title>
    <link rel="stylesheet" href="{{ asset('css/app.css') }}">
    @livewireStyles
</head>
<body>
<nav class="nav">
    <a class="nav__brand" href="{{ route('dashboard') }}">
        <strong>Laravel 2</strong><span>Narration Orchestrator</span>
    </a>
    <div class="nav__links">
        <a href="{{ route('dashboard') }}">Dashboard</a>
        <a href="{{ route('runs.index') }}">Runs</a>
        <a href="{{ route('editorial.index') }}">Editorial configs</a>
        <a href="{{ route('llm.index') }}">LLM providers</a>
        <a href="{{ route('settings') }}">Settings</a>
        <a href="{{ route('history') }}">History</a>
        <a href="{{ route('l6.recommendations') }}">L6 advice</a>
    </div>
</nav>

<main class="container">
    @if (session('status'))
        <div class="flash flash--ok">{{ session('status') }}</div>
    @endif
    @if (session('error'))
        <div class="flash flash--err">{{ session('error') }}</div>
    @endif

    {{ $slot }}
</main>

@livewireScripts
</body>
</html>
