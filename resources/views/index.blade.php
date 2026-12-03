@component('layouts.app', ['titre' => __('timeclock.page_title')])
    <h1>{{ __('timeclock.page_title') }}</h1>
    <p>{{ __('timeclock.page_hint') }}</p>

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

    @include('timeclock::partials.pointer', ['etat' => $etat, 'idSuffixe' => 'page'])

    <h2>{{ __('timeclock.history_title') }}</h2>

    <form method="get" action="{{ route('bundle.timeclock.index') }}">
        <label for="timeclock-du">{{ __('timeclock.field_from') }}</label>
        <input id="timeclock-du" type="date" name="du" value="{{ $du }}">
        <label for="timeclock-au">{{ __('timeclock.field_to') }}</label>
        <input id="timeclock-au" type="date" name="au" value="{{ $au }}">
        <button class="button" type="submit">{{ __('timeclock.filter') }}</button>
    </form>

    @if ($historique === [])
        <p>{{ __('timeclock.none') }}</p>
    @else
        <table>
            <thead>
                <tr>
                    <th>{{ __('timeclock.col_store') }}</th>
                    <th>{{ __('timeclock.col_start') }}</th>
                    <th>{{ __('timeclock.col_end') }}</th>
                    <th>{{ __('timeclock.col_duration') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($historique as $ligne)
                    <tr>
                        <td>{{ $ligne->magasin }}</td>
                        <td>{{ $ligne->debut_local->format('Y-m-d H:i') }}</td>
                        <td>{{ $ligne->fin_local?->format('Y-m-d H:i') ?? __('timeclock.open') }}</td>
                        <td>{{ $ligne->duree_minutes === null ? '' : intdiv($ligne->duree_minutes, 60).':'.str_pad((string) ($ligne->duree_minutes % 60), 2, '0', STR_PAD_LEFT) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    @if ($peutGerer)
        <p><a href="{{ route('bundle.timeclock.manage') }}">{{ __('timeclock.manage_link') }}</a></p>
    @endif
@endcomponent
