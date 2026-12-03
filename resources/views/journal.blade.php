@component('layouts.app', ['titre' => __('timeclock.journal_title')])
    <h1>{{ __('timeclock.journal_title') }}</h1>

    @forelse ($corrections as $ligne)
        <article class="card">
            <header>
                <strong>{{ __('timeclock.action_'.$ligne->action) }}</strong>
                <small>
                    {{ __('timeclock.by', ['acteur' => $ligne->acteur ?? '?']) }}
                    · {{ \Illuminate\Support\Carbon::parse($ligne->cree_le, 'UTC')->timezone(date_default_timezone_get())->format('Y-m-d H:i') }}
                </small>
            </header>
            <p>{{ __('timeclock.before') }} : {{ $ligne->ancien_debut_utc }} → {{ $ligne->ancien_fin_utc ?? __('timeclock.open') }} (UTC)</p>
            @if ($ligne->nouveau_debut_utc)
                <p>{{ __('timeclock.after') }} : {{ $ligne->nouveau_debut_utc }} → {{ $ligne->nouveau_fin_utc ?? __('timeclock.open') }} (UTC)</p>
            @endif
            <p>{{ __('timeclock.field_reason') }} : {{ $ligne->motif }}</p>
        </article>
    @empty
        <p>{{ __('timeclock.journal_none') }}</p>
    @endforelse

    {{-- `manage` seul (sans `view`) : la page de gestion répondrait 403 ; le lien n'est utile qu'avec `view`. --}}
    <p><a href="{{ route('bundle.timeclock.manage') }}">{{ __('timeclock.back_manage') }}</a></p>
@endcomponent
