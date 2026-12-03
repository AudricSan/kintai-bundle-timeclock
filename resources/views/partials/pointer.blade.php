{{-- Boutons d'entrée et de sortie : partagés par la page « Mon pointage » et le widget du tableau de bord. --}}
@if ($etat['ouvert'])
    <p role="status">
        <strong>{{ __('timeclock.in_service') }}</strong>
        {{ __('timeclock.since', ['heure' => $etat['ouvert']->debut_local->format('Y-m-d H:i'), 'magasin' => $etat['ouvert']->magasin]) }}
    </p>
    <form method="post" action="{{ route('bundle.timeclock.leave') }}">
        @csrf
        <button class="button" type="submit">{{ __('timeclock.clock_out') }}</button>
    </form>
@elseif ($etat['magasins'] === [])
    <p>{{ __('timeclock.error_no_store') }}</p>
@else
    <p>{{ __('timeclock.not_clocked_in') }}</p>
    <form method="post" action="{{ route('bundle.timeclock.enter') }}">
        @csrf
        @if (count($etat['magasins']) > 1)
            <label for="timeclock-magasin-{{ $idSuffixe ?? 'page' }}">{{ __('timeclock.field_store') }}</label>
            <select id="timeclock-magasin-{{ $idSuffixe ?? 'page' }}" name="store_id" required>
                @foreach ($etat['magasins'] as $id => $nom)
                    <option value="{{ $id }}">{{ $nom }}</option>
                @endforeach
            </select>
        @endif
        <button class="button" type="submit">{{ __('timeclock.clock_in') }}</button>
    </form>
@endif
