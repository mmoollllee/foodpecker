<?php

namespace App\Filament\Resources\Suppliers\Pages;

use App\Filament\Concerns\InteractsWithNotesAndDocuments;
use App\Filament\Resources\Suppliers\SupplierResource;
use App\Models\Group;
use App\Models\Supplier;
use App\Models\SupplierAccount;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;

class ViewSupplier extends ViewRecord
{
    use InteractsWithNotesAndDocuments;

    protected static string $resource = SupplierResource::class;

    public function getTitle(): string|Htmlable
    {
        return $this->getRecord()->name;
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->accountAction(),
            EditAction::make()
                ->label('Bearbeiten')
                ->modalWidth('4xl')
                ->mutateDataUsing(fn (array $data, Supplier $record): array => [
                    ...$data,
                    'group_id' => $record->group_id ?? Filament::getTenant()?->getKey(),
                ]),
        ];
    }

    public function infolist(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Section::make('Lieferant')
                    ->schema([
                        TextEntry::make('visibility')->label('Sichtbarkeit')->badge(),
                        TextEntry::make('group.name')->label('Gehört zu')->placeholder('—'),
                        TextEntry::make('website')->label('Website')->url(fn (?string $state): ?string => $state)->openUrlInNewTab()->placeholder('—'),
                        TextEntry::make('contact_email')->label('E-Mail')->url(fn (?string $state): ?string => filled($state) ? 'mailto:'.$state : null)->copyable()->placeholder('—'),
                        TextEntry::make('contact_phone')->label('Telefon')->url(fn (Supplier $record): ?string => $record->telephoneUri())->placeholder('—'),
                        TextEntry::make('address')->label('Adresse')->placeholder('—'),
                        TextEntry::make('shipping_notes')->label('Versandhinweise')->placeholder('—')->columnSpanFull(),
                        TextEntry::make('description')->label('Beschreibung')->placeholder('—')->columnSpanFull(),
                    ])
                    ->columns(2),
                Section::make('Für unsere Gruppe')
                    ->description('Steht in jeder Anfrage und Bestellung an den Lieferanten.')
                    ->schema([
                        TextEntry::make('customer_number')
                            ->label('Unsere Kundennummer')
                            ->state(fn (Supplier $record): ?string => $this->account($record)?->customer_number)
                            ->placeholder('—'),
                        TextEntry::make('self_pickup')
                            ->label('Die Ware kommt')
                            ->state(fn (Supplier $record): string => $this->account($record)?->self_pickup ? 'Wir holen sie beim Lieferanten ab' : 'Der Lieferant liefert'),
                    ])
                    ->columns(2),
            ]);
    }

    /**
     * What the group has with the supplier — also for suppliers another
     * group looks after.
     */
    public function accountAction(): Action
    {
        return Action::make('editAccount')
            ->label('Kundennummer & Abholung')
            ->icon(Heroicon::OutlinedIdentification)
            ->color('gray')
            ->visible(fn (): bool => (bool) auth()->user()?->canInGroup($this->tenant(), 'supplier:account'))
            ->modalWidth('lg')
            ->modalSubmitActionLabel('Speichern')
            ->fillForm(fn (Supplier $record): array => [
                'customer_number' => $this->account($record)?->customer_number,
                'self_pickup' => (bool) $this->account($record)?->self_pickup,
            ])
            ->schema([
                TextInput::make('customer_number')
                    ->label('Unsere Kundennummer')
                    ->maxLength(64)
                    ->helperText('Steht dann in jeder Preisanfrage und Bestellung.'),
                Toggle::make('self_pickup')
                    ->label('Wir holen die Ware beim Lieferanten ab')
                    ->helperText('Die Mails fragen dann, wann die Ware bereitsteht, statt eine Lieferadresse zu nennen.'),
            ])
            ->action(function (array $data, Supplier $record): void {
                SupplierAccount::updateOrCreate(
                    ['group_id' => $this->tenant()?->getKey(), 'supplier_id' => $record->id],
                    ['customer_number' => filled($data['customer_number'] ?? null) ? trim($data['customer_number']) : null, 'self_pickup' => (bool) ($data['self_pickup'] ?? false)],
                );

                $record->unsetRelation('accounts');

                Notification::make()->title('Gespeichert.')->success()->send();
            });
    }

    private function account(Supplier $record): ?SupplierAccount
    {
        return $record->accountFor($this->tenant());
    }

    private function tenant(): ?Group
    {
        $tenant = Filament::getTenant();

        return $tenant instanceof Group ? $tenant : null;
    }

    /**
     * Lists the products right below the supplier, before notes and history.
     */
    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                $this->getInfolistContentComponent(),
                $this->getRelationManagersContentComponent(),
                View::make('filament.partials.notes-and-documents')
                    ->viewData(['notesDescription' => 'Erfahrungen mit dem Lieferanten — z. B. „Nächstes Mal früher anfragen, war im November knapp“.']),
                Section::make('Verlauf')
                    ->schema([View::make('filament.catalog.activities')]),
            ]);
    }

    protected function annotatedRecord(): Model
    {
        return $this->getRecord();
    }

    protected function refreshAnnotations(): void
    {
        $this->getRecord()->refresh();
    }
}
