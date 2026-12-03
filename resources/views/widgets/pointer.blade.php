<section aria-labelledby="widget-timeclock-titre">
    <h2 id="widget-timeclock-titre">{{ __('timeclock.widget_title') }}</h2>

    @include('timeclock::partials.pointer', ['etat' => $etat, 'idSuffixe' => 'widget'])

    <p><a href="{{ route('bundle.timeclock.index') }}">{{ __('timeclock.see_history') }}</a></p>
</section>
