<?php

namespace App\Filament\Resources\Rounds\Pages\Concerns;

use App\Enums\NotificationKind;
use App\Enums\ProductUnit;
use App\Enums\RoundPhase;
use App\Enums\VoteValue;
use App\Models\CartItem;
use App\Models\OrderProposal;
use App\Models\PriceTier;
use App\Models\Product;
use App\Models\ProposalAllocation;
use App\Models\ProposalItem;
use App\Models\User;
use App\Services\Estimates\PriceEstimator;
use App\Services\Estimates\RoundEstimate;
use App\Services\Money\OrderCalculator;
use App\Services\Money\ProposalTotals;
use App\Services\Proposals\ProposalBuilder;
use App\Services\Proposals\ProposalChanges;
use App\Services\Proposals\ProposalComparison;
use App\Services\Proposals\ProposalWorkflow;
use App\Services\Proposals\ShareAdjustment;
use App\Services\Rounds\ConsensusChecker;
use App\Services\Rounds\ParticipantExclusion;
use App\Services\Rounds\PhaseTransitioner;
use App\Services\Rounds\ProposalConsensus;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\DB;

/**
 * Order proposals: the draft that calculates itself from the carts and the
 * suppliers' feedback, corrections by hand, voting and choosing the final
 * order.
 */
trait InteractsWithProposals
{
    /**
     * @var array<int, ProposalConsensus>
     */
    protected array $consensusCache = [];

    /**
     * @var array<int, ProposalTotals>
     */
    protected array $totalsCache = [];

    /**
     * @var array<int, array<int, string>>
     */
    protected array $exclusionCandidatesCache = [];

    /**
     * @var array<int, ProposalChanges|null>
     */
    protected array $changesCache = [];

    protected ?RoundEstimate $listPriceEstimate = null;

    /**
     * Normally the draft exists as soon as the adjustment phase starts —
     * this brings it back, e.g. after it was deleted.
     */
    public function createProposalAction(): Action
    {
        return Action::make('createProposal')
            ->label('Bestellvorschlag erstellen')
            ->icon(Heroicon::OutlinedDocumentPlus)
            ->color('info')
            ->visible(fn (): bool => $this->getRound()->phase === RoundPhase::Negotiating
                && $this->currentUser()->can('propose', $this->getRound())
                && $this->draftForVote() === null)
            ->requiresConfirmation()
            ->modalDescription('Der Vorschlag wird aus den Warenkörben und den Rückmeldungen der Lieferanten berechnet. Mengen und Gebinde kannst du danach anpassen.')
            ->action(function (): void {
                $created = $this->attempt(
                    fn () => app(ProposalBuilder::class)->createFromCarts($this->getRound(), $this->currentUser(), ['title' => 'Bestellvorschlag']),
                    'Vorschlag konnte nicht erstellt werden',
                );

                if ($created) {
                    Notification::make()->title('Bestellvorschlag erstellt.')->success()->send();
                }
            });
    }

    public function editProposalAction(): Action
    {
        return Action::make('editProposal')
            ->label('Umbenennen')
            ->icon(Heroicon::OutlinedPencilSquare)
            ->color('gray')
            ->size('sm')
            ->visible(fn (array $arguments): bool => $this->canEditProposal($this->proposalFromArguments($arguments)))
            ->fillForm(fn (array $arguments): array => $this->proposalFromArguments($arguments)?->only(['title', 'description']) ?? [])
            ->schema([
                TextInput::make('title')
                    ->label('Titel')
                    ->required()
                    ->maxLength(255),
                Textarea::make('description')
                    ->label('Begründung / Hinweise')
                    ->rows(3)
                    ->maxLength(2000),
            ])
            ->action(function (array $data, array $arguments): void {
                $this->proposalFromArguments($arguments)?->update($data);

                Notification::make()->title('Vorschlag gespeichert.')->success()->send();
                $this->refreshRound();
            });
    }

    /**
     * How many packages of each size are ordered — the cheapest combination
     * unless fixed by hand.
     */
    public function editPackagesAction(): Action
    {
        return Action::make('editPackages')
            ->label('Gebinde ändern')
            ->icon(Heroicon::OutlinedAdjustmentsHorizontal)
            ->color('gray')
            ->link()
            ->size('xs')
            ->visible(function (array $arguments): bool {
                $item = $this->proposalItemFromArguments($arguments);

                return $item !== null && $item->isPortioned() && $this->canEditProposal($item->proposal);
            })
            ->modalHeading(fn (array $arguments): string => 'Gebinde: '.($this->proposalItemFromArguments($arguments)?->product?->name ?? ''))
            ->modalDescription('Foodpecker sucht die günstigste Kombination der Gebindegrößen. Hier kannst du die Anzahl selbst festlegen — die Mengen werden dann neu verteilt.')
            ->modalWidth('lg')
            ->fillForm(function (array $arguments): array {
                $item = $this->proposalItemFromArguments($arguments);

                return [
                    'automatic' => ! $item?->packages_fixed,
                    'counts' => $item?->product?->tiersFor($this->getRound()->group_id)
                        ->mapWithKeys(fn (PriceTier $tier): array => [$tier->id => $item->packages->firstWhere('price_tier_id', $tier->id)?->count ?? 0])
                        ->all() ?? [],
                ];
            })
            ->schema(fn (array $arguments): array => [
                Toggle::make('automatic')
                    ->label('Automatisch die günstigste Kombination')
                    ->live(),
                Grid::make(2)
                    ->schema($this->proposalItemFromArguments($arguments)?->product?->tiersFor($this->getRound()->group_id)
                        ->map(fn (PriceTier $tier): TextInput => TextInput::make('counts.'.$tier->id)
                            ->label($tier->label)
                            ->integer()
                            ->minValue(0)
                            ->maxValue(999)
                            ->suffix('×'))
                        ->all() ?? [])
                    ->visible(fn (Get $get): bool => ! $get('automatic')),
            ])
            ->action(function (array $data, array $arguments): void {
                $item = $this->proposalItemFromArguments($arguments);
                $counts = $data['automatic'] ? null : array_map('intval', $data['counts'] ?? []);

                if ($item && $this->attempt(fn () => app(ProposalBuilder::class)->setPackageCounts($item, $counts), 'Gebinde nicht geändert')) {
                    Notification::make()->title('Gebinde übernommen, Mengen neu verteilt.')->success()->send();
                }
            });
    }

    /**
     * Rounds the flexible shares of every position in a draft to
     * friendlier amounts — half kilograms, 100 grams.
     */
    public function roundProposalAction(): Action
    {
        return Action::make('roundProposal')
            ->label('Mengen runden')
            ->icon(Heroicon::OutlinedCalculator)
            ->color('gray')
            ->size('sm')
            ->tooltip('Flexible Mengen auf glattere Werte runden, z. B. 0,5 kg')
            ->visible(fn (array $arguments): bool => $this->canEditProposal($proposal = $this->proposalFromArguments($arguments))
                && $proposal->items->contains(fn (ProposalItem $item): bool => $this->defaultRounding($item) !== null))
            ->action(function (array $arguments): void {
                $proposal = $this->proposalFromArguments($arguments);

                $rounded = $proposal && $this->attempt(function () use ($proposal): void {
                    foreach ($proposal->items as $item) {
                        if (($step = $this->defaultRounding($item)) !== null) {
                            app(ProposalBuilder::class)->setRounding($item, $step);
                        }
                    }
                }, 'Runden nicht möglich');

                if ($rounded) {
                    Notification::make()->title('Mengen gerundet.')->body('Pro Position lässt sich die Rundung einzeln ändern.')->success()->send();
                }
            });
    }

    public function withdrawProposalAction(): Action
    {
        return Action::make('withdrawProposal')
            ->label('Zurückziehen')
            ->icon(Heroicon::OutlinedArchiveBoxXMark)
            ->color('gray')
            ->size('sm')
            ->visible(function (array $arguments): bool {
                $proposal = $this->proposalFromArguments($arguments);

                return $proposal !== null
                    && $proposal->isPublished()
                    && ($proposal->isProposedBy($this->currentUser()) || $this->canManage());
            })
            ->modalHeading('Vorschlag zurückziehen?')
            ->schema([
                Textarea::make('reason')
                    ->label('Grund (optional)')
                    ->rows(2)
                    ->maxLength(500),
            ])
            ->action(function (array $data, array $arguments): void {
                $proposal = $this->proposalFromArguments($arguments);

                $withdrawn = $proposal && $this->attempt(
                    fn () => app(ProposalWorkflow::class)->withdraw($proposal, $this->currentUser(), $data['reason'] ?? null),
                    'Zurückziehen nicht möglich',
                );

                if ($withdrawn) {
                    Notification::make()->title('Vorschlag zurückgezogen.')->success()->send();
                }
            });
    }

    public function deleteProposalAction(): Action
    {
        return Action::make('deleteProposal')
            ->label('Löschen')
            ->icon(Heroicon::OutlinedTrash)
            ->color('gray')
            ->size('sm')
            ->visible(fn (array $arguments): bool => $this->canEditProposal($this->proposalFromArguments($arguments)))
            ->requiresConfirmation()
            ->modalHeading('Entwurf löschen?')
            ->action(function (array $arguments): void {
                $proposal = $this->proposalFromArguments($arguments);

                $deleted = $proposal && $this->attempt(
                    fn () => app(ProposalWorkflow::class)->delete($proposal),
                    'Löschen nicht möglich',
                );

                if ($deleted) {
                    Notification::make()->title('Entwurf gelöscht.')->success()->send();
                }
            });
    }

    /**
     * Counter-proposals and new versions start as a copy — with the prices
     * the suppliers confirmed and the corrections made so far.
     */
    public function newProposalVersionAction(): Action
    {
        return Action::make('newProposalVersion')
            ->label(fn (): string => $this->canManage() ? 'Neue Version' : 'Gegenvorschlag machen')
            ->icon(Heroicon::OutlinedDocumentDuplicate)
            ->color('gray')
            ->size('sm')
            ->tooltip('Übernimmt Gebinde, Preise und Korrekturen und rechnet mit den aktuellen Warenkörben neu — ohne ausgeschlossene Teilnehmer.')
            ->visible(function (array $arguments): bool {
                $proposal = $this->proposalFromArguments($arguments);

                return $proposal !== null
                    && ! $proposal->isDraft()
                    && $this->currentUser()->can('propose', $this->getRound());
            })
            ->requiresConfirmation()
            ->modalHeading(fn (): string => $this->canManage() ? 'Neue Version erstellen?' : 'Gegenvorschlag machen?')
            ->modalDescription('Die Kopie startet als Entwurf, den du anpassen kannst. Danach geht sie zur Abstimmung.')
            ->action(function (array $arguments): void {
                $proposal = $this->proposalFromArguments($arguments);

                $created = $proposal && $this->attempt(
                    fn () => app(ProposalBuilder::class)->createNewVersion($proposal, $this->currentUser()),
                    'Neue Version nicht möglich',
                );

                if ($created) {
                    Notification::make()->title('Entwurf angelegt.')->body('Pass ihn an und gib ihn dann zur Abstimmung frei.')->success()->send();
                }
            });
    }

    /**
     * Counter-proposals go up for a vote on their own; the lead's proposal
     * goes up with the switch to the confirmation phase.
     */
    public function publishProposalAction(): Action
    {
        return Action::make('publishProposal')
            ->label('Zur Abstimmung freigeben')
            ->icon(Heroicon::OutlinedMegaphone)
            ->color('info')
            ->size('sm')
            ->visible(fn (array $arguments): bool => $this->canEditProposal($this->proposalFromArguments($arguments))
                && $this->getRound()->phase === RoundPhase::Finalizing)
            ->requiresConfirmation()
            ->modalHeading('Zur Abstimmung freigeben?')
            ->modalDescription('Danach lässt sich der Vorschlag nicht mehr ändern — für Änderungen gibt es eine neue Version.')
            ->action(function (array $arguments): void {
                $proposal = $this->proposalFromArguments($arguments);

                $published = $proposal && $this->attempt(
                    fn () => app(ProposalWorkflow::class)->publish($proposal, $this->currentUser()),
                    'Freigabe nicht möglich',
                );

                if ($published) {
                    Notification::make()->title('Vorschlag ist zur Abstimmung freigegeben.')->success()->send();
                }
            });
    }

    public function voteUpAction(): Action
    {
        return Action::make('voteUp')
            ->label('👍')
            ->tooltip(fn (array $arguments): string => match (true) {
                ! $this->decidesOn($arguments) => 'Du hast das nicht bestellt — deine Stimme zählt nur als Meinung.',
                $this->myVoteIsCarriedOver($arguments) => 'Deine Stimme zu genau dieser Menge aus einem anderen Vorschlag gilt hier auch — klick, um sie hier festzuhalten.',
                default => 'Daumen hoch — passt für mich',
            })
            ->color(fn (array $arguments): string => $this->myVote($arguments) === VoteValue::Up ? 'success' : 'gray')
            ->outlined(fn (array $arguments): bool => $this->myVote($arguments) !== VoteValue::Up)
            ->size('xs')
            ->visible(fn (array $arguments): bool => $this->canVoteOn($this->proposalItemFromArguments($arguments)))
            ->action(function (array $arguments): void {
                $item = $this->proposalItemFromArguments($arguments);

                $item && $this->attempt(
                    fn () => app(ProposalWorkflow::class)->vote($item, $this->currentUser(), VoteValue::Up),
                    'Abstimmen nicht möglich',
                );
            });
    }

    public function voteDownAction(): Action
    {
        return Action::make('voteDown')
            ->label('👎')
            ->tooltip(fn (array $arguments): string => $this->decidesOn($arguments)
                ? 'Daumen runter — mit Begründung'
                : 'Du hast das nicht bestellt — deine Stimme zählt nur als Meinung.')
            ->color(fn (array $arguments): string => $this->myVote($arguments) === VoteValue::Down ? 'danger' : 'gray')
            ->outlined(fn (array $arguments): bool => $this->myVote($arguments) !== VoteValue::Down)
            ->size('xs')
            ->visible(fn (array $arguments): bool => $this->canVoteOn($this->proposalItemFromArguments($arguments)))
            ->modalHeading('Daumen runter')
            ->modalDescription('Sag dem Lead, was nicht passt — sonst kann er den Vorschlag nicht verbessern.')
            ->modalSubmitActionLabel('Abstimmen')
            ->fillForm(fn (array $arguments): array => [
                'reason' => $this->proposalItemFromArguments($arguments)?->votes
                    ->firstWhere('user_id', $this->currentUser()->id)?->reason,
            ])
            ->schema([
                Textarea::make('reason')
                    ->label('Begründung')
                    ->required()
                    ->minLength(ProposalWorkflow::MIN_REASON_LENGTH)
                    ->maxLength(500)
                    ->rows(3),
            ])
            ->action(function (array $data, array $arguments): void {
                $item = $this->proposalItemFromArguments($arguments);

                $item && $this->attempt(
                    fn () => app(ProposalWorkflow::class)->vote($item, $this->currentUser(), VoteValue::Down, $data['reason']),
                    'Abstimmen nicht möglich',
                );
            });
    }

    /**
     * One click instead of a thumbs up per position.
     */
    public function approveAllAction(): Action
    {
        return Action::make('approveAll')
            ->label('Allem zustimmen')
            ->icon(Heroicon::OutlinedHandThumbUp)
            ->color('success')
            ->size('sm')
            ->visible(function (array $arguments): bool {
                $proposal = $this->proposalFromArguments($arguments);

                return $proposal !== null
                    && $proposal->isPublished()
                    && $this->currentUser()->can('vote', $this->getRound())
                    && $this->itemsAwaitingMyApproval($proposal) !== [];
            })
            ->action(function (array $arguments): void {
                $proposal = $this->proposalFromArguments($arguments);

                $approved = $proposal && $this->attempt(function () use ($proposal): void {
                    DB::transaction(function () use ($proposal): void {
                        foreach ($this->itemsAwaitingMyApproval($proposal) as $item) {
                            app(ProposalWorkflow::class)->vote($item, $this->currentUser(), VoteValue::Up);
                        }
                    });
                }, 'Abstimmen nicht möglich');

                if ($approved) {
                    Notification::make()->title('Du hast allen deinen Positionen zugestimmt.')->success()->send();
                }
            });
    }

    /**
     * Choosing the final order and starting the payment phase are one step.
     */
    public function chooseProposalAction(): Action
    {
        return Action::make('chooseProposal')
            ->label('Als finale Bestellung wählen')
            ->icon(Heroicon::OutlinedCheckBadge)
            ->color('success')
            ->size('sm')
            ->visible(fn (array $arguments): bool => $this->getRound()->phase === RoundPhase::Finalizing
                && $this->canManage()
                && $this->proposalFromArguments($arguments)?->isPublished())
            ->disabled(fn (array $arguments): bool => ! ($this->consensusFor($this->proposalFromArguments($arguments))?->isUnanimous() ?? false))
            ->tooltip(function (array $arguments): ?string {
                $consensus = $this->consensusFor($this->proposalFromArguments($arguments));

                return $consensus && ! $consensus->isUnanimous()
                    ? app(ProposalWorkflow::class)->explainMissingConsensus($consensus)
                    : null;
            })
            ->modalHeading('Bestellung festmachen?')
            ->modalDescription('Alle Beteiligten haben zugestimmt. Die Runde geht in die Zahlungsphase — alle sehen ihren Betrag.')
            ->modalSubmitActionLabel('Festmachen')
            ->modalWidth('3xl')
            ->fillForm(fn (): array => $this->notificationDefaults(RoundPhase::Payment))
            ->schema($this->notificationFields())
            ->action(function (array $data, array $arguments): void {
                $proposal = $this->proposalFromArguments($arguments);

                $chosen = $proposal && $this->attempt(function () use ($proposal): void {
                    DB::transaction(function () use ($proposal): void {
                        app(ProposalWorkflow::class)->choose($proposal, $this->currentUser());
                        app(PhaseTransitioner::class)->transition($this->getRound()->fresh(), RoundPhase::Payment, $this->currentUser());
                    });
                }, 'Auswahl nicht möglich');

                if (! $chosen) {
                    return;
                }

                $this->selectedPhase = null;
                Notification::make()->title('Finale Bestellung gewählt — jetzt wird bezahlt.')->success()->send();

                if ($data['notify'] ?? false) {
                    $this->sendNotification(NotificationKind::PaymentDue, $data);
                }
            });
    }

    /**
     * Sets what somebody gets of a position by hand; an empty value hands
     * it back to the automatic distribution.
     */
    public function updateAllocation(int $itemId, int $userId, string $value): void
    {
        $item = $this->proposalItemFromArguments(['item' => $itemId]);

        if (! $this->canEditProposal($item?->proposal)) {
            return;
        }

        $quantity = $this->parseQuantity($value);

        if (trim($value) !== '' && $quantity === null) {
            Notification::make()->title('Bitte eine Menge wie 3,5 eingeben.')->danger()->send();

            return;
        }

        $this->attempt(fn () => app(ProposalBuilder::class)->setAllocation($item, $userId, $quantity, $this->currentUser()), 'Menge nicht geändert');
    }

    public function resetAllocation(int $itemId, int $userId): void
    {
        $item = $this->proposalItemFromArguments(['item' => $itemId]);

        if ($this->canEditProposal($item?->proposal)) {
            $this->attempt(fn () => app(ProposalBuilder::class)->setAllocation($item, $userId, null, $this->currentUser()), 'Menge nicht geändert');
        }
    }

    /**
     * Strikes a product from a draft for good — or takes it back in.
     */
    public function dropItemAction(): Action
    {
        return Action::make('dropItem')
            ->label(fn (array $arguments): string => $this->proposalItemFromArguments($arguments)?->isDropped() ? 'Wieder aufnehmen' : 'Streichen')
            ->icon(fn (array $arguments) => $this->proposalItemFromArguments($arguments)?->isDropped() ? Heroicon::OutlinedArrowUturnLeft : Heroicon::OutlinedNoSymbol)
            ->color('gray')
            ->link()
            ->size('xs')
            ->visible(fn (array $arguments): bool => $this->canEditProposal($this->proposalItemFromArguments($arguments)?->proposal))
            ->requiresConfirmation(fn (array $arguments): bool => ! $this->proposalItemFromArguments($arguments)?->isDropped())
            ->modalHeading(fn (array $arguments): string => ($this->proposalItemFromArguments($arguments)?->product?->name ?? 'Position').' streichen?')
            ->modalDescription('Das Produkt wird nicht bestellt. Wer es bestellt hat, stimmt darüber ab — von Hand gesetzte Mengen dieser Position fallen weg.')
            ->modalSubmitActionLabel('Streichen')
            ->action(function (array $arguments): void {
                $item = $this->proposalItemFromArguments($arguments);

                if ($item === null) {
                    return;
                }

                $dropped = ! $item->isDropped();

                if ($this->attempt(fn () => app(ProposalBuilder::class)->setDropped($item, $dropped), 'Position nicht geändert')) {
                    $this->getRound()->logActivity($dropped ? 'product_dropped' : 'product_restored', ['product' => $item->product?->name]);
                }
            });
    }

    /**
     * Gives somebody who didn't order the product a share of it, e.g. to
     * fill up a package.
     */
    public function addShareAction(): Action
    {
        return Action::make('addShare')
            ->label('Person hinzufügen')
            ->icon(Heroicon::OutlinedUserPlus)
            ->color('gray')
            ->link()
            ->size('xs')
            ->visible(function (array $arguments): bool {
                $item = $this->proposalItemFromArguments($arguments);

                return $item !== null && ! $item->isDropped() && $this->canEditProposal($item->proposal);
            })
            ->modalHeading(fn (array $arguments): string => 'Wer bekommt etwas von „'.($this->proposalItemFromArguments($arguments)?->product?->name ?? '').'“?')
            ->modalDescription('Z. B. wer den Rest eines Sacks nimmt. Die Person stimmt dann über die Position mit ab.')
            ->modalWidth('md')
            ->schema(fn (array $arguments): array => [
                Select::make('user_id')
                    ->label('Person')
                    ->options(fn (): array => $this->getRound()->group->memberOptions([
                        ...$this->getRound()->participants->where('removed', true)->pluck('user_id')->all(),
                        ...$this->proposalItemFromArguments($arguments)?->allocations->pluck('user_id')->all() ?? [],
                    ]))
                    ->searchable()
                    ->required(),
                TextInput::make('quantity')
                    ->label('Menge')
                    ->suffix($this->proposalItemFromArguments($arguments)?->product?->unitLabel())
                    ->inputMode('decimal')
                    ->required(),
            ])
            ->action(function (array $data, array $arguments): void {
                $item = $this->proposalItemFromArguments($arguments);
                $quantity = $this->parseQuantity((string) $data['quantity']);

                if ($item === null || $quantity === null) {
                    Notification::make()->title('Bitte eine Menge wie 2,5 eingeben.')->danger()->send();

                    return;
                }

                if ($this->attempt(fn () => app(ProposalBuilder::class)->setAllocation($item, (int) $data['user_id'], $quantity, $this->currentUser()), 'Person nicht hinzugefügt')) {
                    Notification::make()->title('Hinzugefügt — die Position ist neu verteilt.')->success()->send();
                }
            });
    }

    /**
     * Puts a product nobody asked for into the draft — e.g. when somebody
     * asks after the shopping ended.
     */
    public function addProductAction(): Action
    {
        return Action::make('addProduct')
            ->label('Produkt hinzufügen')
            ->icon(Heroicon::OutlinedPlus)
            ->color('gray')
            ->size('sm')
            ->visible(fn (array $arguments): bool => $this->canEditProposal($this->proposalFromArguments($arguments)))
            ->modalHeading('Produkt in den Vorschlag aufnehmen')
            ->modalDescription('Für jemanden, der es nicht im Warenkorb hat — die Person stimmt dann darüber ab.')
            ->modalWidth('lg')
            ->schema(fn (array $arguments): array => [
                Select::make('product_id')
                    ->label('Produkt')
                    ->options(fn (): array => $this->getRound()->availableProductsForCart()
                        ->whereHas('priceTiers')
                        ->whereNotIn('products.id', $this->proposalFromArguments($arguments)?->items->pluck('product_id')->all() ?? [])
                        ->orderBy('name')
                        ->pluck('name', 'products.id')
                        ->all())
                    ->searchable()
                    ->required(),
                Select::make('user_id')
                    ->label('Für wen?')
                    ->options(fn (): array => $this->getRound()->group->memberOptions($this->getRound()->participants->where('removed', true)->pluck('user_id')->all()))
                    ->searchable()
                    ->required(),
                TextInput::make('quantity')
                    ->label('Menge')
                    ->inputMode('decimal')
                    ->required(),
            ])
            ->action(function (array $data, array $arguments): void {
                $proposal = $this->proposalFromArguments($arguments);
                $product = Product::find($data['product_id']);
                $quantity = $this->parseQuantity((string) $data['quantity']);

                if ($proposal === null || $product === null || $quantity === null) {
                    Notification::make()->title('Bitte Produkt, Person und eine Menge wie 2,5 angeben.')->danger()->send();

                    return;
                }

                $added = $this->attempt(fn () => app(ProposalBuilder::class)->addProduct($proposal, $product, (int) $data['user_id'], $quantity, $this->currentUser()), 'Produkt nicht aufgenommen');

                if ($added) {
                    $this->getRound()->logActivity('product_added', ['product' => $product->name, 'name' => User::find($data['user_id'])?->fullName()]);
                    Notification::make()->title($product->name.' ist im Vorschlag.')->success()->send();
                }
            });
    }

    /**
     * Everybody may change their own share of the lead's draft while it is
     * prepared — if the packages add up better afterwards.
     */
    public function adjustShareAction(): Action
    {
        return Action::make('adjustShare')
            ->label(fn (array $arguments): string => $this->myAllocation($this->proposalItemFromArguments($arguments)) ? 'Menge anpassen' : 'Dazunehmen')
            ->icon(Heroicon::OutlinedScale)
            ->color('primary')
            ->link()
            ->size('xs')
            ->visible(function (array $arguments): bool {
                $item = $this->proposalItemFromArguments($arguments);

                return $item !== null
                    && ! $this->canEditProposal($item->proposal)
                    && app(ShareAdjustment::class)->misfit($item) > 0.001
                    && app(ShareAdjustment::class)->canAdjust($item, $this->currentUser());
            })
            ->modalHeading(fn (array $arguments): string => $this->proposalItemFromArguments($arguments)?->product?->name ?? 'Menge anpassen')
            ->modalDescription(fn (array $arguments): string => $this->shareAdjustmentHint($this->proposalItemFromArguments($arguments)))
            ->modalWidth('md')
            ->modalSubmitActionLabel('Übernehmen')
            ->fillForm(fn (array $arguments): array => [
                'quantity' => CartItem::toInputString((float) ($this->myAllocation($this->proposalItemFromArguments($arguments))?->quantity ?? 0)),
            ])
            ->schema(fn (array $arguments): array => [
                TextInput::make('quantity')
                    ->label('Meine Menge')
                    ->suffix($this->proposalItemFromArguments($arguments)?->product?->unitLabel())
                    ->inputMode('decimal')
                    ->required(),
            ])
            ->action(function (array $data, array $arguments): void {
                $item = $this->proposalItemFromArguments($arguments);
                $quantity = $this->parseQuantity((string) $data['quantity']);

                if ($item === null || $quantity === null) {
                    Notification::make()->title('Bitte eine Menge wie 2,5 eingeben.')->danger()->send();

                    return;
                }

                if ($this->attempt(fn () => app(ShareAdjustment::class)->adjust($item, $this->currentUser(), $quantity), 'Menge nicht geändert')) {
                    Notification::make()->title('Danke — deine Menge ist angepasst.')->success()->send();
                }
            });
    }

    public function withdrawShareAction(): Action
    {
        return Action::make('withdrawShare')
            ->label('Zurücknehmen')
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->color('gray')
            ->link()
            ->size('xs')
            ->visible(function (array $arguments): bool {
                $item = $this->proposalItemFromArguments($arguments);

                return $item !== null
                    && ! $this->canEditProposal($item->proposal)
                    && (bool) $this->myAllocation($item)?->isSelfAdjusted()
                    && app(ShareAdjustment::class)->canAdjust($item, $this->currentUser());
            })
            ->requiresConfirmation()
            ->modalHeading('Eigene Anpassung zurücknehmen?')
            ->modalDescription('Dann gilt wieder dein Wunsch aus dem Warenkorb — oder du bekommst nichts, wenn du das Produkt nicht bestellt hattest.')
            ->action(function (array $arguments): void {
                $item = $this->proposalItemFromArguments($arguments);

                $item && $this->attempt(fn () => app(ShareAdjustment::class)->withdraw($item, $this->currentUser()), 'Nicht zurückgenommen');
            });
    }

    /**
     * What a person sees before changing their share: what doesn't add up.
     */
    public function shareAdjustmentHint(?ProposalItem $item): string
    {
        if ($item === null) {
            return '';
        }

        $unit = $item->product?->unitLabel();
        $state = match (true) {
            $item->overhang() > 0.001 => CartItem::formatAmount($item->overhang(), $unit).' bleiben übrig und werden von allen mitbezahlt.',
            $item->shortfall() > 0.001 => 'Es fehlen '.CartItem::formatAmount($item->shortfall(), $unit).'.',
            default => 'Die Gebinde gehen auf.',
        };

        $steps = $item->isPortioned()
            ? 'in ganzen Portionen ('.CartItem::formatAmount((float) $item->portion_size, $unit).')'
            : 'in ganzen Packungen';

        return 'Bestellt wird '.$item->describePackages().'. '.$state.' Du kannst deine Menge so ändern, dass die Gebinde besser aufgehen — '.$steps.'.';
    }

    /**
     * The current person's share of a position, if they have one.
     */
    public function myAllocation(?ProposalItem $item): ?ProposalAllocation
    {
        return $item?->allocations->firstWhere('user_id', $this->currentUser()->id);
    }

    public function updateRounding(int $itemId, string $value): void
    {
        $item = $this->proposalItemFromArguments(['item' => $itemId]);

        if (! $this->canEditProposal($item?->proposal)) {
            return;
        }

        $step = $value === '' ? null : (float) $value;

        if ($step !== null && ! array_key_exists($value, $this->roundingOptions($item))) {
            return;
        }

        $this->attempt(fn () => app(ProposalBuilder::class)->setRounding($item, $step), 'Runden nicht möglich');
    }

    /**
     * Coarser steps a position's flexible shares can be rounded to — in
     * whole portions, so a 350 g pack is never split into half kilograms.
     *
     * @return array<string, string> step => label
     */
    public function roundingOptions(ProposalItem $item): array
    {
        if (! $item->isPortioned()) {
            return [];
        }

        $unit = $item->product?->unit;
        $steps = match ($unit) {
            ProductUnit::Kilogram, ProductUnit::Liter => [0.25, 0.5, 1.0],
            ProductUnit::Gram, ProductUnit::Milliliter => [50.0, 100.0, 250.0, 500.0],
            default => [],
        };

        return collect($steps)
            ->filter(fn (float $step): bool => $step > (float) $item->portion_size + 0.0001 && $item->isWholePortions($step))
            ->mapWithKeys(fn (float $step): array => [(string) $step => CartItem::formatAmount($step, $item->product?->unitLabel())])
            ->all();
    }

    public function consensusFor(?OrderProposal $proposal): ?ProposalConsensus
    {
        if ($proposal === null) {
            return null;
        }

        return $this->consensusCache[$proposal->id] ??= app(ConsensusChecker::class)->evaluate($proposal);
    }

    public function totalsFor(OrderProposal $proposal): ProposalTotals
    {
        return $this->totalsCache[$proposal->id] ??= app(OrderCalculator::class)->calculate($proposal);
    }

    /**
     * The version a proposal copies, if it is still around.
     */
    public function baseVersionOf(OrderProposal $proposal): ?OrderProposal
    {
        return $proposal->based_on_proposal_id !== null
            ? $this->getRound()->proposals->firstWhere('id', $proposal->based_on_proposal_id)
            : null;
    }

    /**
     * What changed compared to the version the proposal copies.
     */
    public function changesFor(OrderProposal $proposal): ?ProposalChanges
    {
        if (! array_key_exists($proposal->id, $this->changesCache)) {
            $base = $this->baseVersionOf($proposal);

            $this->changesCache[$proposal->id] = $base !== null
                ? app(ProposalComparison::class)->compare($base, $proposal)
                : null;
        }

        return $this->changesCache[$proposal->id];
    }

    /**
     * What everybody would have paid with the list prices — to show what the
     * suppliers' feedback changed.
     */
    public function listPriceEstimate(): RoundEstimate
    {
        return $this->listPriceEstimate ??= app(PriceEstimator::class)->estimate($this->getRound(), listPrices: true);
    }

    /**
     * People the lead may exclude while preparing the draft.
     *
     * @return array<int, string> user id => what they did not agree to
     */
    public function exclusionCandidates(OrderProposal $draft): array
    {
        return $this->exclusionCandidatesCache[$draft->id] ??= app(ParticipantExclusion::class)->candidatesFor($draft);
    }

    public function canEditProposal(?OrderProposal $proposal): bool
    {
        return $proposal !== null
            && $proposal->isDraft()
            && in_array($this->getRound()->phase, [RoundPhase::Negotiating, RoundPhase::Finalizing], true)
            && ($proposal->isProposedBy($this->currentUser()) || $this->canManage());
    }

    protected function forgetComputedProposalData(): void
    {
        $this->consensusCache = [];
        $this->totalsCache = [];
        $this->exclusionCandidatesCache = [];
        $this->changesCache = [];
        $this->listPriceEstimate = null;
    }

    protected function canVoteOn(?ProposalItem $item): bool
    {
        return $item !== null
            && $item->proposal->isPublished()
            && $this->currentUser()->can('vote', $this->getRound());
    }

    /**
     * Only the votes of people who ordered a position decide on it.
     *
     * @param  array<string, mixed>  $arguments
     */
    protected function decidesOn(array $arguments): bool
    {
        return (bool) $this->proposalItemFromArguments($arguments)?->stakeholderIds()->contains($this->currentUser()->id);
    }

    /**
     * @return array<int, ProposalItem>
     */
    protected function itemsAwaitingMyApproval(OrderProposal $proposal): array
    {
        $userId = $this->currentUser()->id;
        $consensus = $this->consensusFor($proposal);

        return $proposal->items
            ->filter(fn (ProposalItem $item): bool => $item->stakeholderIds()->contains($userId)
                && $consensus?->forItem($item->id)?->voteOf($userId) !== VoteValue::Up)
            ->values()
            ->all();
    }

    /**
     * Rounding "Mengen runden" applies: half kilograms or 100 grams — or the
     * next coarser step if the portions are that big already.
     */
    protected function defaultRounding(ProposalItem $item): ?float
    {
        $atLeast = match ($item->product?->unit) {
            ProductUnit::Kilogram, ProductUnit::Liter => 0.5,
            ProductUnit::Gram, ProductUnit::Milliliter => 100.0,
            default => null,
        };

        if ($atLeast === null) {
            return null;
        }

        $step = collect(array_keys($this->roundingOptions($item)))
            ->map(fn (int|string $step): float => (float) $step)
            ->first(fn (float $step): bool => $step >= $atLeast);

        return $step !== null && abs($step - (float) $item->rounding_step) > 0.0001 ? $step : null;
    }

    /**
     * The current person's vote as it counts — given here or carried over
     * from another proposal with the same share. Opinions on positions they
     * didn't order are shown as given.
     *
     * @param  array<string, mixed>  $arguments
     */
    protected function myVote(array $arguments): ?VoteValue
    {
        $item = $this->proposalItemFromArguments($arguments);
        $userId = $this->currentUser()->id;

        return $this->consensusFor($item?->proposal)?->forItem((int) $item?->id)?->voteOf($userId)
            ?? $item?->votes->firstWhere('user_id', $userId)?->value;
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    protected function myVoteIsCarriedOver(array $arguments): bool
    {
        $item = $this->proposalItemFromArguments($arguments);

        return (bool) $this->consensusFor($item?->proposal)?->forItem((int) $item?->id)?->isCarriedOver($this->currentUser()->id);
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    protected function proposalFromArguments(array $arguments): ?OrderProposal
    {
        return $this->getRound()->proposals->firstWhere('id', (int) ($arguments['proposal'] ?? 0));
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    protected function proposalItemFromArguments(array $arguments): ?ProposalItem
    {
        $itemId = (int) ($arguments['item'] ?? 0);

        foreach ($this->getRound()->proposals as $proposal) {
            if ($item = $proposal->items->firstWhere('id', $itemId)) {
                // The page's round with everything loaded — instead of one query per position.
                $proposal->setRelation('round', $this->getRound());

                return $item->setRelation('proposal', $proposal);
            }
        }

        return null;
    }

    /**
     * German or English notation: "3,5" or "3.5" — and "2.500" or
     * "2.500,5" with a thousands separator, like Money::parse() reads it.
     * Null for anything else.
     */
    protected function parseQuantity(string $value): ?float
    {
        $value = str_replace([' ', "\u{00A0}"], '', trim($value));

        if (str_contains($value, ',')) {
            $value = str_replace(['.', ','], ['', '.'], $value);
        } elseif (preg_match('/^[1-9]\d{0,2}(\.\d{3})+$/', $value) === 1) {
            $value = str_replace('.', '', $value);
        }

        return preg_match('/^\d+(\.\d{1,3})?$/', $value) === 1 ? (float) $value : null;
    }
}
