@component('layouts.app', ['titre' => __('timeclock.manage_title')])
    <h1>{{ __('timeclock.manage_title') }}</h1>
    <p>{{ __('timeclock.manage_hint') }}</p>

    @if (session('statut'))
        <p role="status">{{ session('statut') }}</p>
    @endif

    @if ($errors->any())
        <ul role="alert">
            @foreach ($errors->all() as $erreur)
                <li>{{ $erreur }}</li>
            @endforeach
        </ul>
    @endif

    <form method="get" action="{{ route('bundle.timeclock.manage') }}">
        <label for="timeclock-filtre-magasin">{{ __('timeclock.field_store') }}</label>
        <select id="timeclock-filtre-magasin" name="store_id">
            <option value="">{{ __('timeclock.all_stores') }}</option>
            @foreach ($magasins as $id => $nom)
                <option value="{{ $id }}" @selected($magasinId === $id)>{{ $nom }}</option>
            @endforeach
        </select>
        <label for="timeclock-filtre-du">{{ __('timeclock.field_from') }}</label>
        <input id="timeclock-filtre-du" type="date" name="du" value="{{ $du }}">
        <label for="timeclock-filtre-au">{{ __('timeclock.field_to') }}</label>
        <input id="timeclock-filtre-au" type="date" name="au" value="{{ $au }}">
        <button class="button" type="submit">{{ __('timeclock.filter') }}</button>
    </form>

    @if ($lignes === [])
        <p>{{ __('timeclock.none') }}</p>
    @else
        @if (count($lignes) >= $limite)
            <p>{{ __('timeclock.limit_reached', ['max' => $limite]) }}</p>
        @endif

        @foreach ($lignes as $ligne)
            @php($gerable = $gerables === null || in_array((int) $ligne->store_id, $gerables, true))
            <article class="card" id="pointage-{{ $ligne->id }}">
                <header>
                    <strong>{{ $ligne->employe }}</strong>
                    <small>{{ $ligne->magasin }}</small>
                </header>
                <p>
                    {{ __('timeclock.real') }} :
                    {{ $ligne->debut_local->format('Y-m-d H:i') }} → {{ $ligne->fin_local?->format('Y-m-d H:i') ?? __('timeclock.open') }}
                    @if ($ligne->duree_minutes !== null)
                        ({{ intdiv($ligne->duree_minutes, 60) }}:{{ str_pad((string) ($ligne->duree_minutes % 60), 2, '0', STR_PAD_LEFT) }})
                    @endif
                </p>
                <p>
                    {{ __('timeclock.planned') }} :
                    @if ($ligne->prevu_debut_local)
                        {{ $ligne->prevu_debut_local->format('Y-m-d H:i') }} → {{ $ligne->prevu_fin_local?->format('H:i') }}
                    @else
                        {{ __('timeclock.no_shift') }}
                    @endif
                </p>

                @if ($gerable)
                    @if ($ligne->corrections > 0)
                        <p><a href="{{ route('bundle.timeclock.journal', $ligne->id) }}">{{ __('timeclock.journal_link', ['nombre' => $ligne->corrections]) }}</a></p>
                    @endif

                    <form method="post" action="{{ route('bundle.timeclock.correct', $ligne->id) }}">
                        @csrf
                        <input type="hidden" name="store_id" value="{{ $magasinId }}">
                        <input type="hidden" name="du" value="{{ $du }}">
                        <input type="hidden" name="au" value="{{ $au }}">
                        <label for="timeclock-debut-{{ $ligne->id }}">{{ __('timeclock.field_start') }}</label>
                        <input id="timeclock-debut-{{ $ligne->id }}" type="datetime-local" name="debut" value="{{ $ligne->debut_local->format('Y-m-d\TH:i') }}" required>
                        <label for="timeclock-fin-{{ $ligne->id }}">{{ __('timeclock.field_end') }}</label>
                        <input id="timeclock-fin-{{ $ligne->id }}" type="datetime-local" name="fin" value="{{ $ligne->fin_local?->format('Y-m-d\TH:i') }}">
                        <small>{{ __('timeclock.field_end_hint') }}</small>
                        <label for="timeclock-motif-{{ $ligne->id }}">{{ __('timeclock.field_reason') }}</label>
                        <input id="timeclock-motif-{{ $ligne->id }}" type="text" name="motif" maxlength="{{ \Kintai\Bundles\Timeclock\Pointeuse::MOTIF_MAX }}" required>
                        <button class="button" type="submit">{{ __('timeclock.correct') }}</button>
                    </form>

                    <form method="post" action="{{ route('bundle.timeclock.destroy', $ligne->id) }}">
                        @csrf
                        <input type="hidden" name="store_id" value="{{ $magasinId }}">
                        <input type="hidden" name="du" value="{{ $du }}">
                        <input type="hidden" name="au" value="{{ $au }}">
                        <label for="timeclock-motif-suppr-{{ $ligne->id }}">{{ __('timeclock.field_reason') }}</label>
                        <input id="timeclock-motif-suppr-{{ $ligne->id }}" type="text" name="motif" maxlength="{{ \Kintai\Bundles\Timeclock\Pointeuse::MOTIF_MAX }}" required>
                        <button class="button" type="submit">{{ __('timeclock.delete') }}</button>
                    </form>
                @endif
            </article>
        @endforeach
    @endif

    {{-- Un gérant sans `clock` n'a pas la page « Mon pointage » (403) : pas de lien vers elle. --}}
    @if ($peutPointer)
        <p><a href="{{ route('bundle.timeclock.index') }}">{{ __('timeclock.back') }}</a></p>
    @endif
@endcomponent
