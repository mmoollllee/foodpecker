<?php

use App\Enums\NotificationKind;
use App\Enums\RoundPhase;
use App\Models\CartItem;
use App\Models\PriceTier;
use App\Models\Round;
use App\Models\User;
use App\Services\Notifications\DraftBuilder;
use App\Services\Proposals\ProposalBuilder;
use App\Services\Rounds\SupplierFeedback;
use Illuminate\Support\Carbon;

function draftBody(Round $round, NotificationKind $kind, ?User $preparedBy = null): string
{
    return app(DraftBuilder::class)->compose($round->fresh(), $kind, $preparedBy ?? $round->lead)['body'];
}

it('sums up what the suppliers changed when the proposal goes up for a vote', function () {
    ['group' => $group, 'round' => $round, 'lead' => $lead, 'members' => [$anna]] = roundScenario(1, RoundPhase::Negotiating);
    $rice = productWithTier($group, packageAmount: 25, priceCents: 5500);
    $rice->update(['name' => 'Bio Reis']);
    $rice->supplier->update(['name' => 'Mühle']);
    CartItem::factory()->for($round)->exact(25)->create(['user_id' => $anna->id, 'product_id' => $rice->id]);

    app(SupplierFeedback::class)->record($round, $rice->supplier, [
        'shipping_cents' => 1200,
        'prices' => [$rice->priceTiers->first()->id => 5280],
    ], $lead);

    expect(draftBody($round, NotificationKind::ProposalReady))
        ->toContain("- Bio Reis – 25 kg: 55,00 € → 52,80 € (−4\u{a0}%)")
        ->toContain('- Versand Mühle: 12,00 €');
});

it('names only the prices of the packages the proposal orders', function () {
    ['group' => $group, 'round' => $round, 'lead' => $lead, 'members' => [$anna]] = roundScenario(1, RoundPhase::Negotiating);
    $rice = productWithTier($group, packageAmount: 25, priceCents: 5500, portion: null);
    $rice->update(['name' => 'Bio Reis']);
    $sack = $rice->priceTiers->first();
    $bag = PriceTier::factory()->for($rice)->package(5, 1300)->create(['sort_order' => 2]);
    $pack = PriceTier::factory()->for($rice)->package(1, 300)->create(['sort_order' => 3]);
    CartItem::factory()->for($round)->exact(25)->create(['user_id' => $anna->id, 'product_id' => $rice->id]);

    app(SupplierFeedback::class)->record($round, $rice->supplier, [
        'shipping_cents' => 0,
        'prices' => [$sack->id => 5280, $bag->id => 1400],
        'unavailable' => [$pack->id => true],
    ], $lead);
    app(ProposalBuilder::class)->createFromCarts($round, $lead, ['title' => 'Vorschlag']);

    expect(draftBody($round, NotificationKind::ProposalReady))
        ->toContain("- Bio Reis – 25 kg: 55,00 € → 52,80 € (−4\u{a0}%)")
        ->toContain('- Bio Reis – 1 kg: nicht lieferbar')
        ->not->toContain('13,00 €')
        ->not->toContain('- Versand');
});

it('lists the biggest price changes first and only counts the rest', function () {
    ['group' => $group, 'round' => $round, 'lead' => $lead, 'members' => [$anna]] = roundScenario(1, RoundPhase::Negotiating);
    $honey = productWithTier($group, packageAmount: 1, priceCents: 1000, portion: null);
    $honey->update(['name' => 'Honig']);
    $tiers = collect([$honey->priceTiers->first()])
        ->merge(collect(range(2, 12))->map(fn (int $amount): PriceTier => PriceTier::factory()->for($honey)->package($amount, 1000 * $amount)->create()));
    CartItem::factory()->for($round)->exact(1)->create(['user_id' => $anna->id, 'product_id' => $honey->id]);

    // Every size costs 1 % more than listed, the 12 kg bucket 30 % more.
    app(SupplierFeedback::class)->record($round, $honey->supplier, [
        'prices' => $tiers->mapWithKeys(fn (PriceTier $tier): array => [$tier->id => (int) round($tier->price_cents * ((float) $tier->package_amount === 12.0 ? 1.3 : 1.01))])->all(),
    ], $lead);

    expect(draftBody($round, NotificationKind::ProposalReady))
        ->toContain("**Was die Lieferanten geändert haben:**\n\n- Honig – 12 kg: 120,00 € → 156,00 € (+30\u{a0}%)\n")
        ->toContain('- … und 2 kleinere Preisänderungen — alle Preise stehen im Vorschlag');
});

it('names archived products among what the suppliers changed', function () {
    ['group' => $group, 'round' => $round, 'lead' => $lead, 'members' => [$anna]] = roundScenario(1, RoundPhase::Negotiating);
    $rice = productWithTier($group, packageAmount: 25, priceCents: 5500);
    $rice->update(['name' => 'Bio Reis']);
    CartItem::factory()->for($round)->exact(25)->create(['user_id' => $anna->id, 'product_id' => $rice->id]);
    app(SupplierFeedback::class)->record($round, $rice->supplier, ['prices' => [$rice->priceTiers->first()->id => 5280]], $lead);

    $rice->delete();

    expect(draftBody($round, NotificationKind::ProposalReady))
        ->toContain("- Bio Reis – 25 kg: 55,00 € → 52,80 € (−4\u{a0}%)");
});

it('tells everybody where to transfer their share when payment is due', function () {
    ['round' => $round, 'lead' => $lead] = roundScenario(1, RoundPhase::Payment);
    $lead->update(['first_name' => 'Lea', 'iban' => 'DE89370400440532013000', 'bank_account_holder' => 'Lea Lead']);

    expect(draftBody($round, NotificationKind::PaymentDue))
        ->toContain('- Empfänger: Lea Lead')
        ->toContain('- IBAN: DE89 3704 0044 0532 0130 00')
        ->toContain('- Verwendungszweck: '.$round->title.' – euer Name')
        ->not->toContain('PayPal')
        ->toEndWith("Liebe Grüße  \nLea");
});

it('offers PayPal next to the bank transfer', function () {
    ['round' => $round, 'lead' => $lead] = roundScenario(1, RoundPhase::Payment);
    $lead->update(['iban' => 'DE89370400440532013000', 'paypal_me' => 'lealead']);

    expect(draftBody($round, NotificationKind::PaymentDue))
        ->toContain('- IBAN: DE89 3704 0044 0532 0130 00')
        ->toContain('Oder per PayPal: [paypal.me/lealead](https://paypal.me/lealead)');
});

it('leaves how to pay to the group when the lead has no bank details', function () {
    ['round' => $round, 'lead' => $lead, 'members' => [$anna]] = roundScenario(1, RoundPhase::Payment);
    $lead->update(['first_name' => 'Lea']);

    expect(draftBody($round, NotificationKind::PaymentDue))
        ->toContain('Wie ihr euren Anteil an mich zahlt — Überweisung, PayPal oder bar —, sprechen wir kurz ab.')
        ->not->toContain('Überweisung an:')
        ->and(draftBody($round, NotificationKind::PaymentDue, $anna))
        ->toContain('Wie ihr euren Anteil an Lea zahlt');
});

it('explains shopping with the rules of the round', function () {
    ['round' => $round] = roundScenario(1, RoundPhase::Draft);
    $round->update(['quantity_tolerance_percent' => 20, 'max_participants' => 8, 'lead_fee_percent' => 2.5, 'platform_fee_percent' => 1]);

    expect(draftBody($round, NotificationKind::ShoppingOpen))
        ->toContain("Genaue Mengen können um bis zu 20\u{a0}% wandern")
        ->toContain("inklusive 2,5\u{a0}% Aufwandsentschädigung für den Lead und 1\u{a0}% Beitrag an den Foodpecker-Verein")
        ->toContain('Die Runde hat Platz für 8 Leute');

    $round->update(['quantity_tolerance_percent' => 0, 'max_participants' => null, 'lead_fee_percent' => 0]);

    expect(draftBody($round, NotificationKind::ShoppingOpen))
        ->not->toContain('wandern')
        ->not->toContain('Aufwandsentschädigung')
        ->not->toContain('Platz für');
});

it('tells everybody at the start that what they had in their carts is in the round', function () {
    ['group' => $group, 'round' => $round, 'members' => [$anna]] = roundScenario(1, RoundPhase::Draft);
    CartItem::factory()->forNextRound($group)->exact(2)->create(['user_id' => $anna->id, 'product_id' => productWithTier($group)->id]);

    expect(draftBody($round, NotificationKind::ShoppingOpen))
        ->toContain('Was ihr schon im Warenkorb hattet, liegt dann in dieser Runde — schaut bitte kurz drüber, ob Mengen und Auswahl noch passen.');
});

it('shows the dates still ahead of the step the notification is about', function () {
    $this->travelTo(Carbon::parse('2026-09-28 10:00'));
    ['round' => $round] = roundScenario(1, RoundPhase::Draft);
    $round->update([
        'shopping_deadline' => '2026-10-03',
        'negotiation_deadline' => '2026-10-10',
        'finalization_deadline' => '2026-10-17',
        'payment_deadline' => '2026-10-24',
        'expected_delivery' => '2026-11-07',
        'pickup_location' => "Hofladen Maier\nHauptstr. 1",
    ]);
    $round->pickupDates()->create(['scheduled_at' => '2026-09-20 10:00']);
    $round->pickupDates()->create(['scheduled_at' => '2026-11-08 18:00', 'ends_at' => '2026-11-08 20:00']);

    $shopping = app(DraftBuilder::class)->compose($round->fresh(), NotificationKind::ShoppingOpen, $round->lead);

    expect($shopping['subject'])->toBe('🛒 Warenkorb füllen bis Sa. 03.10. — '.$round->title)
        ->and($shopping['body'])->toContain(implode("\n", [
            '**Der Zeitplan:**',
            '',
            '- Warenkörbe füllen: bis Sa. 03.10.',
            '- Preise anfragen, Gebinde auffüllen: bis Sa. 10.10.',
            '- Abstimmen: bis Sa. 17.10.',
            '- Bezahlen: bis Sa. 24.10.',
            '- Lieferung: ca. Sa. 07.11.',
            '- Abholung: So. 08.11.2026 18:00–20:00',
            '- Abholort: Hofladen Maier, Hauptstr. 1',
        ]))
        ->and(draftBody($round, NotificationKind::PaymentDue))
        ->toContain("**Wie es weitergeht:**\n\n- Bezahlen: bis Sa. 24.10.\n- Lieferung: ca. Sa. 07.11.")
        ->not->toContain('Warenkörbe füllen');
});

it('tells everybody where and when to pick up', function () {
    $this->travelTo(Carbon::parse('2026-11-01 10:00'));
    ['round' => $round] = roundScenario(1, RoundPhase::Delivery);
    $round->update(['pickup_location' => "Hofladen Maier\nHauptstr. 1"]);
    $round->pickupDates()->create(['scheduled_at' => '2026-10-30 11:00']);
    $round->pickupDates()->create(['scheduled_at' => '2026-11-08 18:00', 'ends_at' => '2026-11-08 20:00', 'location' => "Hofladen Maier\nHauptstr. 1"]);
    $round->pickupDates()->create(['scheduled_at' => '2026-11-10 11:00', 'ends_at' => '2026-11-10 13:00', 'location' => 'Scheune', 'notes' => 'Hintereingang']);

    expect(draftBody($round, NotificationKind::PickupReady))
        ->toContain('**Wo:** Hofladen Maier, Hauptstr. 1')
        ->toContain("**Wann:**\n\n- So. 08.11.2026 18:00–20:00\n- Di. 10.11.2026 11:00–13:00 · Scheune (Hintereingang)\n")
        ->toContain('Prüft beim Abholen gleich, ob alles da ist und passt.');
});

it('keeps the summary of what happened short', function () {
    ['round' => $round, 'lead' => $lead, 'members' => [$anna]] = roundScenario(1, RoundPhase::Ordering);
    $lead->update(['first_name' => 'Lea']);

    foreach (range(1, 15) as $note) {
        $round->logActivity('note_added', [], $anna);
    }

    $round->logActivity('payment_marked', ['name' => $anna->fullName(), 'status' => 'Bezahlt'], $lead);
    $round->logActivity('supplier_ordered', ['supplier' => 'Mühle'], $lead);
    $round->logActivity('supplier_ordered', ['supplier' => 'Imkerei'], $lead);

    expect(draftBody($round, NotificationKind::OrderPlaced))
        ->toContain('Lea: Bestellt bei „Mühle“ und „Imkerei“')
        ->not->toContain('Zahlung von')
        ->toContain('- … und ein früherer Eintrag im Verlauf der Runde');
});

it('speaks to each person directly in a reminder', function () {
    $this->travelTo(Carbon::parse('2026-10-20 10:00'));
    ['round' => $round, 'lead' => $lead] = roundScenario(1, RoundPhase::Payment);
    $round->update(['finalization_deadline' => '2026-10-17', 'payment_deadline' => '2026-10-24']);
    $lead->update(['first_name' => 'Lea', 'iban' => 'DE89370400440532013000']);
    $round->logActivity('note_added', [], $lead);

    $payment = draftBody($round, NotificationKind::PaymentReminder);

    expect($payment)->toStartWith("Hallo,\n\nfür die Bestellrunde **{$round->title}** ist dein Anteil noch offen — bitte bezahl ihn bis **Samstag, 24.10.** Deinen Betrag findest du unten in dieser Mail.")
        ->toContain('- Verwendungszweck: '.$round->title.' – dein Name')
        ->toContain('Schon bezahlt? Dann ist deine Zahlung wohl noch unterwegs — ignorier diese Mail einfach.')
        ->toContain('Fragen? Antworte einfach auf diese Mail.')
        ->not->toContain('**Wie es weitergeht:**')
        ->not->toContain('**Was sich seit der letzten Nachricht getan hat:**')
        ->and(draftBody($round, NotificationKind::VoteReminder))
        ->toContain('fehlt noch deine Stimme — bitte stimm so bald wie möglich ab.')
        ->toContain('**So stimmst du ab:**');
});

it('puts the reason for cancelling right after the intro', function () {
    ['round' => $round] = roundScenario(1, RoundPhase::Shopping);
    $builder = app(DraftBuilder::class);
    $body = draftBody($round, NotificationKind::RoundCancelled);

    $withReason = $builder->withReason($body, "Zu wenig\nBestellungen");
    $changed = $builder->withReason($withReason, 'Der Lieferant hat zu');

    expect($withReason)->toContain("ist leider abgebrochen — es wird nichts bestellt.\n\n**Grund:** Zu wenig Bestellungen\n\nWas ihr in dieser Runde")
        ->and($changed)->toContain('**Grund:** Der Lieferant hat zu')
        ->not->toContain('Zu wenig')
        ->and($builder->withReason($changed, ' '))->toBe($body);
});
