<?php

namespace App\Filament\Resources\Rounds\Pages;

use App\Enums\RoundPhase;
use App\Filament\Resources\Rounds\RoundResource;
use App\Filament\Resources\Rounds\Schemas\RoundForm;
use App\Models\Group;
use App\Models\Product;
use App\Models\Round;
use App\Models\RoundParticipant;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Filament\Resources\Pages\CreateRecord\Concerns\HasWizard;
use Livewire\Attributes\Url;

class CreateRound extends CreateRecord
{
    use HasWizard;

    protected static string $resource = RoundResource::class;

    /**
     * Started from the carts for the next round ("Runde damit anlegen"):
     * their products are preselected.
     */
    #[Url(as: 'aus_warenkoerben')]
    public bool $fromCarts = false;

    public function getTitle(): string
    {
        return 'Neue Bestellrunde starten';
    }

    public function getSubheading(): ?string
    {
        $group = Filament::getTenant();
        $running = $group instanceof Group ? $group->runningRound() : null;
        $fromCarts = $this->fromCarts ? ' Im Sortiment ist vorausgewählt, was in den Warenkörben für die nächste Runde liegt — beim Start kommt es in diese Runde.' : '';

        if ($running !== null) {
            return "Gerade läuft „{$running->title}“ — du kannst die nächste Runde schon vorbereiten und startest sie, sobald diese abgeschlossen ist.".$fromCarts;
        }

        return 'In vier Schritten zur neuen Runde — du bist ihr Lead. Alle Angaben sind später noch änderbar.'.$fromCarts;
    }

    /**
     * Preselects the products in the carts for the next round, as far as
     * the group may still order them.
     */
    protected function afterFill(): void
    {
        $group = Filament::getTenant();

        if (! $this->fromCarts || ! $group instanceof Group) {
            return;
        }

        $this->data['available_products'] = Product::visibleTo($group)
            ->whereIn('products.id', $group->nextRoundItems()->select('product_id'))
            ->orderBy('name')
            ->pluck('products.id')
            ->map(fn ($id): string => (string) $id)
            ->all();
    }

    public function hasSkippableSteps(): bool
    {
        return true;
    }

    protected function getSteps(): array
    {
        return RoundForm::wizardSteps();
    }

    /**
     * The creator is the initial lead; handing over needs the consent of
     * the new lead and happens on the round page.
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['lead_user_id'] = auth()->id();
        $data['phase'] = RoundPhase::Draft->value;
        $data['phase_changed_at'] = now();

        return $data;
    }

    protected function afterCreate(): void
    {
        /** @var Round $round */
        $round = $this->record;

        // The lead takes part in their own round.
        RoundParticipant::firstOrCreate([
            'round_id' => $round->id,
            'user_id' => $round->lead_user_id,
        ]);

        $round->logActivity('created', ['title' => $round->title]);
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->record]);
    }
}
