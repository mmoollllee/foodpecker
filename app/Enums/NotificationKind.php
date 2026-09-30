<?php

namespace App\Enums;

use App\Models\Round;
use Carbon\CarbonInterface;
use Filament\Support\Contracts\HasLabel;

/**
 * Occasion of a manually sent round notification. Determines the generated
 * subject and intro text of a draft. Reminders go only to the people they
 * concern and speak to each of them directly.
 */
enum NotificationKind: string implements HasLabel
{
    case ShoppingOpen = 'shopping_open';
    case NegotiationStarted = 'negotiation_started';
    case ProposalReady = 'proposal_ready';
    case PaymentDue = 'payment_due';
    /** The lead orders — once meant "all payments are in", hence the stored value. */
    case OrderingStarted = 'payments_complete';
    case OrderPlaced = 'order_placed';
    case PickupReady = 'pickup_dates';
    case RoundCompleted = 'round_completed';
    case RoundCancelled = 'round_cancelled';
    case VoteReminder = 'vote_reminder';
    case PaymentReminder = 'payment_reminder';
    case Custom = 'custom';

    public function getLabel(): string
    {
        return match ($this) {
            self::ShoppingOpen => '🛒 Einkaufsphase eröffnet',
            self::NegotiationStarted => '📞 Anpassung läuft',
            self::ProposalReady => '🤝 Vorschlag zur Abstimmung',
            self::PaymentDue => '💶 Zahlung fällig',
            self::OrderingStarted => '📦 Wir bestellen jetzt',
            self::OrderPlaced => '🚚 Bestellung ist raus',
            self::PickupReady => '📅 Ware ist da – Abholung',
            self::RoundCompleted => '🎉 Runde abgeschlossen',
            self::RoundCancelled => '🛑 Runde abgebrochen',
            self::VoteReminder => '⏰ Erinnerung: Abstimmung',
            self::PaymentReminder => '⏰ Erinnerung: Zahlung',
            self::Custom => '✍️ Freier Text',
        };
    }

    /**
     * Goes only to those who still have to vote or pay.
     */
    public function isReminder(): bool
    {
        return in_array($this, [self::VoteReminder, self::PaymentReminder], true);
    }

    /**
     * The kind that fits the phase a round has just entered.
     */
    public static function forPhase(RoundPhase $phase): self
    {
        return match ($phase) {
            RoundPhase::Shopping => self::ShoppingOpen,
            RoundPhase::Negotiating => self::NegotiationStarted,
            RoundPhase::Finalizing => self::ProposalReady,
            RoundPhase::Payment => self::PaymentDue,
            RoundPhase::Ordering => self::OrderingStarted,
            RoundPhase::Delivery => self::OrderPlaced,
            RoundPhase::Pickup => self::PickupReady,
            RoundPhase::Completed => self::RoundCompleted,
            RoundPhase::Cancelled => self::RoundCancelled,
            RoundPhase::Draft => self::Custom,
        };
    }

    /**
     * The phase the notification is about; a free text is about none.
     */
    public function phase(): ?RoundPhase
    {
        return match ($this) {
            self::ShoppingOpen => RoundPhase::Shopping,
            self::NegotiationStarted => RoundPhase::Negotiating,
            self::ProposalReady => RoundPhase::Finalizing,
            self::PaymentDue => RoundPhase::Payment,
            self::OrderingStarted => RoundPhase::Ordering,
            self::OrderPlaced => RoundPhase::Delivery,
            self::PickupReady => RoundPhase::Pickup,
            self::RoundCompleted => RoundPhase::Completed,
            self::RoundCancelled => RoundPhase::Cancelled,
            self::VoteReminder => RoundPhase::Finalizing,
            self::PaymentReminder => RoundPhase::Payment,
            self::Custom => null,
        };
    }

    /**
     * Says what to do by when, e.g. "🤝 Bitte abstimmen bis Sa. 20.06. — Herbst-Bestellung".
     */
    public function subject(Round $round): string
    {
        $prefix = match ($this) {
            self::ShoppingOpen => $round->shopping_deadline
                ? '🛒 Warenkorb füllen bis '.$round->shopping_deadline->translatedFormat('D d.m.')
                : '🛒 Einkaufsphase eröffnet',
            self::NegotiationStarted => '📞 Einkauf beendet, die Preise werden angefragt',
            self::ProposalReady => $round->finalization_deadline
                ? '🤝 Bitte abstimmen bis '.$round->finalization_deadline->translatedFormat('D d.m.')
                : '🤝 Bestellvorschlag bereit zur Abstimmung',
            self::PaymentDue => $round->payment_deadline
                ? '💶 Bitte bezahlen bis '.$round->payment_deadline->translatedFormat('D d.m.')
                : '💶 Zahlung fällig',
            self::OrderingStarted => '📦 Wir bestellen jetzt',
            self::OrderPlaced => $round->expected_delivery
                ? '🚚 Bestellung ist raus, Lieferung ca. '.$round->expected_delivery->translatedFormat('D d.m.')
                : '🚚 Bestellung ist raus',
            self::PickupReady => '📅 Die Ware ist da, bitte abholen',
            self::RoundCompleted => '🎉 Runde abgeschlossen',
            self::RoundCancelled => '🛑 Runde abgebrochen',
            self::VoteReminder => '⏰ Deine Stimme fehlt noch',
            self::PaymentReminder => '⏰ Dein Anteil ist noch offen',
            self::Custom => 'Neues zur Bestellrunde',
        };

        return $prefix.' — '.$round->title;
    }

    public function intro(Round $round): string
    {
        return match ($this) {
            self::ShoppingOpen => 'die Bestellrunde **'.$round->title.'** ist eröffnet'
                .($round->shopping_deadline
                    ? ': Bis **'.$round->shopping_deadline->translatedFormat('l, d.m.').'** könnt ihr eure Warenkörbe füllen.'
                    : ' — ihr könnt ab sofort eure Warenkörbe füllen.'),
            self::NegotiationStarted => 'der Einkauf ist beendet — danke für eure Bestellungen! Ich frage jetzt bei den Lieferanten die aktuellen Preise und Versandkosten an und schaue, dass die Gebinde aufgehen. '
                .($round->negotiation_deadline
                    ? 'Bis **'.$round->negotiation_deadline->translatedFormat('l, d.m.').'** kommt dann der Bestellvorschlag zur Abstimmung.'
                    : 'Danach kommt der Bestellvorschlag zur Abstimmung.'),
            self::ProposalReady => 'der Bestellvorschlag steht — mit den Preisen, die die Lieferanten bestätigt haben, und dem Versand. '
                .($round->finalization_deadline
                    ? 'Bitte stimmt bis **'.$round->finalization_deadline->translatedFormat('l, d.m.').'** ab.'
                    : 'Bitte stimmt zeitnah ab.'),
            self::PaymentDue => 'die Bestellung steht — danke fürs Abstimmen! '
                .($round->payment_deadline
                    ? 'Bitte bezahlt bis **'.$round->payment_deadline->translatedFormat('l, d.m.').'** euren Anteil.'
                    : 'Bitte bezahlt euren Anteil möglichst bald.'),
            self::OrderingStarted => 'ich gebe die Bestellung jetzt bei den Lieferanten auf. Sobald alles bestellt ist, melde ich mich mit dem Liefertermin.',
            self::OrderPlaced => 'die Bestellung ist raus! '
                .($round->expected_delivery
                    ? 'Die Lieferung kommt voraussichtlich am **'.$round->expected_delivery->translatedFormat('l, d.m.').'** an.'
                    : 'Den Liefertermin gebe ich durch, sobald er feststeht.'),
            self::PickupReady => 'die Ware ist da! 🎉 Hier ist alles, was ihr zur Abholung wissen müsst.',
            self::RoundCompleted => 'die Runde **'.$round->title.'** ist abgeschlossen — danke fürs Mitmachen! 🎉',
            self::RoundCancelled => 'die Runde **'.$round->title.'** ist leider abgebrochen — es wird nichts bestellt.',
            self::VoteReminder => 'für die Bestellrunde **'.$round->title.'** fehlt noch deine Stimme — '
                .(self::isAhead($round->finalization_deadline)
                    ? 'abgestimmt wird bis **'.$round->finalization_deadline->translatedFormat('l, d.m.').'** Ohne deine Stimme kann die Gruppe nicht bestellen.'
                    : 'bitte stimm so bald wie möglich ab. Ohne deine Stimme kann die Gruppe nicht bestellen.'),
            self::PaymentReminder => 'für die Bestellrunde **'.$round->title.'** ist dein Anteil noch offen — '
                .(self::isAhead($round->payment_deadline)
                    ? 'bitte bezahl ihn bis **'.$round->payment_deadline->translatedFormat('l, d.m.').'** Deinen Betrag findest du unten in dieser Mail.'
                    : 'bitte bezahl ihn so bald wie möglich. Deinen Betrag findest du unten in dieser Mail.'),
            self::Custom => 'kurzes Update zur Bestellrunde **'.$round->title.'**.',
        };
    }

    /**
     * A deadline that is today or still to come.
     */
    private static function isAhead(?CarbonInterface $date): bool
    {
        return $date !== null && $date->greaterThanOrEqualTo(today());
    }
}
