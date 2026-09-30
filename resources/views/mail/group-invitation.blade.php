<x-mail::message>
# Einladung zu „{{ $group->name }}“

Hallo,

@if ($invitedBy)
{{ $invitedBy }} hat dich zur Gruppe **{{ $group->name }}** bei Foodpecker eingeladen.
@else
Du wurdest zur Gruppe **{{ $group->name }}** bei Foodpecker eingeladen.
@endif

Mit Foodpecker bestellen Freundesgruppen gemeinsam Lebensmittel in größeren Mengen — möglichst direkt beim Erzeuger. So läuft eine Bestellrunde:

1. **Einkaufen:** Du legst in deinen Warenkorb, was du brauchst — als genaue Menge oder flexibel, etwa „zwischen 1 und 3 kg“.
2. **Abstimmen:** Große Gebinde werden aufgeteilt, die Lieferanten bestätigen die Preise, und alle stimmen dem Bestellvorschlag zu.
3. **Bezahlen und abholen:** Du zahlst deinen Anteil an die Person, die die Runde koordiniert, und holst deine Ware am Abholort ab.

Abgesprochen wird per E-Mail: Zu jedem Schritt bekommst du eine Nachricht — schau also ab und zu in dein Postfach.

<x-mail::button :url="$acceptUrl">
Einladung annehmen
</x-mail::button>

Wenn du schon ein Konto hast — auch unter einer anderen Mailadresse —, meldest du dich einfach an. Sonst legst du im Anschluss direkt eines an.

Der Link ist gültig bis {{ $invitation->expires_at?->format('d.m.Y H:i') }} Uhr.
@if ($invitedBy)
Fragen? Antworte einfach auf diese E-Mail.
@endif
Kannst du mit der Einladung nichts anfangen, ignorier sie einfach.

Viele Grüße<br>
Dein Foodpecker
</x-mail::message>
