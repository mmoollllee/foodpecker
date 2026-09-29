<?php

namespace App\Filament\Resources\Products\Pages;

use App\Filament\Concerns\InteractsWithNotesAndDocuments;
use App\Filament\Forms\Components\MoneyInput;
use App\Filament\Resources\Products\ProductResource;
use App\Filament\Resources\Products\Schemas\ProductForm;
use App\Models\Group;
use App\Models\PriceTier;
use App\Models\Product;
use App\Services\Groups\GroupPackages;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class ViewProduct extends ViewRecord
{
    use InteractsWithNotesAndDocuments;

    protected static string $resource = ProductResource::class;

    public function getTitle(): string|Htmlable
    {
        return $this->getRecord()->name;
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->ownPackagesAction(),
            EditAction::make()
                ->label('Bearbeiten')
                ->modalWidth('6xl')
                ->mutateDataUsing(fn (array $data, Product $record): array => ProductForm::prepareForSave($data, $record->group_id)),
        ];
    }

    /**
     * Sizes the group arranged with the supplier — e.g. 2,5 kg bags — which
     * only it can order. Also for products another group maintains.
     */
    public function ownPackagesAction(): Action
    {
        return Action::make('ownPackages')
            ->label('Eigene Gebinde')
            ->icon(Heroicon::OutlinedSquaresPlus)
            ->color('gray')
            ->visible(fn (): bool => $this->tenant() !== null && (bool) auth()->user()?->canInGroup($this->tenant(), 'product:packages'))
            ->modalHeading(fn (Product $record): string => 'Eigene Gebinde: '.$record->name)
            ->modalDescription('Gebindegrößen, die eure Gruppe mit dem Lieferanten abgesprochen hat — z. B. „2,5 kg abgepackt“. Nur eure Gruppe sieht und bestellt sie; der Katalog bleibt für alle gleich.')
            ->modalWidth('4xl')
            ->modalSubmitActionLabel('Speichern')
            ->fillForm(fn (Product $record): array => [
                'packages' => app(GroupPackages::class)->for($record, $this->tenant())
                    ->map(fn (PriceTier $tier): array => $tier->only(['id', 'label', 'package_amount', 'price_cents', 'article_number', 'min_order_packages']))
                    ->all(),
            ])
            ->schema(fn (Product $record): array => [
                Repeater::make('packages')
                    ->hiddenLabel()
                    ->schema([
                        Hidden::make('id'),
                        TextInput::make('label')
                            ->label('Bezeichnung')
                            ->placeholder('z. B. „2,5 kg abgepackt“')
                            ->required()
                            ->maxLength(255)
                            ->columnSpan(2),
                        TextInput::make('package_amount')
                            ->label('Inhalt')
                            ->numeric()
                            ->required()
                            ->step(0.001)
                            ->minValue(0.001)
                            ->suffix($record->unitLabel()),
                        MoneyInput::make('price_cents')
                            ->label('Preis pro Gebinde')
                            ->required(),
                        TextInput::make('article_number')
                            ->label('Artikelnummer (optional)')
                            ->maxLength(64),
                        TextInput::make('min_order_packages')
                            ->label('Mindestbestellmenge')
                            ->integer()
                            ->minValue(1)
                            ->default(1)
                            ->suffix('Gebinde'),
                    ])
                    ->columns(3)
                    ->defaultItems(0)
                    ->addActionLabel('Gebinde hinzufügen'),
            ])
            ->action(function (array $data, Product $record): void {
                try {
                    app(GroupPackages::class)->save($record, $this->tenant(), auth()->user(), $data['packages'] ?? []);
                } catch (ValidationException $exception) {
                    Notification::make()->title('Nicht gespeichert')->body(collect($exception->errors())->flatten()->first())->danger()->send();

                    return;
                }

                $record->unsetRelation('groupPriceTiers');

                Notification::make()->title('Gespeichert.')->success()->send();
            });
    }

    private function tenant(): ?Group
    {
        $tenant = Filament::getTenant();

        return $tenant instanceof Group ? $tenant : null;
    }

    public function infolist(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                View::make('filament.catalog.product-card'),
                Section::make('Tatsächlich bezahlte Preise')
                    ->description('Aus abgeschlossenen Bestellungen — bei geteilten Produkten auch aus anderen Gruppen.')
                    ->schema([View::make('filament.catalog.price-history')])
                    ->collapsible(),
                View::make('filament.partials.notes-and-documents')
                    ->viewData(['notesDescription' => 'Erfahrungen mit dem Produkt — z. B. „Diesmal etwas hart, lieber länger kochen“.']),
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
