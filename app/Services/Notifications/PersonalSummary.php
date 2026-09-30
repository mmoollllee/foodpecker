<?php

namespace App\Services\Notifications;

use App\Enums\NotificationKind;
use App\Enums\PaymentStatus;
use App\Enums\ProposalStatus;
use App\Enums\RoundPhase;
use App\Models\OrderProposal;
use App\Models\Payment;
use App\Models\Round;
use App\Models\User;
use App\Services\Money\Money;
use App\Services\Rounds\ConsensusChecker;
use Illuminate\Support\Collection;

/**
 * What a round notification tells each recipient about themselves: the
 * votes still missing from them and their own money — nobody is named in
 * front of the others, and nobody has to look it up in the round first.
 */
final class PersonalSummary
{
    /**
     * @param  array<int, array<int, int>>  $pendingVotes  Per user id: proposal id => positions still without their vote.
     * @param  Collection<int, OrderProposal>  $proposals  The published proposals, keyed by id.
     * @param  Collection<int, Payment>  $payments  Keyed by user id.
     */
    private function __construct(
        private readonly Round $round,
        private readonly NotificationKind $kind,
        private readonly array $pendingVotes,
        private readonly Collection $proposals,
        private readonly Collection $payments,
    ) {}

    /**
     * Looks everything up once for all recipients of a notification.
     */
    public static function of(Round $round, NotificationKind $kind): self
    {
        $proposals = $round->phase === RoundPhase::Finalizing
            ? $round->proposals()->where('status', ProposalStatus::Published->value)->orderBy('id')->get()->keyBy('id')
            : new Collection;
        $checker = app(ConsensusChecker::class);
        $pendingVotes = [];

        foreach ($proposals as $proposal) {
            foreach ($checker->evaluate($proposal)->items as $item) {
                foreach ($item->pendingIds as $userId) {
                    $pendingVotes[$userId][$proposal->id] = ($pendingVotes[$userId][$proposal->id] ?? 0) + 1;
                }
            }
        }

        return new self($round, $kind, $pendingVotes, $proposals, $round->payments()->get()->keyBy('user_id'));
    }

    /**
     * Who still has to vote on a proposal that is up for the vote.
     *
     * @return array<int, int>
     */
    public function pendingVoterIds(): array
    {
        return array_keys($this->pendingVotes);
    }

    /**
     * Who still owes the lead money — never the lead, never in a cancelled round.
     *
     * @return array<int, int>
     */
    public function openPaymentUserIds(): array
    {
        if ($this->round->phase === RoundPhase::Cancelled) {
            return [];
        }

        return $this->payments
            ->filter(fn (Payment $payment): bool => ! $this->isLead($payment->user_id) && $payment->outstandingCents() > 0)
            ->keys()
            ->all();
    }

    /**
     * Markdown list items for the person — none when nothing concerns them.
     *
     * @return array<int, string>
     */
    public function linesFor(User $user): array
    {
        $lines = [];

        foreach ($this->pendingVotes[$user->id] ?? [] as $proposalId => $positions) {
            $lines[] = sprintf(
                'Deine Stimme fehlt noch bei %s in „%s“.',
                $positions === 1 ? 'einer Position' : $positions.' Positionen',
                $this->proposals[$proposalId]->title,
            );
        }

        $payment = $this->payments->get($user->id);

        // The lead collects the money and doesn't transfer it to themselves.
        if ($payment === null || $this->isLead($user->id)) {
            return $lines;
        }

        return [...$lines, ...$this->paymentLines($payment)];
    }

    /**
     * @return array<int, string>
     */
    private function paymentLines(Payment $payment): array
    {
        if ($this->round->phase === RoundPhase::Cancelled) {
            return $payment->paidCents() > 0
                ? ['Du hast schon '.Money::format($payment->paidCents()).' bezahlt — das Geld bekommst du zurück.']
                : [];
        }

        $lead = $this->round->lead;
        $outstanding = $payment->outstandingCents();
        $lines = [];

        if ($outstanding > 0) {
            $lines[] = 'Dein Anteil: **'.Money::format($payment->dueCents()).'**'
                .($payment->isPartiallyPaid() ? ' — eingegangen sind '.Money::format($payment->paidCents()).', offen sind noch **'.Money::format($outstanding).'**' : '');

            if ($lead?->hasBankDetails()) {
                $lines[] = 'Verwendungszweck: '.$payment->transferReference();
            }

            if ($lead?->hasPayPal()) {
                $lines[] = '['.Money::format($outstanding).' mit PayPal zahlen]('.$lead->payPalUrl($outstanding).')';
            }
        } elseif ($payment->status === PaymentStatus::Paid && in_array($this->kind, [NotificationKind::PaymentDue, NotificationKind::PaymentReminder], true)) {
            $lines[] = 'Dein Anteil: '.Money::format($payment->dueCents()).' — schon bezahlt, danke!';
        }

        if (($owed = $payment->refundOwedCents()) > 0) {
            $lines[] = 'Du bekommst '.Money::format($owed).' zurück — für Ware, die nicht ankam.';
        }

        return $lines;
    }

    private function isLead(int $userId): bool
    {
        return (int) $this->round->lead_user_id === $userId;
    }
}
