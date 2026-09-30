@php
    use App\Services\Money\Money;

    /** @var \App\Models\Round $round */
    $myPayment = $round->payments->firstWhere('user_id', $this->currentUser()->id);
    $open = $round->payments->filter(fn ($payment) => $payment->outstandingCents() > 0);
    $owedBack = $round->payments->filter(fn ($payment) => $payment->refundOwedCents() > 0);
    $isLead = $round->isLead($this->currentUser());
@endphp

{{-- The order doesn't wait for the money: what is still open stays in sight until pickup. --}}
@if ($myPayment && ! $isLead && $myPayment->outstandingCents() > 0)
    <a href="?phase=payment" class="mt-4 flex flex-wrap items-center justify-between gap-2 rounded-lg bg-rose-500/10 px-3 py-2 text-sm text-rose-800 hover:bg-rose-500/15 dark:text-rose-200">
        <span>Dein Anteil ist noch offen: <strong>{{ Money::format($myPayment->outstandingCents()) }}</strong></span>
        <span class="text-xs underline">zur Zahlung</span>
    </a>
@elseif ($this->canManage() && ($open->isNotEmpty() || $owedBack->isNotEmpty()))
    <div class="mt-4 flex flex-wrap items-center gap-2">
        <a href="?phase=payment" class="flex grow flex-wrap items-center justify-between gap-2 rounded-lg bg-amber-500/10 px-3 py-2 text-sm text-amber-800 hover:bg-amber-500/15 dark:text-amber-200">
            <span>
                @if ($open->isNotEmpty())
                    Noch offen: {{ $open->count() }} {{ $open->count() === 1 ? 'Zahlung' : 'Zahlungen' }} über {{ Money::format((int) $open->sum(fn ($payment) => $payment->outstandingCents())) }}.
                @endif
                @if ($owedBack->isNotEmpty())
                    Zurückzuzahlen: {{ Money::format((int) $owedBack->sum(fn ($payment) => $payment->refundOwedCents())) }}.
                @endif
            </span>
            <span class="text-xs underline">zu den Zahlungen</span>
        </a>
        <x-foodpecker.action :action="($this->remindAction)(['kind' => 'payment_reminder'])" />
    </div>
@endif
