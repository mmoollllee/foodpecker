<?php

namespace App\Filament\Resources\Rounds\Pages\Concerns;

use App\Enums\PaymentStatus;
use App\Enums\RoundPhase;
use App\Filament\Forms\Components\MoneyInput;
use App\Filament\Forms\UserFields;
use App\Models\Payment;
use App\Models\Pickup;
use App\Models\PickupDate;
use App\Services\Money\Money;
use App\Services\Rounds\DeliveryCorrections;
use App\Services\Rounds\RoundUpDonation;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;

/**
 * Payments (everybody transfers to the lead's account, the lead ticks them
 * off) and pickups (everybody picks a date and may mark their own pickup;
 * the lead may mark anybody's).
 */
trait InteractsWithFulfillment
{
    /**
     * @var array<int, RoundPhase>
     */
    protected static array $paymentPhases = [
        RoundPhase::Payment,
        RoundPhase::Ordering,
        RoundPhase::Delivery,
        RoundPhase::Pickup,
    ];

    /**
     * Ticks off what came in — the whole amount, or only part of it.
     */
    public function markPaymentAction(): Action
    {
        return Action::make('markPayment')
            ->label(fn (array $arguments): string => $this->paymentFromArguments($arguments)?->isPartiallyPaid() ? 'Rest eingegangen' : 'Bezahlt')
            ->icon(Heroicon::OutlinedCheck)
            ->color('success')
            ->size('xs')
            ->visible(fn (array $arguments): bool => $this->paymentFromArguments($arguments)?->status === PaymentStatus::Pending
                && in_array($this->getRound()->phase, static::$paymentPhases, true)
                && $this->canManage())
            ->modalHeading(fn (array $arguments): string => 'Zahlung von '.($this->paymentFromArguments($arguments)?->user?->fullName() ?? '—'))
            ->modalDescription(fn (array $arguments): string => 'Offen sind '.Money::format($this->paymentFromArguments($arguments)?->dueCents() ?? 0).'. Kam weniger, trag ein, was eingegangen ist — der Rest bleibt offen.')
            ->modalWidth('md')
            ->modalSubmitActionLabel('Abhaken')
            ->fillForm(fn (array $arguments): array => ['paid_cents' => $this->paymentFromArguments($arguments)?->dueCents()])
            ->schema([
                MoneyInput::make('paid_cents')
                    ->label('Insgesamt eingegangen')
                    ->required(),
            ])
            ->action(function (array $data, array $arguments): void {
                $payment = $this->paymentFromArguments($arguments);

                if (! $payment) {
                    return;
                }

                $payment->recordTransfer((int) $data['paid_cents']);

                $this->getRound()->logActivity('payment_marked', [
                    'name' => $payment->user?->fullName(),
                    'status' => $payment->status === PaymentStatus::Paid
                        ? PaymentStatus::Paid->getLabel()
                        : 'teilweise bezahlt ('.Money::format($payment->paidCents()).')',
                ]);

                $this->refreshRound();
            });
    }

    /**
     * Takes a payment back that was ticked off by mistake.
     */
    public function reopenPaymentAction(): Action
    {
        return Action::make('reopenPayment')
            ->label('Doch offen')
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->color('gray')
            ->link()
            ->size('xs')
            ->visible(fn (array $arguments): bool => ($payment = $this->paymentFromArguments($arguments)) !== null
                && ($payment->status === PaymentStatus::Paid || $payment->isPartiallyPaid())
                && in_array($this->getRound()->phase, static::$paymentPhases, true)
                && $this->canManage())
            ->action(function (array $arguments): void {
                $payment = $this->paymentFromArguments($arguments);

                if (! $payment) {
                    return;
                }

                $payment->reopen();

                $this->getRound()->logActivity('payment_marked', [
                    'name' => $payment->user?->fullName(),
                    'status' => PaymentStatus::Pending->getLabel(),
                ]);

                $this->refreshRound();
            });
    }

    /**
     * The lead paid a refund for missing goods back — or not yet after all.
     */
    public function markRefundedAction(): Action
    {
        return Action::make('markRefunded')
            ->label(fn (array $arguments): string => $this->paymentFromArguments($arguments)?->refunded_at ? 'Erstattung doch offen' : 'Erstattung ausgezahlt')
            ->icon(fn (array $arguments) => $this->paymentFromArguments($arguments)?->refunded_at ? Heroicon::OutlinedArrowUturnLeft : Heroicon::OutlinedArrowUturnDown)
            ->color('gray')
            ->link()
            ->size('xs')
            ->visible(fn (array $arguments): bool => ($payment = $this->paymentFromArguments($arguments)) !== null
                && $this->canManage()
                && ($payment->refundOwedCents() > 0 || ($payment->refunded_at !== null && (int) $payment->refund_cents > 0)))
            ->action(function (array $arguments): void {
                $payment = $this->paymentFromArguments($arguments);

                if ($payment && $this->attempt(
                    fn () => app(DeliveryCorrections::class)->markRefunded($payment, $this->currentUser(), $payment->refunded_at === null),
                    'Erstattung nicht vermerkt',
                )) {
                    $this->refreshRound();
                }
            });
    }

    public function waivePaymentAction(): Action
    {
        return Action::make('waivePayment')
            ->label('Erlassen')
            ->icon(Heroicon::OutlinedHandRaised)
            ->color('gray')
            ->link()
            ->size('xs')
            ->visible(fn (array $arguments): bool => $this->paymentFromArguments($arguments)?->status === PaymentStatus::Pending
                && in_array($this->getRound()->phase, static::$paymentPhases, true)
                && $this->canManage())
            ->requiresConfirmation()
            ->modalHeading('Zahlung erlassen?')
            ->modalDescription('Z. B. wenn der Betrag verrechnet wurde. Die Zahlung zählt dann als erledigt.')
            ->action(function (array $arguments): void {
                $payment = $this->paymentFromArguments($arguments);

                if (! $payment) {
                    return;
                }

                $payment->update(['status' => PaymentStatus::Waived, 'paid_at' => null]);

                $this->getRound()->logActivity('payment_marked', [
                    'name' => $payment->user?->fullName(),
                    'status' => PaymentStatus::Waived->getLabel(),
                ]);

                $this->refreshRound();
            });
    }

    public function roundUpAction(): Action
    {
        return Action::make('roundUp')
            ->label('Aufrunden & spenden')
            ->icon(Heroicon::OutlinedHeart)
            ->color('gray')
            ->size('sm')
            ->visible(fn (): bool => ($payment = $this->myPayment()) !== null
                && $payment->status === PaymentStatus::Pending
                && in_array($this->getRound()->phase, RoundUpDonation::PHASES, true))
            ->modalHeading('Bestellsumme aufrunden')
            ->modalDescription(fn (): string => 'Dein Anteil beträgt '.Money::format((int) $this->myPayment()?->amount_cents).'. Was du aufrundest, geht zusätzlich zum Vereinsbeitrag als Spende an den Foodpecker-Verein — der Lead leitet es weiter.')
            ->modalSubmitActionLabel('Speichern')
            ->fillForm(fn (): array => [
                'mode' => match ($this->getRound()->participantFor($this->currentUser())?->round_up_to_cents) {
                    100 => RoundUpDonation::FULL_EURO,
                    1000 => RoundUpDonation::TEN_EUROS,
                    default => ($this->myPayment()?->round_up_donation_cents ?? 0) > 0 ? RoundUpDonation::CUSTOM : RoundUpDonation::NONE,
                },
                'total_cents' => $this->myPayment()?->totalCents(),
            ])
            ->schema([
                Radio::make('mode')
                    ->label('Wie möchtest du aufrunden?')
                    ->options(function (): array {
                        $options = app(RoundUpDonation::class)->options($this->myPayment());

                        return [
                            RoundUpDonation::NONE => 'Nicht aufrunden',
                            RoundUpDonation::FULL_EURO => 'Auf volle Euro (+'.Money::format($options[RoundUpDonation::FULL_EURO]).')',
                            RoundUpDonation::TEN_EUROS => 'Auf volle 10 Euro (+'.Money::format($options[RoundUpDonation::TEN_EUROS]).')',
                            RoundUpDonation::CUSTOM => 'Eigenen Betrag wählen',
                        ];
                    })
                    ->required()
                    ->live(),
                MoneyInput::make('total_cents')
                    ->label('Ich überweise insgesamt')
                    ->visible(fn (Get $get): bool => $get('mode') === RoundUpDonation::CUSTOM)
                    ->required(fn (Get $get): bool => $get('mode') === RoundUpDonation::CUSTOM),
            ])
            ->action(function (array $data): void {
                $payment = $this->myPayment();
                $donation = 0;

                $saved = $payment && $this->attempt(
                    function () use ($payment, $data, &$donation): void {
                        $donation = app(RoundUpDonation::class)->apply($payment, $this->currentUser(), $data['mode'], $data['total_cents'] ?? null);
                    },
                    'Aufrunden nicht möglich',
                );

                if ($saved) {
                    Notification::make()
                        ->title($donation > 0 ? 'Danke für deine Spende von '.Money::format($donation).'!' : 'Kein Aufrunden — alles klar.')
                        ->success()
                        ->send();
                }
            });
    }

    /**
     * The lead's own bank details, right where the payments are — they are
     * saved to the profile.
     */
    public function editBankDetailsAction(): Action
    {
        return Action::make('editBankDetails')
            ->label(fn (): string => $this->currentUser()->hasBankDetails() ? 'Bankverbindung ändern' : 'Bankverbindung hinterlegen')
            ->icon(Heroicon::OutlinedBanknotes)
            ->color(fn (): string => $this->currentUser()->hasBankDetails() ? 'gray' : 'primary')
            ->size('sm')
            ->visible(fn (): bool => $this->getRound()->isLead($this->currentUser())
                && in_array($this->getRound()->phase, static::$paymentPhases, true))
            ->modalHeading('Deine Bankverbindung')
            ->modalDescription('Wer dir seinen Anteil überweist, sieht sie in der Zahlungsphase — mit Betrag und Verwendungszweck zum Kopieren, mit PayPal.Me auch als PayPal-Link. Ändern kannst du sie auch im Profil.')
            ->modalWidth('lg')
            ->modalSubmitActionLabel('Speichern')
            ->fillForm(fn (): array => $this->currentUser()->only(['iban', 'bank_account_holder', 'bic', 'paypal_me']))
            ->schema([
                UserFields::iban()->required(),
                UserFields::bankAccountHolder(),
                UserFields::bic(),
                UserFields::paypalMe(),
            ])
            ->action(function (array $data): void {
                $this->currentUser()->update($data);

                Notification::make()->title('Bankverbindung gespeichert.')->success()->send();
                $this->refreshRound();
            });
    }

    /**
     * What the lead forwards to the association: the fee of the final
     * order plus everybody's round-up donations.
     *
     * @return array{fee: int, donations: int}|null
     */
    public function associationTransfer(): ?array
    {
        $proposal = $this->getRound()->proposals->firstWhere('id', $this->getRound()->chosen_proposal_id);

        if ($proposal === null) {
            return null;
        }

        return [
            'fee' => $this->totalsFor($proposal)->platformFeeCents,
            'donations' => (int) $this->getRound()->payments->sum('round_up_donation_cents'),
        ];
    }

    protected function myPayment(): ?Payment
    {
        return $this->getRound()->payments->firstWhere('user_id', $this->currentUser()->id);
    }

    public function togglePickupAction(): Action
    {
        return Action::make('togglePickup')
            ->label(fn (array $arguments): string => $this->pickupFromArguments($arguments)?->isPickedUp() ? 'Doch nicht abgeholt' : 'Abgeholt')
            ->icon(fn (array $arguments) => $this->pickupFromArguments($arguments)?->isPickedUp() ? Heroicon::OutlinedArrowUturnLeft : Heroicon::OutlinedArchiveBoxArrowDown)
            ->color(fn (array $arguments): string => $this->pickupFromArguments($arguments)?->isPickedUp() ? 'gray' : 'success')
            ->size('xs')
            ->visible(fn (array $arguments): bool => $this->canChangePickup($this->pickupFromArguments($arguments))
                && in_array($this->getRound()->phase, [RoundPhase::Pickup, RoundPhase::Completed], true))
            ->action(function (array $arguments): void {
                $pickup = $this->pickupFromArguments($arguments);

                if (! $pickup) {
                    return;
                }

                $pickedUp = ! $pickup->isPickedUp();
                $pickup->update(['picked_up_at' => $pickedUp ? now() : null]);

                if ($pickedUp) {
                    $this->getRound()->logActivity('pickup_marked', ['name' => $pickup->user?->fullName()]);
                }

                $this->refreshRound();
            });
    }

    public function choosePickupDateAction(): Action
    {
        return Action::make('choosePickupDate')
            ->label(fn (array $arguments): string => $this->pickupFromArguments($arguments)?->pickup_date_id ? 'Termin ändern' : 'Termin wählen')
            ->icon(Heroicon::OutlinedCalendarDays)
            ->color('gray')
            ->link()
            ->size('xs')
            ->visible(fn (array $arguments): bool => $this->canChangePickup($this->pickupFromArguments($arguments))
                && $this->getRound()->pickupDates->isNotEmpty()
                && in_array($this->getRound()->phase, [...static::$paymentPhases], true))
            ->modalHeading('Abholtermin wählen')
            ->modalWidth('md')
            ->fillForm(fn (array $arguments): array => [
                'pickup_date_id' => $this->pickupFromArguments($arguments)?->pickup_date_id,
            ])
            ->schema([
                Radio::make('pickup_date_id')
                    ->label('Wann holst du ab?')
                    ->options(fn (): array => $this->getRound()->pickupDates
                        ->mapWithKeys(fn (PickupDate $date): array => [
                            $date->id => $date->label().($date->location ? ' · '.$date->location : ''),
                        ])
                        ->all())
                    ->required(),
            ])
            ->action(function (array $data, array $arguments): void {
                $pickup = $this->pickupFromArguments($arguments);
                $dateId = $this->getRound()->pickupDates->firstWhere('id', (int) $data['pickup_date_id'])?->id;

                if (! $pickup || $dateId === null) {
                    return;
                }

                $pickup->update(['pickup_date_id' => $dateId]);

                Notification::make()->title('Abholtermin gespeichert.')->success()->send();
                $this->refreshRound();
            });
    }

    protected function canChangePickup(?Pickup $pickup): bool
    {
        return $pickup !== null
            && ($pickup->user_id === $this->currentUser()->id || $this->canManage());
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    protected function paymentFromArguments(array $arguments): ?Payment
    {
        return $this->getRound()->payments->firstWhere('id', (int) ($arguments['payment'] ?? 0));
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    protected function pickupFromArguments(array $arguments): ?Pickup
    {
        return $this->getRound()->pickups->firstWhere('id', (int) ($arguments['pickup'] ?? 0));
    }
}
