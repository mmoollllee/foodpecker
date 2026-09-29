<?php

namespace App\Filament\Resources\Rounds\Pages\Concerns;

use App\Models\CartItem;
use App\Models\OrderProposal;
use App\Models\ProposalItem;
use App\Services\Rounds\DeliveryCorrections;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;

/**
 * Differences between the final order and what arrived: the lead notes
 * per position what came, Foodpecker splits what is missing and works out
 * everybody's refund; the lead may decide per person who does without.
 */
trait InteractsWithDeliveryCorrections
{
    public function canCorrectDeliveries(): bool
    {
        return $this->canManage() && in_array($this->getRound()->phase, DeliveryCorrections::PHASES, true);
    }

    /**
     * The final order as the page loaded it.
     */
    public function finalOrder(): ?OrderProposal
    {
        return $this->getRound()->proposals->firstWhere('id', $this->getRound()->chosen_proposal_id);
    }

    public function recordDeliveryAction(): Action
    {
        return Action::make('recordDelivery')
            ->label(fn (array $arguments): string => $this->proposalItemFromArguments($arguments)?->hasDeliveryCorrection() ? 'Differenz ändern' : 'Differenz eintragen')
            ->icon(Heroicon::OutlinedExclamationTriangle)
            ->color('gray')
            ->link()
            ->size('xs')
            ->visible(fn (array $arguments): bool => $this->canCorrectDeliveries()
                && ($item = $this->proposalItemFromArguments($arguments)) !== null
                && (int) $item->proposal_id === (int) $this->getRound()->chosen_proposal_id)
            ->modalHeading(fn (array $arguments): string => 'Was kam an von „'.($this->proposalItemFromArguments($arguments)?->product?->name ?? '').'“?')
            ->modalDescription(fn (array $arguments): string => 'Bestellt: '.$this->orderedText($this->proposalItemFromArguments($arguments)).'. Was fehlt, geht zuerst vom Überhang ab, dann anteilig von allen — pro Person lässt es sich danach ändern.')
            ->modalWidth('md')
            ->modalSubmitActionLabel('Speichern')
            ->fillForm(fn (array $arguments): array => [
                'delivered' => CartItem::toInputString($this->proposalItemFromArguments($arguments)?->deliveredQuantity() ?? 0),
                'note' => $this->proposalItemFromArguments($arguments)?->delivery_note,
            ])
            ->schema(fn (array $arguments): array => [
                TextInput::make('delivered')
                    ->label('Angekommen')
                    ->suffix($this->proposalItemFromArguments($arguments)?->product?->unitLabel())
                    ->inputMode('decimal')
                    ->required(),
                Textarea::make('note')
                    ->label('Notiz (optional)')
                    ->placeholder('z. B. „falsche Sorte geliefert“ oder „kommt mit der nächsten Lieferung“')
                    ->rows(2)
                    ->maxLength(500),
            ])
            ->action(function (array $data, array $arguments): void {
                $item = $this->proposalItemFromArguments($arguments);
                $delivered = $this->parseQuantity((string) $data['delivered']);

                if ($item === null || $delivered === null) {
                    Notification::make()->title('Bitte eine Menge wie 2,5 eingeben.')->danger()->send();

                    return;
                }

                if ($this->attempt(fn () => app(DeliveryCorrections::class)->record($this->getRound(), $item, $delivered, $data['note'] ?? null, $this->currentUser()), 'Differenz nicht gespeichert')) {
                    Notification::make()->title('Gespeichert — die Erstattungen sind neu berechnet.')->success()->send();
                }
            });
    }

    /**
     * What one person actually gets of a position, typed into the list.
     */
    public function updateDeliveredFor(int $itemId, int $userId, string $value): void
    {
        $item = $this->proposalItemFromArguments(['item' => $itemId]);
        $delivered = $this->parseQuantity($value);

        if (! $this->canCorrectDeliveries() || $item === null) {
            return;
        }

        if ($delivered === null) {
            Notification::make()->title('Bitte eine Menge wie 3,5 eingeben.')->danger()->send();

            return;
        }

        $this->attempt(fn () => app(DeliveryCorrections::class)->setDeliveredFor($this->getRound(), $item, $userId, $delivered, $this->currentUser()), 'Menge nicht geändert');
    }

    private function orderedText(?ProposalItem $item): string
    {
        return $item === null ? '—' : CartItem::formatAmount($item->totalQuantity(), $item->product?->unitLabel()).' ('.$item->describePackages().')';
    }
}
