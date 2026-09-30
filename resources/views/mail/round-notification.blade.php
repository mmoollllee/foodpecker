<x-mail::message>
{{ $body }}

@if ($personal !== [])
<x-mail::panel>
**Für dich{{ $recipientName ? ', '.$recipientName : '' }}:**

@foreach ($personal as $line)
- {{ $line }}
@endforeach
</x-mail::panel>
@endif

<x-mail::button :url="$roundUrl">
Zur Bestellrunde „{{ $roundTitle }}“
</x-mail::button>
</x-mail::message>
