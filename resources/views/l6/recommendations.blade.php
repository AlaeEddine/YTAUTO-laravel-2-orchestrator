<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Laravel 2 — recommandations L6</title>
    <link rel="stylesheet" href="{{ asset('css/app.css') }}">
    <style>
        body { font-family: system-ui, sans-serif; margin: 1.5rem; color: #1f2937; }
        table { border-collapse: collapse; width: 100%; margin-bottom: 2rem; font-size: .9rem; }
        th, td { border: 1px solid #d1d5db; padding: .4rem .55rem; text-align: left; }
        th { background: #f3f4f6; }
        .badge { padding: .1rem .4rem; border-radius: .3rem; background: #e5e7eb; }
        .muted { color: #6b7280; }
        nav a { margin-right: 1rem; }
    </style>
</head>
<body>
<nav>
    <a href="{{ route('dashboard') }}">Dashboard</a>
    <a href="{{ route('runs.index') }}">Runs</a>
    <a href="{{ route('history') }}">History</a>
    <a href="{{ route('l6.recommendations') }}"><strong>Recommandations L6</strong></a>
</nav>

<h1>Recommandations L6 reçues par L2</h1>
<p class="muted">
    Consommateur : {{ $enabled ? 'activé' : 'désactivé' }} ·
    Injection éditoriale : {{ $injection ? 'activée' : 'désactivée' }} ·
    Aucune recommandation n’est appliquée sans décision explicite.
</p>

<h2>Disponibles / décidées</h2>
<table>
    <thead><tr><th>ID L2</th><th>ID L6</th><th>Stratégie</th><th>Langue</th><th>v</th><th>Statut L6</th><th>Décision L2</th><th>Expire</th><th>Hash</th></tr></thead>
    <tbody>
    @forelse ($recommendations as $recommendation)
        <tr>
            <td>#{{ $recommendation->id }}</td>
            <td>#{{ $recommendation->l6_recommendation_id }}</td>
            <td>{{ $recommendation->strategy_key }}</td>
            <td>{{ $recommendation->language ?? '—' }}</td>
            <td>{{ $recommendation->version }}</td>
            <td>{{ $recommendation->l6_status }}</td>
            <td><span class="badge">{{ $recommendation->decision }}</span></td>
            <td>{{ $recommendation->expires_at?->toIso8601String() ?? '—' }}</td>
            <td class="muted">{{ substr($recommendation->payload_hash, 0, 12) }}</td>
        </tr>
    @empty
        <tr><td colspan="9">Aucune recommandation. Lancer <code>php artisan l6:recommendations --pull</code>.</td></tr>
    @endforelse
    </tbody>
</table>

<h2>Utilisation jusqu’à la génération éditoriale</h2>
<table>
    <thead><tr><th>Recommandation</th><th>Run L2</th><th>Script généré</th><th>Langue</th><th>Point d’injection</th><th>Résultat</th><th>Retour L6</th></tr></thead>
    <tbody>
    @forelse ($usages as $usage)
        <tr>
            <td>#{{ $usage->recommendation_id }} (L6 #{{ $usage->l6_recommendation_id }})</td>
            <td>{{ $usage->pipeline_run_id ?? '—' }}</td>
            <td>{{ $usage->generated_script_id ?? '—' }}</td>
            <td>{{ $usage->language }}</td>
            <td>{{ $usage->injection_point }}</td>
            <td>{{ $usage->result }}</td>
            <td>{{ $usage->l6_feedback_state }}</td>
        </tr>
    @empty
        <tr><td colspan="7">Aucune recommandation utilisée pour l’instant.</td></tr>
    @endforelse
    </tbody>
</table>

<h2>Résultats observés / retour vers L6</h2>
<table>
    <thead><tr><th>Événement</th><th>Contenu L2</th><th>Envoi</th><th>Tentatives</th><th>Envoyé le</th></tr></thead>
    <tbody>
    @forelse ($events as $event)
        <tr>
            <td>{{ $event->event }}</td>
            <td>{{ $event->l2_content_id ?? '—' }}</td>
            <td>{{ $event->feedback_status }}</td>
            <td>{{ $event->attempts }}</td>
            <td>{{ $event->sent_at?->toIso8601String() ?? '—' }}</td>
        </tr>
    @empty
        <tr><td colspan="5">Aucun événement de retour.</td></tr>
    @endforelse
    </tbody>
</table>
</body>
</html>
