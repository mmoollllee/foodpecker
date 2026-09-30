<x-mail::message>
# Lead-Rolle für „{{ $round->title }}“

Hallo,

{{ $requestedBy->fullName() }} möchte dir die Lead-Rolle für die Bestellrunde **{{ $round->title }}** übergeben. Die Runde ist gerade in der Phase „{{ $round->phase->getLabel() }}“.

Als Lead koordinierst du die Runde: Preise bei den Lieferanten einholen, den Bestellvorschlag zur Abstimmung stellen, die finale Bestellung aufgeben, Zahlungen abhaken und die Abholung organisieren. Die Mails an die Gruppe und an die Lieferanten bereitet Foodpecker für dich vor.
@if ((float) $round->lead_fee_percent > 0)
Für deinen Aufwand bekommst du {{ number_format((float) $round->lead_fee_percent, 1, ',', '.') }} % der Bestellsumme.
@endif

Die Übergabe gilt erst, wenn du zustimmst. Passt es dir gerade nicht, lehnst du einfach ab — dann bleibt {{ $requestedBy->first_name }} Lead. Sprecht euch am besten kurz ab: Antworte einfach auf diese E-Mail.

<x-mail::button :url="$roundUrl">
Zur Runde — annehmen oder ablehnen
</x-mail::button>

Viele Grüße<br>
Dein Foodpecker
</x-mail::message>
