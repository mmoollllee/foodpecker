{{--
    An address that opens in the device's maps app to navigate there: Apple
    Maps on Apple devices, Google Maps everywhere else. Nothing is sent to
    either before somebody taps it.
--}}
@props(['address'])

@php
    $query = rawurlencode((string) preg_replace('/\s*\R\s*/', ', ', trim($address)));
    $href = preg_match('/iPhone|iPad|iPod|Macintosh/', (string) request()->userAgent())
        ? 'https://maps.apple.com/?q='.$query
        : 'https://www.google.com/maps/search/?api=1&query='.$query;
@endphp

<a href="{{ $href }}" target="_blank" rel="noopener" {{ $attributes->class('group inline-flex items-start gap-1') }}>
    <x-filament::icon icon="heroicon-m-map-pin" class="mt-0.5 size-4 shrink-0 text-primary-600 dark:text-primary-400" />
    <span class="whitespace-pre-line underline decoration-gray-300 underline-offset-2 group-hover:decoration-current dark:decoration-gray-600">{{ $address }}</span>
</a>
