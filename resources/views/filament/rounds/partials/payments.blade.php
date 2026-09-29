@php
    use App\Enums\PaymentStatus;
    use App\Services\Money\Money;

    /** @var \App\Models\Round $round */
    $myPayment = $round->payments->firstWhere('user_id', $this->currentUser()->id);
    $payments = $round->payments->sortBy(fn ($payment) => $payment->user?->first_name);
    $lead = $round->lead;
    $isLead = $round->isLead($this->currentUser());
    $transfersToLead = $myPayment !== null && $myPayment->outstandingCents() > 0 && ! $isLead;
    $hasRefunds = $payments->contains(fn ($payment) => $payment->refund_cents > 0);
@endphp

@if ($payments->isEmpty())
    <p class="mt-4 text-sm text-gray-500">Die Zahlungen entstehen, sobald ein Vorschlag als finale Bestellung gewählt ist.</p>
@else
    @if ($myPayment)
        <div class="mt-4 flex flex-wrap items-center justify-between gap-3 rounded-lg bg-gray-50 p-4 dark:bg-white/5">
            <div>
                <div class="text-sm text-gray-500">Dein Anteil</div>
                <div class="text-2xl font-semibold tabular-nums">{{ Money::format($myPayment->dueCents()) }}</div>
                <div class="text-xs text-gray-500">an {{ $round->lead?->fullName() ?? 'den Lead' }}</div>
                @if ($myPayment->round_up_donation_cents > 0)
                    <div class="mt-1 text-xs text-amber-700 dark:text-amber-300">
                        Darin enthalten: {{ Money::format($myPayment->round_up_donation_cents) }} Spende an den Foodpecker-Verein — danke!
                    </div>
                @endif
                @if ($myPayment->refund_cents > 0)
                    <div class="mt-1 text-xs text-sky-700 dark:text-sky-300">
                        Abgezogen: {{ Money::format($myPayment->refund_cents) }} für Ware, die nicht ankam.
                        @if ($myPayment->refundOwedCents() > 0)
                            Die bekommst du von {{ $lead?->first_name ?? 'dem Lead' }} zurück.
                        @elseif ($myPayment->refunded_at)
                            Schon zurücküberwiesen.
                        @endif
                    </div>
                @endif
                @if ($myPayment->isPartiallyPaid())
                    <div class="mt-1 text-xs text-gray-600 dark:text-gray-300">
                        Eingegangen: {{ Money::format($myPayment->paidCents()) }} — offen: <strong>{{ Money::format($myPayment->outstandingCents()) }}</strong>
                    </div>
                @endif
            </div>
            <div class="flex gap-2 max-sm:w-full max-sm:items-center max-sm:justify-between sm:flex-col sm:items-end">
                <x-filament::badge :color="$myPayment->isPartiallyPaid() ? 'warning' : $myPayment->status->getColor()">{{ $myPayment->isPartiallyPaid() ? 'Teilweise' : $myPayment->status->getLabel() }}</x-filament::badge>
                <x-foodpecker.action :action="$this->roundUpAction" />
            </div>

            @if ($transfersToLead)
                @if ($lead?->hasBankDetails() || $lead?->hasPayPal())
                    <div class="w-full border-t border-gray-200 pt-3 text-sm dark:border-white/10">
                        @if ($lead->hasBankDetails())
                            <dl class="grid gap-x-4 gap-y-1 max-sm:gap-y-0.5 sm:grid-cols-[auto_1fr]">
                                <dt class="text-gray-500">Empfänger</dt>
                                <dd>{{ $lead->bankAccountHolderName() }}</dd>
                                <dt class="text-gray-500 max-sm:mt-2">IBAN</dt>
                                <dd class="flex flex-wrap items-baseline gap-x-2">
                                    <span class="font-mono tabular-nums">{{ $lead->formattedIban() }}</span>
                                    <x-foodpecker.copy-button :value="$lead->iban" />
                                </dd>
                                @if ($lead->bic)
                                    <dt class="text-gray-500 max-sm:mt-2">BIC</dt>
                                    <dd class="font-mono">{{ $lead->bic }}</dd>
                                @endif
                                <dt class="text-gray-500 max-sm:mt-2">Betrag</dt>
                                <dd class="flex flex-wrap items-baseline gap-x-2">
                                    <span class="tabular-nums">{{ Money::format($myPayment->outstandingCents()) }}</span>
                                    <x-foodpecker.copy-button :value="Money::toInputString($myPayment->outstandingCents())" />
                                </dd>
                                <dt class="text-gray-500 max-sm:mt-2">Verwendungszweck</dt>
                                <dd class="flex flex-wrap items-baseline gap-x-2">
                                    <span>{{ $myPayment->transferReference() }}</span>
                                    <x-foodpecker.copy-button :value="$myPayment->transferReference()" />
                                </dd>
                            </dl>
                            <p class="mt-2 text-xs text-gray-500">Kopier die Angaben in deine Banking-App.</p>
                        @endif
                        @if ($lead->hasPayPal())
                            <div @class(['flex flex-wrap items-center gap-2', 'mt-3' => $lead->hasBankDetails()])>
                                <x-filament::button tag="a" :href="$lead->payPalUrl($myPayment->outstandingCents())" target="_blank" rel="noopener" color="gray" size="sm" icon="heroicon-o-arrow-top-right-on-square">
                                    {{ Money::format($myPayment->outstandingCents()) }} mit PayPal zahlen
                                </x-filament::button>
                                <span class="text-xs text-gray-500">Schreib als Nachricht: {{ $myPayment->transferReference() }}</span>
                            </div>
                        @endif
                    </div>
                @else
                    <p class="w-full border-t border-gray-200 pt-3 text-sm text-amber-700 dark:border-white/10 dark:text-amber-300">
                        {{ $lead?->first_name ?? 'Der Lead' }} hat noch keine Bankverbindung hinterlegt — frag direkt nach der IBAN.
                    </p>
                @endif
            @endif
        </div>
    @endif

    @if ($isLead)
        <div class="mt-4 flex flex-wrap items-center justify-between gap-3 rounded-lg border border-gray-200 px-4 py-3 text-sm dark:border-white/10">
            @if ($lead->hasBankDetails())
                <span>
                    Überweisungen gehen an <strong>{{ $lead->bankAccountHolderName() }}</strong> · <span class="font-mono">{{ $lead->formattedIban() }}</span>
                    @if ($lead->hasPayPal())
                        · PayPal: paypal.me/{{ $lead->paypal_me }}
                    @endif
                </span>
            @else
                <span class="text-amber-700 dark:text-amber-300">Hinterlege deine Bankverbindung — dann sehen alle Empfänger, IBAN, Betrag und Verwendungszweck zum Kopieren.</span>
            @endif
            <x-foodpecker.action :action="$this->editBankDetailsAction" />
        </div>
    @endif

    {{-- On phones every payment becomes a card: who, how much, its status and the lead's buttons. --}}
    <div class="mt-4 sm:overflow-x-auto">
        <table class="min-w-full text-sm max-sm:block">
            <thead class="border-b border-gray-200 max-sm:hidden dark:border-white/10">
                <tr class="text-left">
                    <th class="py-2 pr-4 font-semibold">Teilnehmer</th>
                    <th class="px-3 py-2 text-right font-semibold">Betrag</th>
                    <th class="px-3 py-2 text-right font-semibold">Spende</th>
                    @if ($hasRefunds)
                        <th class="px-3 py-2 text-right font-semibold">Erstattung</th>
                    @endif
                    <th class="px-3 py-2 text-right font-semibold">∑</th>
                    <th class="px-3 py-2 font-semibold">Status</th>
                    <th class="px-3 py-2"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100 max-sm:block dark:divide-white/5">
                @foreach ($payments as $payment)
                    <tr class="max-sm:flex max-sm:flex-wrap max-sm:items-center max-sm:gap-x-3 max-sm:gap-y-1 max-sm:py-2.5">
                        <td class="max-sm:min-w-0 max-sm:flex-1 sm:py-2 sm:pr-4">
                            {{ $payment->user?->fullName() }}
                            @if ($payment->round_up_donation_cents > 0)
                                <span class="text-xs text-amber-700 max-sm:block sm:hidden dark:text-amber-300">inkl. {{ Money::format($payment->round_up_donation_cents) }} Spende</span>
                            @endif
                            @if ($payment->refund_cents > 0)
                                <span class="text-xs text-sky-700 max-sm:block sm:hidden dark:text-sky-300">− {{ Money::format($payment->refund_cents) }} Erstattung</span>
                            @endif
                        </td>
                        <td class="whitespace-nowrap px-3 py-2 text-right tabular-nums max-sm:hidden">{{ Money::format($payment->amount_cents) }}</td>
                        <td class="whitespace-nowrap px-3 py-2 text-right tabular-nums text-amber-700 max-sm:hidden dark:text-amber-300">
                            {{ $payment->round_up_donation_cents > 0 ? '+ '.Money::format($payment->round_up_donation_cents) : '—' }}
                        </td>
                        @if ($hasRefunds)
                            <td class="whitespace-nowrap px-3 py-2 text-right tabular-nums text-sky-700 max-sm:hidden dark:text-sky-300">
                                {{ $payment->refund_cents > 0 ? '− '.Money::format($payment->refund_cents) : '—' }}
                            </td>
                        @endif
                        <td class="whitespace-nowrap text-right font-semibold tabular-nums sm:px-3 sm:py-2">{{ Money::format($payment->dueCents()) }}</td>
                        <td class="max-sm:basis-full sm:px-3 sm:py-2">
                            <x-filament::badge :color="$payment->isPartiallyPaid() ? 'warning' : $payment->status->getColor()" size="sm">{{ $payment->isPartiallyPaid() ? 'Teilweise' : $payment->status->getLabel() }}</x-filament::badge>
                            @if ($payment->paid_at)
                                <span class="text-xs text-gray-500"> · {{ $payment->paid_at->format('d.m.') }}</span>
                            @endif
                            @if ($payment->isPartiallyPaid())
                                <span class="block text-xs text-gray-600 dark:text-gray-300">{{ Money::format($payment->paidCents()) }} da, {{ Money::format($payment->outstandingCents()) }} offen</span>
                            @elseif ($payment->status === PaymentStatus::Paid && $payment->paidCents() > $payment->dueCents() + $payment->refundOwedCents())
                                <span class="block text-xs text-gray-500">{{ Money::format($payment->paidCents() - $payment->dueCents() - $payment->refundOwedCents()) }} mehr überwiesen</span>
                            @endif
                            @if ($payment->refundOwedCents() > 0)
                                <span class="block text-xs text-sky-700 dark:text-sky-300">{{ Money::format($payment->refundOwedCents()) }} zurückzahlen</span>
                            @elseif ($payment->refunded_at && $payment->refund_cents > 0)
                                <span class="block text-xs text-gray-500">Erstattung ausgezahlt {{ $payment->refunded_at->format('d.m.') }}</span>
                            @endif
                        </td>
                        <td class="max-sm:basis-full sm:px-3 sm:py-2">
                            <div class="flex flex-wrap items-center justify-end gap-3 max-sm:justify-start">
                                <x-foodpecker.action :action="($this->markPaymentAction)(['payment' => $payment->id])" />
                                <x-foodpecker.action :action="($this->reopenPaymentAction)(['payment' => $payment->id])" />
                                <x-foodpecker.action :action="($this->waivePaymentAction)(['payment' => $payment->id])" />
                                <x-foodpecker.action :action="($this->markRefundedAction)(['payment' => $payment->id])" />
                            </div>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    @if ($this->canManage() && ($transfer = $this->associationTransfer()))
        <p class="mt-3 text-xs text-gray-600 dark:text-gray-300">
            An den Foodpecker-Verein weiterleiten: Vereinsbeitrag {{ Money::format($transfer['fee']) }}
            + Spenden {{ Money::format($transfer['donations']) }}
            = <strong>{{ Money::format($transfer['fee'] + $transfer['donations']) }}</strong>
        </p>
    @endif
@endif
