<li @if (strpos((string) Route::currentRouteName(), 'fcleaner.') === 0) class="active" @endif>
    <a href="{{ route('fcleaner.index') }}">FCleaner</a>
</li>
