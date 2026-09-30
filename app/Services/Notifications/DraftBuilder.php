<?php

namespace App\Services\Notifications;

use App\Enums\NotificationKind;
use App\Enums\ProposalStatus;
use App\Enums\RoundPhase;
use App\Models\Activity;
use App\Models\NotificationDraft;
use App\Models\PickupDate;
use App\Models\ProposalItemPackage;
use App\Models\Round;
use App\Models\RoundPackagePrice;
use App\Models\User;
use App\Services\Money\Money;
use App\Services\Rounds\NextRoundItems;
use Illuminate\Support\Collection;

class DraftBuilder
{
    /**
     * Activities that stay out of the mail: bookkeeping the round shows
     * anyway, and who paid or picked up.
     */
    private const QUIET_ACTIVITIES = [
        'payment_marked',
        'refund_paid',
        'pickup_marked',
        'cart_items_carried_over',
        'catalog_prices_adopted',
        'lead_handover_requested',
        'lead_handover_declined',
        'lead_handover_cancelled',
    ];

    /**
     * Steps the lead takes with several suppliers on the same day — told in
     * one line, e.g. "Bestellt bei „A“ und „B“".
     */
    private const SUPPLIER_STEPS = [
        'supplier_inquired' => 'Preise angefragt bei %s',
        'supplier_responded' => 'Rückmeldungen eingetragen von %s',
        'supplier_ordered' => 'Bestellt bei %s',
        'supplier_delivered' => 'Angekommen: die Lieferungen von %s',
    ];

    /**
     * The newest activities a mail lists — the rest is in the round's history.
     */
    private const MAX_ACTIVITIES = 15;

    /**
     * The biggest price changes a mail lists — all of them are in the proposal.
     */
    private const MAX_PRICE_CHANGES = 10;

    /**
     * Starts the paragraph with the reason for a phase change.
     */
    private const REASON_LABEL = '**Grund:**';

    public function __construct(private NextRoundItems $nextRound) {}

    /**
     * Erzeugt einen Benachrichtigungs-Entwurf, der die Änderungen seit dem
     * letzten gesendeten Draft zusammenfasst. Der Lead kann den Entwurf
     * anschließend frei editieren.
     */
    public function buildDraft(Round $round, NotificationKind $kind, ?User $preparedBy = null): NotificationDraft
    {
        return NotificationDraft::create([
            'round_id' => $round->id,
            'prepared_by_user_id' => $preparedBy?->id,
            'kind' => $kind,
            ...$this->compose($round, $kind, $preparedBy),
            'generated_at' => now(),
        ]);
    }

    /**
     * Subject and text of a notification — without saving a draft, e.g. to
     * show it right in the dialog of a phase change. Besides the news it
     * says what to do now, what to keep in mind and what comes next; what
     * concerns only one person, e.g. their amount, each mail adds below
     * (PersonalSummary). A reminder reaches just the few it concerns, so it
     * speaks to them directly and leaves the schedule and history out.
     *
     * @return array{subject: string, body: string}
     */
    public function compose(Round $round, NotificationKind $kind, ?User $preparedBy = null): array
    {
        $reminder = $kind->isReminder();

        $lines = [
            $reminder ? 'Hallo,' : 'Hallo zusammen,',
            '',
            $kind->intro($round),
            '',
            ...match ($kind) {
                NotificationKind::ShoppingOpen => $this->shoppingOpen($round),
                NotificationKind::NegotiationStarted => $this->negotiationStarted(),
                NotificationKind::ProposalReady => $this->proposalReady($round),
                NotificationKind::PaymentDue => $this->paymentDue($round, $preparedBy),
                NotificationKind::OrderPlaced => $this->orderPlaced($round),
                NotificationKind::PickupReady => $this->pickupReady($round),
                NotificationKind::RoundCompleted => $this->roundCompleted(),
                NotificationKind::RoundCancelled => $this->roundCancelled(),
                NotificationKind::VoteReminder => $this->voteReminder(),
                NotificationKind::PaymentReminder => $this->paymentReminder($round, $preparedBy),
                NotificationKind::OrderingStarted, NotificationKind::Custom => [],
            },
            ...($reminder ? [] : [...$this->schedule($round, $kind), ...$this->recentActivities($round)]),
            $reminder ? 'Fragen? Antworte einfach auf diese Mail.' : 'Fragen? Antwortet einfach auf diese Mail.',
            '',
            // Two trailing spaces: a line break in the mail.
            'Liebe Grüße  ',
            $preparedBy === null ? 'Euer Foodpecker' : ($preparedBy->first_name ?: $preparedBy->fullName()),
        ];

        return [
            'subject' => $kind->subject($round),
            'body' => implode("\n", $lines),
        ];
    }

    /**
     * Puts the reason for a phase change — e.g. why the round was cancelled —
     * into the text right after the intro, or updates it there.
     */
    public function withReason(string $body, ?string $reason): string
    {
        $paragraphs = array_values(array_filter(
            explode("\n\n", str_replace("\r\n", "\n", $body)),
            fn (string $paragraph): bool => ! str_starts_with($paragraph, self::REASON_LABEL),
        ));
        $reason = trim((string) preg_replace('/\s+/', ' ', (string) $reason));

        if ($reason !== '') {
            array_splice($paragraphs, min(2, count($paragraphs)), 0, [self::REASON_LABEL.' '.$reason]);
        }

        return implode("\n\n", $paragraphs);
    }

    /**
     * How shopping works and what everybody agrees to by ordering.
     *
     * @return array<int, string>
     */
    private function shoppingOpen(Round $round): array
    {
        $lines = [];

        if (filled($round->description)) {
            array_push($lines, trim($round->description), '');
        }

        // Composed in the dialog that starts the round, before it takes the carts over.
        if ($round->phase === RoundPhase::Draft && $this->nextRound->preview($round)['items'] > 0) {
            array_push($lines, 'Was ihr schon im Warenkorb hattet, liegt dann in dieser Runde — schaut bitte kurz drüber, ob Mengen und Auswahl noch passen. In „Mein Warenkorb“ bestätigt ihr das mit „Passt alles“.', '');
        }

        $fees = array_filter([
            (float) $round->lead_fee_percent > 0 ? $this->percent($round->lead_fee_percent).' Aufwandsentschädigung für den Lead' : null,
            (float) $round->platform_fee_percent > 0 ? $this->percent($round->platform_fee_percent).' Beitrag an den Foodpecker-Verein' : null,
        ]);

        return [
            ...$lines,
            ...$this->section('So geht’s:', [
                'Legt, was ihr braucht, in „Mein Warenkorb“ — als genaue Menge oder als Spanne („zwischen 1 und 3 kg“). Spannen helfen am meisten, dass die Gebinde aufgehen.',
                'Große Gebinde teilen wir uns. Wo in einem Gebinde noch Platz ist, zeigt euch das Sortiment — füllt angefangene Gebinde am besten auf, bevor ein neues dazukommt.',
                ...($round->quantityTolerance() > 0 ? [sprintf(
                    'Genaue Mengen können um bis zu %s wandern, wenn die Gebinde sonst nicht aufgehen. Braucht ihr genau eure Menge, wählt „Genau diese Menge“.',
                    $this->percent($round->quantity_tolerance_percent),
                )] : []),
                'Geht eure Menge in ganzen Gebinden auf — etwa ein ganzer Sack —, bekommt ihr sie auf Wunsch „ganz und ungeöffnet“ und zahlt genau deren Preis.',
                'Die Preise beim Eintippen sind Schätzungen'.($fees !== [] ? ', inklusive '.implode(' und ', $fees) : '').'. Die Lieferanten bestätigen die Preise erst noch, der Versand kommt dazu.',
            ]),
            ...$this->section('Bitte beachtet:', [
                'Bestellt nur, was ihr auch abnehmt und bezahlt: Was von einem geöffneten Gebinde übrig bleibt, zahlen alle anteilig mit, die daraus etwas bekommen.',
                'Nach dem Einkauf geht es per E-Mail weiter — bitte lest eure Mails bis zur Abholung und stimmt rechtzeitig ab. Bestellt wird erst, wenn alle Beteiligten zugestimmt haben.',
                ...($round->max_participants ? [sprintf('Die Runde hat Platz für %d Leute — wer zuerst etwas in den Warenkorb legt, ist dabei.', $round->max_participants)] : []),
            ]),
        ];
    }

    /**
     * @return array<int, string>
     */
    private function negotiationStarted(): array
    {
        return $this->section('Ihr könnt helfen:', [
            'Im Bestellvorschlag der Runde seht ihr, wo ein Gebinde noch nicht voll ist. Nehmt den Rest dazu — oder gebt etwas ab, wenn dafür ein Gebinde wegfallen kann. Foodpecker lässt nur Änderungen zu, mit denen es besser aufgeht.',
            'Was übrig bleibt, zahlen sonst alle anteilig mit, die aus dem geöffneten Gebinde etwas bekommen.',
            'Was ihr jetzt noch in „Mein Warenkorb“ legt, kommt in die nächste Runde.',
        ]);
    }

    /**
     * What the suppliers changed, how voting works and why everybody's vote counts.
     *
     * @return array<int, string>
     */
    private function proposalReady(Round $round): array
    {
        $changes = $this->priceChanges($round);

        return [
            ...($changes !== [] ? ['**Was die Lieferanten geändert haben:**', '', ...$changes, ''] : []),
            ...$this->section('So stimmt ihr ab:', [
                'In der Runde zeigt jede Spalte, was eine Person bekommt und zahlt.',
                'Gebt bei jedem Produkt, das ihr bestellt habt, einen Daumen hoch oder runter — passt euch alles, geht das mit „Allem zustimmen“ auf einmal.',
                'Ein Daumen runter braucht eine Begründung: Schreibt dazu, was für euch passen würde, oder macht einen Gegenvorschlag.',
            ]),
            ...$this->section('Bitte beachtet:', [
                'Bestellt wird nur, was alle Beteiligten angenommen haben. Stimmt deshalb bitte auch ab, wenn ihr einverstanden seid — sonst wartet die ganze Gruppe.',
                'Eure Stimme gilt auch für spätere Versionen, solange ihr dieselbe Menge bekommt und sie höchstens 2 % mehr kostet.',
                'Damit niemand die Bestellung aufhält, kann ich als letzten Ausweg aus der Runde nehmen, wer nicht abstimmt — lieber klären wir aber vorher, was nicht passt.',
            ]),
        ];
    }

    /**
     * Where the money goes — the amount differs per person, each mail names
     * the recipient's own below the text.
     *
     * @return array<int, string>
     */
    private function paymentDue(Round $round, ?User $preparedBy): array
    {
        return [
            'Euren Betrag findet ihr unten in dieser Mail und in der Runde bei „Zahlung“.',
            '',
            ...$this->paymentDetails($round, $preparedBy, reminder: false),
            ...$this->section('Gut zu wissen:', [
                'Bestellt wird schon, bevor alle bezahlt haben. Zahlt trotzdem bitte bis zur Frist — spätestens aber bei der Abholung.',
                'Kommt etwas nicht an, zahlt ihr weniger oder bekommt das Geld zurück — das rechnet Foodpecker aus.',
                'Wer mag, rundet in der Runde mit „Aufrunden & spenden“ auf — das geht als Spende an den Foodpecker-Verein.',
            ]),
        ];
    }

    /**
     * @return array<int, string>
     */
    private function paymentReminder(Round $round, ?User $preparedBy): array
    {
        return [
            ...$this->paymentDetails($round, $preparedBy, reminder: true),
            'Schon bezahlt? Dann ist deine Zahlung wohl noch unterwegs — ignorier diese Mail einfach.',
            '',
        ];
    }

    /**
     * The lead's bank account and PayPal — or that the way to pay is still
     * to be agreed.
     *
     * @return array<int, string>
     */
    private function paymentDetails(Round $round, ?User $preparedBy, bool $reminder): array
    {
        $lead = $round->lead;

        if (! $lead?->hasBankDetails() && ! $lead?->hasPayPal()) {
            $payee = $preparedBy !== null && $round->isLead($preparedBy) ? 'mich' : ($lead?->first_name ?? 'den Lead');

            return [
                $reminder
                    ? 'Wie du deinen Anteil an '.$payee.' zahlst — Überweisung, PayPal oder bar —, sprechen wir am besten kurz ab.'
                    : 'Wie ihr euren Anteil an '.$payee.' zahlt — Überweisung, PayPal oder bar —, sprechen wir kurz ab.',
                '',
            ];
        }

        $lines = [];

        if ($lead->hasBankDetails()) {
            $lines = [
                '**Überweisung an:**',
                '',
                '- Empfänger: '.$lead->bankAccountHolderName(),
                '- IBAN: '.$lead->formattedIban(),
                ...($lead->bic ? ['- BIC: '.$lead->bic] : []),
                '- Verwendungszweck: '.$round->title.' – '.($reminder ? 'dein' : 'euer').' Name',
                '',
            ];
        }

        if ($lead->hasPayPal()) {
            $payPal = 'paypal.me/'.$lead->paypal_me;
            array_push($lines, ($lead->hasBankDetails() ? 'Oder per PayPal' : 'Per PayPal').': ['.$payPal.'](https://'.$payPal.')', '');
        }

        return $lines;
    }

    /**
     * @return array<int, string>
     */
    private function orderPlaced(Round $round): array
    {
        return [
            $this->upcomingPickupDates($round)->isNotEmpty()
                ? 'Sobald alles da ist, geht es mit der Abholung weiter. Euren Abholtermin könnt ihr schon jetzt in der Runde bei „Abholung“ wählen — dann weiß ich, wann ihr kommt.'
                : 'Sobald alles da ist, melde ich mich mit den Abholterminen.',
            '',
        ];
    }

    /**
     * Where and when, and what to check when picking up.
     *
     * @return array<int, string>
     */
    private function pickupReady(Round $round): array
    {
        $lines = [];
        $dates = $this->upcomingPickupDates($round);

        if (filled($round->pickup_location)) {
            array_push($lines, '**Wo:** '.$this->oneLine($round->pickup_location), '');
        }

        if ($dates->isNotEmpty()) {
            $lines = [
                ...$lines,
                '**Wann:**',
                '',
                ...$dates->map(fn (PickupDate $date): string => '- '.$date->label()
                    .(filled($date->location) && trim($date->location) !== trim((string) $round->pickup_location) ? ' · '.$this->oneLine($date->location) : '')
                    .(filled($date->notes) ? ' ('.$this->oneLine($date->notes).')' : ''))->all(),
                '',
            ];
        }

        $weighed = (bool) $round->chosenProposal?->items()->where('portion_size', '>', 0)->exists();

        return [
            ...$lines,
            ...$this->section('So geht’s:', [
                'Wählt in der Runde bei „Abholung“ euren Termin, damit ich weiß, wann ihr kommt. Passt keiner, schreibt mir einfach.',
                'Bringt genug Taschen oder Kisten mit'.($weighed ? ' — und für abgewogene Ware gern eigene Behälter' : '').'.',
                'Prüft beim Abholen gleich, ob alles da ist und passt. Fehlt etwas oder ist etwas kaputt, sagt direkt Bescheid — dann wird es eingetragen, und ihr zahlt weniger oder bekommt Geld zurück.',
                'Hakt nach dem Abholen in der Runde „Abgeholt“ ab.',
            ]),
        ];
    }

    /**
     * @return array<int, string>
     */
    private function roundCompleted(): array
    {
        return $this->section(null, [
            'Eure Bestellung mit Mengen und Preisen findet ihr jederzeit unter „Meine Bestellungen“.',
            'Ist euch etwas aufgefallen — Qualität, Lieferung, Ablauf? Schreibt eine Notiz an die Runde, dann weiß die Gruppe es beim nächsten Mal.',
            'Braucht ihr bald wieder etwas? Legt es in „Mein Warenkorb“ — es wartet dort auf die nächste Runde.',
        ]);
    }

    /**
     * @return array<int, string>
     */
    private function roundCancelled(): array
    {
        return [
            'Was ihr in dieser Runde im Warenkorb hattet, liegt wieder in „Mein Warenkorb“ — bei der nächsten Runde ist es automatisch dabei.',
            '',
        ];
    }

    /**
     * @return array<int, string>
     */
    private function voteReminder(): array
    {
        return $this->section('So stimmst du ab:', [
            'Öffne die Runde: Bei jedem Produkt, das du bestellt hast, gibst du einen Daumen hoch oder runter. Passt dir alles, geht das mit „Allem zustimmen“ auf einmal.',
            'Passt dir etwas nicht, schreib beim Daumen runter kurz dazu, was für dich passen würde.',
        ]);
    }

    /**
     * The dates still ahead, from the step the notification is about.
     *
     * @return array<int, string>
     */
    private function schedule(Round $round, NotificationKind $kind): array
    {
        $from = $kind->phase() ?? ($round->phase === RoundPhase::Draft ? RoundPhase::Shopping : $round->phase);

        if (in_array($from, [RoundPhase::Pickup, RoundPhase::Completed, RoundPhase::Cancelled], true)) {
            return [];
        }

        $steps = [
            'Warenkörbe füllen' => RoundPhase::Shopping,
            'Preise anfragen, Gebinde auffüllen' => RoundPhase::Negotiating,
            'Abstimmen' => RoundPhase::Finalizing,
            'Bezahlen' => RoundPhase::Payment,
            'Lieferung' => RoundPhase::Delivery,
        ];
        $lines = [];

        foreach ($steps as $label => $phase) {
            if ($phase->order() >= $from->order() && ($date = $round->dateFor($phase)) !== null) {
                $lines[] = '- '.$label.': '.$date[0].' '.$date[1]->translatedFormat('D d.m.');
            }
        }

        if (($dates = $this->upcomingPickupDates($round))->isNotEmpty()) {
            $lines[] = '- Abholung: '.$dates->map(fn (PickupDate $date): string => $date->label())->implode(', ');
        }

        if (filled($round->pickup_location)) {
            $lines[] = '- Abholort: '.$this->oneLine($round->pickup_location);
        }

        if ($lines === []) {
            return [];
        }

        return [$from === RoundPhase::Shopping ? '**Der Zeitplan:**' : '**Wie es weitergeht:**', '', ...$lines, ''];
    }

    /**
     * What happened since the last sent notification, newest last — without
     * bookkeeping, and only the latest entries of a busy round.
     *
     * @return array<int, string>
     */
    private function recentActivities(Round $round): array
    {
        $lastSent = $round->notificationDrafts()->whereNotNull('sent_at')->reorder()->latest('sent_at')->first();

        $query = $round->activities()
            ->where('created_at', '>=', $lastSent?->sent_at ?? $round->created_at)
            ->whereNotIn('action', self::QUIET_ACTIVITIES);

        $total = (clone $query)->count();

        if ($total === 0) {
            return [];
        }

        $entries = [];

        foreach ($query->with('user')->limit(100)->get()->reverse() as $activity) {
            /** @var Activity $activity */
            $supplier = isset(self::SUPPLIER_STEPS[$activity->action]) ? ($activity->properties['supplier'] ?? null) : null;
            $key = $supplier !== null ? $activity->created_at->format('Y-m-d').'|'.$activity->user_id.'|'.$activity->action : null;
            $last = array_key_last($entries);

            if ($key !== null && $last !== null && $entries[$last]['key'] === $key) {
                $entries[$last]['suppliers'][] = $supplier;

                continue;
            }

            $entries[] = ['key' => $key, 'activity' => $activity, 'suppliers' => $supplier !== null ? [$supplier] : []];
        }

        $shown = array_slice($entries, -self::MAX_ACTIVITIES);
        $lines = ['**Was sich seit der letzten Nachricht getan hat:**', ''];

        foreach ($shown as ['activity' => $activity, 'suppliers' => $suppliers]) {
            $lines[] = '- '.$activity->created_at->format('d.m.').' — '.(count($suppliers) > 1
                ? $activity->actor().': '.sprintf(self::SUPPLIER_STEPS[$activity->action], $this->quotedList($suppliers))
                : $activity->describe());
        }

        $earlier = $total - array_sum(array_map(fn (array $entry): int => max(1, count($entry['suppliers'])), $shown));

        if ($earlier > 0) {
            $lines[] = '- … und '.($earlier === 1 ? 'ein früherer Eintrag' : $earlier.' frühere Einträge').' im Verlauf der Runde';
        }

        $lines[] = '';

        return $lines;
    }

    /**
     * Sizes that can't be delivered of what somebody wants, the biggest
     * confirmed price changes of the packages the round orders, shipping
     * and credits per supplier.
     *
     * @return array<int, string>
     */
    private function priceChanges(Round $round): array
    {
        $ordered = $this->orderedTierIds($round);
        $wanted = $round->activeCartItems()->pluck('product_id')->unique();

        // Archived products still belong to the round.
        $prices = $round->packagePrices()
            ->with(['priceTier.product' => fn ($query) => $query->withTrashed()])
            ->get();

        $lines = $prices
            ->filter(fn (RoundPackagePrice $price): bool => ! $price->is_available && $wanted->contains($price->priceTier->product_id))
            ->groupBy(fn (RoundPackagePrice $price): int => $price->priceTier->product_id)
            ->map(fn (Collection $unavailable): string => sprintf(
                '- %s – %s: nicht lieferbar',
                $unavailable->first()->priceTier->product?->name,
                $unavailable->map(fn (RoundPackagePrice $price): string => $price->priceTier->label)->implode(', '),
            ))
            ->values()
            ->all();

        $changes = $prices
            ->filter(fn (RoundPackagePrice $price): bool => $price->is_available
                && $price->price_cents !== null
                && $price->price_cents !== $this->listPrice($price)
                && ($ordered === null || $ordered->contains($price->price_tier_id)))
            ->sortByDesc(fn (RoundPackagePrice $price): float => abs($this->change($price)))
            ->values();

        foreach ($changes->take(self::MAX_PRICE_CHANGES) as $price) {
            $change = $this->change($price);
            $lines[] = sprintf(
                '- %s – %s: %s → %s (%s)',
                $price->priceTier->product?->name,
                $price->priceTier->label,
                Money::format($this->listPrice($price)),
                Money::format((int) $price->price_cents),
                $this->percent(abs($change) < 1 ? $change : round($change), signed: true),
            );
        }

        if (($smaller = $changes->count() - self::MAX_PRICE_CHANGES) > 0) {
            $lines[] = '- … und '.($smaller === 1 ? 'eine kleinere Preisänderung' : $smaller.' kleinere Preisänderungen').' — alle Preise stehen im Vorschlag';
        }

        foreach ($round->roundSuppliers()->with('supplier')->where('shipping_cents', '>', 0)->get() as $record) {
            $lines[] = '- Versand '.$record->supplier?->name.': '.Money::format((int) $record->shipping_cents);
        }

        foreach ($round->roundSuppliers()->with('supplier')->where('credit_cents', '>', 0)->get() as $record) {
            $lines[] = '- Gutschrift '.$record->supplier?->name.': −'.Money::format((int) $record->credit_cents).($record->credit_note ? ' ('.$record->credit_note.')' : '');
        }

        return $lines;
    }

    private function listPrice(RoundPackagePrice $price): int
    {
        return (int) ($price->list_price_cents ?? $price->priceTier->price_cents);
    }

    /**
     * The confirmed price against the list price in percent, e.g. -4.2.
     */
    private function change(RoundPackagePrice $price): float
    {
        $listPrice = $this->listPrice($price);

        return $listPrice > 0 ? round(((int) $price->price_cents - $listPrice) / $listPrice * 100, 1) : 0.0;
    }

    /**
     * Package sizes the round's proposals order — null while there is none,
     * then every confirmed price counts.
     *
     * @return Collection<int, int>|null
     */
    private function orderedTierIds(Round $round): ?Collection
    {
        $tierIds = ProposalItemPackage::query()
            ->where('count', '>', 0)
            ->whereNotNull('price_tier_id')
            ->whereHas('proposalItem.proposal', fn ($query) => $query
                ->where('round_id', $round->id)
                ->where('status', '!=', ProposalStatus::Withdrawn))
            ->pluck('price_tier_id')
            ->unique();

        return $tierIds->isEmpty() ? null : $tierIds;
    }

    /**
     * @return Collection<int, PickupDate>
     */
    private function upcomingPickupDates(Round $round): Collection
    {
        return $round->pickupDates->filter(fn (PickupDate $date): bool => ($date->ends_at ?? $date->scheduled_at)->isFuture())->values();
    }

    /**
     * A bold heading over a list — nothing without items.
     *
     * @param  array<int, string>  $items
     * @return array<int, string>
     */
    private function section(?string $heading, array $items): array
    {
        if ($items === []) {
            return [];
        }

        return [
            ...($heading !== null ? ['**'.$heading.'**', ''] : []),
            ...array_map(fn (string $item): string => '- '.$item, $items),
            '',
        ];
    }

    /**
     * E.g. "„A“, „B“ und „C“".
     *
     * @param  array<int, string>  $names
     */
    private function quotedList(array $names): string
    {
        return collect($names)->map(fn (string $name): string => '„'.$name.'“')->join(', ', ' und ');
    }

    /**
     * E.g. "2,5 %" for 2.50, or "+12 %" for a change — the sign never
     * wraps to the next line.
     */
    private function percent(float|int|string $value, bool $signed = false): string
    {
        $value = (float) $value;
        $sign = $value < 0 ? '−' : ($signed ? '+' : '');

        return $sign.rtrim(rtrim(number_format(abs($value), 2, ',', '.'), '0'), ',')."\u{00A0}%";
    }

    /**
     * An address typed on several lines, in one line.
     */
    private function oneLine(string $text): string
    {
        return (string) preg_replace('/\s*\R\s*/', ', ', trim($text));
    }
}
