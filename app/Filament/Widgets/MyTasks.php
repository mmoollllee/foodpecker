<?php

namespace App\Filament\Widgets;

use App\Enums\PaymentStatus;
use App\Enums\ProposalStatus;
use App\Enums\RoundPhase;
use App\Filament\Pages\Members;
use App\Filament\Pages\MyCart;
use App\Filament\Pages\NextRound;
use App\Filament\Resources\Rounds\RoundResource;
use App\Models\CartItem;
use App\Models\Group;
use App\Models\Round;
use App\Models\User;
use App\Services\Estimates\PriceEstimator;
use App\Services\Money\Money;
use App\Services\Rounds\ConsensusChecker;
use App\Services\Rounds\SupplierFeedback;
use App\Services\Rounds\SupplierOrders;
use Filament\Facades\Filament;
use Filament\Widgets\Widget;

/**
 * "Was steht für dich an?" — the next steps in the running round, in the own
 * draft and in the group. It comes first on the dashboard.
 */
class MyTasks extends Widget
{
    protected string $view = 'filament.widgets.my-tasks';

    protected int|string|array $columnSpan = 'full';

    protected static ?int $sort = 1;

    /**
     * Carts of this many people for the next round make a round worth
     * considering.
     */
    private const PEOPLE_FOR_A_ROUND = 2;

    public function getViewData(): array
    {
        $tenant = Filament::getTenant();
        $user = auth()->user();

        if (! $tenant instanceof Group || ! $user instanceof User) {
            return ['tasks' => []];
        }

        $rounds = Round::query()
            ->where('group_id', $tenant->id)
            ->active()
            ->visibleTo($user)
            ->with(['participants', 'lead', 'group'])
            ->latest('updated_at')
            ->get();

        $tasks = [];

        if ($tenant->pending_owner_id === $user->id) {
            $tasks[] = $this->task('👑', "Owner-Rolle für „{$tenant->name}“ übernehmen?", ($tenant->owner?->fullName() ?? 'Der Owner').' möchte dir die Gruppe übergeben.', 'Annehmen oder ablehnen', Members::getUrl(), 'sky');
        }

        foreach ($rounds as $round) {
            if ($round->isExcluded($user)) {
                continue;
            }

            if ($round->pending_lead_user_id === $user->id) {
                $tasks[] = $this->task('🤝', "Lead-Rolle für „{$round->title}“ übernehmen?", ($round->lead?->fullName() ?? 'Der Lead').' möchte dir die Runde übergeben.', 'Annehmen oder ablehnen', RoundResource::getUrl('view', ['record' => $round]), 'sky');
            }

            array_push($tasks, ...$this->tasksFor($round, $user));
        }

        if ($task = $this->nextRoundTask($tenant, $user)) {
            $tasks[] = $task;
        }

        return ['tasks' => $tasks];
    }

    /**
     * Whoever may start a round hears when the carts hold enough for one —
     * while no round is running.
     *
     * @return array<string, string>|null
     */
    private function nextRoundTask(Group $group, User $user): ?array
    {
        if (! $user->can('create', Round::class) || $group->runningRound() !== null) {
            return null;
        }

        $people = $group->nextRoundItems()->distinct()->count('user_id');

        if ($people < self::PEOPLE_FOR_A_ROUND) {
            return null;
        }

        return $this->task(
            '🛒',
            sprintf('Für die nächste Runde: %d Personen, ≈ %s', $people, Money::format(app(PriceEstimator::class)->estimateNextRound($group)->goodsCents())),
            'Lohnt sich eine Runde? Sieh dir an, was in den Warenkörben liegt, und leg die Runde gleich mit diesem Sortiment an.',
            'Ansehen',
            NextRound::getUrl(),
            'sky',
        );
    }

    /**
     * @return array<int, array{icon: string, title: string, description: string, cta: string, url: string, color: string}>
     */
    private function tasksFor(Round $round, User $user): array
    {
        $isLead = $round->isManagedBy($user);
        $url = RoundResource::getUrl('view', ['record' => $round]);

        $tasks = match ($round->phase) {
            RoundPhase::Draft => $isLead ? [$this->draftTask($round, $url)] : [],
            RoundPhase::Shopping => $this->shoppingTasks($round, $user, $isLead, $url),
            RoundPhase::Negotiating => $isLead ? [$this->adjustmentTask($round, $url)] : $this->toppingUpTasks($round, $user, $url),
            RoundPhase::Finalizing => $this->votingTasks($round, $user, $isLead, $url),
            RoundPhase::Ordering => $isLead ? [$this->orderingTask($round, $url)] : [],
            RoundPhase::Delivery => $isLead ? [$this->deliveryTask($round, $url)] : [],
            RoundPhase::Pickup => $this->pickupTasks($round, $user, $url),
            default => [],
        };

        // Payments come in until the goods are picked up — the order doesn't wait for them.
        if (in_array($round->phase, [RoundPhase::Payment, RoundPhase::Ordering, RoundPhase::Delivery, RoundPhase::Pickup, RoundPhase::Completed], true)) {
            array_push($tasks, ...$this->paymentTasks($round, $user, $isLead, $url));
        }

        if ($isLead && in_array($round->phase, [RoundPhase::Ordering, RoundPhase::Delivery], true) && ! $round->pickupDates()->exists()) {
            $tasks[] = $this->task('📅', "Abholtermine für „{$round->title}“ festlegen", 'Sobald der Liefertermin absehbar ist — ohne Termin kann die Abholung nicht beginnen.', 'Zur Runde', $url, 'amber');
        }

        return $tasks;
    }

    /**
     * A group runs one round at a time: a draft waits until the running
     * round is over.
     *
     * @return array<string, string>
     */
    private function draftTask(Round $round, string $url): array
    {
        $running = $round->group->runningRound();

        if ($running === null) {
            return $this->task('📝', "Entwurf „{$round->title}“ starten", 'Abholort eintragen, dann die Einkaufsphase eröffnen.', 'Zur Runde', $url, 'amber');
        }

        return $this->task('📝', "Entwurf „{$round->title}“ ist vorbereitet", "Starten kannst du ihn, sobald „{$running->title}“ abgeschlossen ist — es läuft immer nur eine Runde.", 'Zum Entwurf', $url, 'gray');
    }

    /**
     * The lead sees which suppliers still owe an answer.
     *
     * @return array<string, string>
     */
    private function adjustmentTask(Round $round, string $url): array
    {
        $suppliers = app(SupplierFeedback::class)->suppliersFor($round);
        $answered = $round->roundSuppliers()->whereNotNull('responded_at')->pluck('supplier_id');
        $waiting = $suppliers->reject(fn ($supplier): bool => $answered->contains($supplier->id));

        $description = $waiting->isEmpty()
            ? 'Alle Lieferanten haben geantwortet — Vorschlag prüfen und zur Abstimmung stellen.'
            : 'Noch ohne Rückmeldung: '.$waiting->pluck('name')->implode(', ').'. Danach den Vorschlag prüfen und zur Abstimmung stellen.';

        return $this->task('📞', "Anpassung für „{$round->title}“ abschließen", $description, 'Zur Runde', $url.'?phase=negotiating', 'warning');
    }

    /**
     * The lead sees at which suppliers the order still has to go out.
     *
     * @return array<string, string>
     */
    private function orderingTask(Round $round, string $url): array
    {
        $open = app(SupplierOrders::class)->notOrdered($round);

        $description = $open->isEmpty()
            ? 'Bei allen Lieferanten ist bestellt — jetzt „Weiter zu: Lieferung“.'
            : 'Noch zu bestellen: '.$open->pluck('name')->implode(', ').'.';

        return $this->task('📦', "Bestellung für „{$round->title}“ aufgeben", $description, 'Zur Runde', $url.'?phase=ordering', 'amber');
    }

    /**
     * The lead ticks off each delivery; once everything arrived, pickup
     * can start.
     *
     * @return array<string, string>
     */
    private function deliveryTask(Round $round, string $url): array
    {
        $open = app(SupplierOrders::class)->notDelivered($round);

        if ($open->isEmpty()) {
            return $this->task('🚚', "Die Ware für „{$round->title}“ ist da", 'Alle Lieferungen sind angekommen — jetzt „Weiter zu: Abholung“.', 'Zur Runde', $url.'?phase=delivery', 'success');
        }

        return $this->task('🚚', "Lieferungen für „{$round->title}“ abhaken", 'Noch nicht angekommen: '.$open->pluck('name')->implode(', ').'.', 'Zur Runde', $url.'?phase=delivery', 'gray');
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function shoppingTasks(Round $round, User $user, bool $isLead, string $url): array
    {
        $tasks = [];

        if ($user->can('shop', $round) && ! $round->cartItems()->where('user_id', $user->id)->exists()) {
            $tasks[] = $this->task('🛒', "Warenkorb für „{$round->title}“ füllen", 'Die Einkaufsphase ist offen'.($round->shopping_deadline ? ' bis '.$round->shopping_deadline->format('d.m.Y') : '').'. Trag deine Wünsche ein — exakt oder als flexible Spanne.', 'Zum Warenkorb', MyCart::getUrl(), 'amber');
        }

        if ($user->can('shop', $round) && ($review = $this->takenOverReview($round, $user)) !== null) {
            $tasks[] = $this->task('🔎', "Warenkorb für „{$round->title}“ prüfen", $review, 'Zum Warenkorb', MyCart::getUrl(), 'amber');
        }

        if ($isLead && $round->shopping_deadline?->isPast()) {
            $tasks[] = $this->task('⏰', "Einkaufsphase von „{$round->title}“ ist abgelaufen", 'Wenn alle fertig sind: „Weiter zu: Anpassung“.', 'Zur Runde', $url, 'warning');
        }

        return $tasks;
    }

    /**
     * What the round took over from the own cart and nobody looked at yet —
     * and wishes for the next round it would take once changed.
     */
    private function takenOverReview(Round $round, User $user): ?string
    {
        $carried = $round->cartItems()->where('user_id', $user->id)->whereNotNull('carried_over_at')->count();
        $waiting = $round->group->nextRoundItems()
            ->where('user_id', $user->id)
            ->whereIn('product_id', $round->availableProductsForCart()->select('products.id'))
            ->count();

        $lines = array_filter([
            $carried > 0 ? ($carried === 1 ? '1 Artikel aus deinem Warenkorb ist' : "{$carried} Artikel aus deinem Warenkorb sind").' jetzt in dieser Runde — passt noch alles?' : null,
            $waiting > 0 ? ($waiting === 1 ? '1 Artikel passt' : "{$waiting} Artikel passen").' so, wie sie im Warenkorb liegen, nicht in diese Runde.' : null,
        ]);

        return $lines === [] ? null : implode(' ', $lines).($round->shopping_deadline ? ' Ändern geht bis '.$round->shopping_deadline->format('d.m.Y').'.' : '');
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function votingTasks(Round $round, User $user, bool $isLead, string $url): array
    {
        $tasks = [];
        $checker = app(ConsensusChecker::class);

        foreach ($round->proposals()->where('status', ProposalStatus::Published->value)->get() as $proposal) {
            $consensus = $checker->evaluate($proposal);
            $pendingForMe = collect($consensus->items)->filter(fn ($item): bool => in_array($user->id, $item->pendingIds, true))->count();

            if ($pendingForMe > 0) {
                $tasks[] = $this->task('🤝', "{$pendingForMe} offene Abstimmung(en) in „{$proposal->title}“", "Runde „{$round->title}“ — gib pro Position einen Daumen.", 'Zur Abstimmung', $url.'?phase=finalizing', 'sky');
            }

            if ($isLead && $consensus->isUnanimous()) {
                $tasks[] = $this->task('✅', "„{$proposal->title}“ ist einstimmig", 'Jetzt als finale Bestellung wählen und in die Zahlungsphase wechseln.', 'Zur Runde', $url.'?phase=finalizing', 'success');
            } elseif ($isLead && $consensus->rejections() !== []) {
                $tasks[] = $this->task('✋', "„{$proposal->title}“ wird blockiert", 'Lies die Begründungen und erstelle eine neue Version, die für alle passt.', 'Zur Runde', $url.'?phase=finalizing', 'warning');
            }
        }

        return $tasks;
    }

    /**
     * Packages of the lead's draft that don't add up — everybody may help
     * by taking the rest or giving some back.
     *
     * @return array<int, array<string, string>>
     */
    private function toppingUpTasks(Round $round, User $user, string $url): array
    {
        $draft = $round->leadDraft()?->loadMissing(['items.product', 'items.packages', 'items.allocations']);
        $open = $draft?->items->filter(fn ($item): bool => ! $item->isDropped() && $item->overhang() > 0.001) ?? collect();

        if ($open->isEmpty() || $round->isExcluded($user) || ! $round->group->hasMember($user)) {
            return [];
        }

        $examples = $open->take(3)->map(fn ($item): string => $item->product?->name.' ('.CartItem::formatAmount($item->overhang(), $item->product?->unitLabel()).' übrig)')->implode(', ');

        return [$this->task('🧺', "Gebinde in „{$round->title}“ auffüllen?", "Noch nicht aufgegangen: {$examples}. Wer mag, nimmt den Rest dazu — Foodpecker lässt nur Änderungen zu, mit denen die Gebinde besser aufgehen.", 'Zum Vorschlag', $url.'?phase=negotiating', 'sky')];
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function paymentTasks(Round $round, User $user, bool $isLead, string $url): array
    {
        $tasks = [];
        $myPayment = $round->payments()->where('user_id', $user->id)->first();

        if ($myPayment !== null && $myPayment->outstandingCents() > 0 && ! $round->isLead($user)) {
            $tasks[] = $this->task('💶', "Anteil für „{$round->title}“ überweisen", Money::format($myPayment->outstandingCents()).' an '.($round->lead?->fullName() ?? 'den Lead').($round->payment_deadline ? ' bis '.$round->payment_deadline->format('d.m.Y') : '').'.', 'Details', $url.'?phase=payment', 'danger');
        }

        if ($myPayment !== null && $myPayment->refundOwedCents() > 0 && ! $round->isLead($user)) {
            $tasks[] = $this->task('↩️', "Erstattung aus „{$round->title}“", 'Für Ware, die nicht ankam, bekommst du '.Money::format($myPayment->refundOwedCents()).' zurück.', 'Details', $url.'?phase=payment', 'sky');
        }

        if ($isLead) {
            $pending = $round->payments()->where('status', PaymentStatus::Pending->value)->get()->filter(fn ($payment): bool => $payment->outstandingCents() > 0)->count();

            if ($pending > 0) {
                $tasks[] = $this->task('✅', "{$pending} Zahlung(en) für „{$round->title}“ abhaken", 'Markiere eingegangene Überweisungen als bezahlt — Teilbeträge gehen auch.', 'Zahlungen', $url.'?phase=payment', 'amber');
            }

            $refunds = $round->payments()->where('refund_cents', '>', 0)->whereNull('refunded_at')->get()->filter(fn ($payment): bool => $payment->refundOwedCents() > 0);

            if ($refunds->isNotEmpty()) {
                $tasks[] = $this->task('↩️', "{$refunds->count()} Erstattung(en) für „{$round->title}“ auszahlen", 'Für Ware, die nicht ankam: '.Money::format((int) $refunds->sum(fn ($payment): int => $payment->refundOwedCents())).' insgesamt.', 'Zahlungen', $url.'?phase=payment', 'amber');
            }
        }

        return $tasks;
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function pickupTasks(Round $round, User $user, string $url): array
    {
        $myPickup = $round->pickups()->where('user_id', $user->id)->first();

        if ($myPickup === null || $myPickup->isPickedUp()) {
            return [];
        }

        return [$this->task(
            '📦',
            "Ware aus „{$round->title}“ abholen",
            $myPickup->pickup_date_id ? ($round->pickup_location ?? 'Beim Lead abholen.') : 'Wähl noch einen Abholtermin.',
            'Termine',
            $url.'?phase=pickup',
            'success',
        )];
    }

    /**
     * @return array{icon: string, title: string, description: string, cta: string, url: string, color: string}
     */
    private function task(string $icon, string $title, string $description, string $cta, string $url, string $color): array
    {
        return compact('icon', 'title', 'description', 'cta', 'url', 'color');
    }
}
