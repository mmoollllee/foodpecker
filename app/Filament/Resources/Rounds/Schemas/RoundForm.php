<?php

namespace App\Filament\Resources\Rounds\Schemas;

use App\Filament\Forms\Components\ProductPicker;
use App\Models\CartItem;
use App\Models\Group;
use App\Models\Product;
use App\Services\Estimates\PriceEstimator;
use App\Services\Money\Money;
use CodeWithKyrian\FilamentDateRange\Forms\Components\DateRangePicker;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;

/**
 * Fields of a round, shared by the creation wizard and "Eckdaten bearbeiten".
 *
 * Bewusst _ohne_ phase-Feld — die Phase wird über die dedizierten Actions
 * "Bestellrunde starten" bzw. "Weiter zu …" verwaltet, nicht hier.
 */
class RoundForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Eckdaten')
                ->description('Den Lead wechselst du über „Weitere Aktionen → Lead-Rolle übergeben“ — mit Zustimmung der neuen Person.')
                ->schema([
                    ...static::basicsFields(),
                    static::financeFieldset(),
                ]),
            Section::make('Sortiment')
                ->description('Welche Produkte sind in dieser Runde bestellbar? Leer lassen = alle für die Gruppe sichtbaren Produkte.')
                ->schema([static::productSelectionField()])
                ->collapsed()
                ->collapsible(),
            Section::make('Zeitplan')
                ->schema(static::scheduleFields())
                ->columns(2)
                ->collapsible(),
            Section::make('Abholung')
                ->schema(static::pickupFields())
                ->columns(2)
                ->collapsible(),
        ]);
    }

    /**
     * Four short steps, so the wizard header shows all of them. The
     * finances belong to the basics: the lead fee is set when the round opens.
     *
     * @return array<int, Step>
     */
    public static function wizardSteps(): array
    {
        return [
            Step::make('Eckdaten')
                ->icon(Heroicon::OutlinedSparkles)
                ->schema([
                    ...static::basicsFields(),
                    static::financeFieldset(),
                ]),
            Step::make('Sortiment')
                ->icon(Heroicon::OutlinedShoppingCart)
                ->schema([static::productSelectionField()]),
            Step::make('Zeitplan')
                ->icon(Heroicon::OutlinedCalendarDays)
                ->schema(static::scheduleFields())
                ->columns(2),
            Step::make('Abholung')
                ->icon(Heroicon::OutlinedTruck)
                ->schema(static::pickupFields())
                ->columns(2),
        ];
    }

    /**
     * @return array<int, mixed>
     */
    public static function basicsFields(): array
    {
        return [
            TextInput::make('title')
                ->label('Titel der Runde')
                ->placeholder('z. B. „Frühjahr-Bestellung 2026“')
                ->required()
                ->maxLength(255)
                ->helperText('Wie soll diese Bestellrunde heißen? Das sehen alle Teilnehmer.'),
            Textarea::make('description')
                ->label('Beschreibung (optional)')
                ->placeholder('Worauf wollen wir uns dieses Mal konzentrieren? Was ist diesmal anders?')
                ->rows(3)
                ->maxLength(2000)
                ->columnSpanFull(),
            TextInput::make('quantity_tolerance_percent')
                ->label('Mengen anpassen, damit Gebinde aufgehen')
                ->integer()
                ->minValue(0)
                ->maxValue(50)
                ->default(0)
                ->suffix('%')
                ->required()
                ->helperText('Um so viel Prozent dürfen exakte Wünsche nach oben oder unten wandern, wenn sonst ein Gebinde nicht aufgeht — z. B. 20. Bei 0 bleibt jede exakte Menge genau so.'),
        ];
    }

    /**
     * The catalog of the cart, to tick what the round sells.
     */
    public static function productSelectionField(): ProductPicker
    {
        return ProductPicker::make('available_products')
            ->label('Bestellbare Produkte')
            ->relationship('availableProducts', 'name')
            ->products(fn (): Collection => static::selectableProducts())
            ->descriptions(fn (): array => static::selectableProducts()
                ->mapWithKeys(fn (Product $product): array => [$product->id => static::nextRoundHint($product)])
                ->filter()
                ->all())
            ->supplierDescriptions(fn (): array => static::nextRoundSupplierHints())
            ->helperText('Leer = alle für die Gruppe sichtbaren Produkte sind bestellbar. Die Auswahl lässt sich später jederzeit anpassen. Was in den Warenkörben liegt und nicht im Sortiment ist, bleibt für die nächste Runde.')
            ->columnSpanFull();
    }

    /**
     * @return array<int, mixed>
     */
    public static function scheduleFields(): array
    {
        return [
            DateRangePicker::make('shopping_deadline')
                ->label('Ende Einkaufsphase')
                ->singleDate()
                ->displayFormat('d.m.Y')
                ->default(fn () => now()->addDays(14)->startOfDay())
                ->helperText('Bis wann sollen alle ihre Warenkörbe befüllt haben? Typisch: ca. 2 Wochen.'),
            DateRangePicker::make('negotiation_deadline')
                ->label('Ende Anpassungsphase')
                ->singleDate()
                ->displayFormat('d.m.Y')
                ->default(fn () => now()->addDays(21)->startOfDay())
                ->afterOrEqual('shopping_deadline')
                ->helperText('Bis dahin holt der Lead Preise und Versandkosten bei den Lieferanten ein. Typisch: ca. 5 Werktage.'),
            DateRangePicker::make('finalization_deadline')
                ->label('Ende Bestätigungsphase')
                ->singleDate()
                ->displayFormat('d.m.Y')
                ->default(fn () => now()->addDays(28)->startOfDay())
                ->afterOrEqual('negotiation_deadline')
                ->helperText('Bis dahin müssen alle Beteiligten dem finalen Vorschlag zugestimmt haben.'),
            DateRangePicker::make('payment_deadline')
                ->label('Ende Zahlungsphase')
                ->singleDate()
                ->displayFormat('d.m.Y')
                ->default(fn () => now()->addDays(35)->startOfDay())
                ->afterOrEqual('finalization_deadline')
                ->helperText('Bis dahin überweisen alle ihren Anteil an den Lead — außerhalb der Plattform.'),
            DateRangePicker::make('expected_delivery')
                ->label('Voraussichtliche Lieferung')
                ->singleDate()
                ->displayFormat('d.m.Y')
                ->default(fn () => now()->addDays(56)->startOfDay())
                ->helperText('Wann sollte die Ware beim Lead eintreffen? Grob geschätzt reicht.'),
        ];
    }

    /**
     * @return array<int, mixed>
     */
    public static function pickupFields(): array
    {
        return [
            Textarea::make('pickup_location')
                ->label('Abholort')
                ->required()
                ->rows(2)
                ->placeholder("Straße, Hausnummer, PLZ Ort\nHinweis (z. B. Klingelschild, Tor-Code)")
                ->helperText('Wo holen die Teilnehmer ihre Ware ab? Adresse und ggf. Hinweise zum Hineinkommen.')
                ->columnSpanFull(),
            Textarea::make('delivery_address')
                ->label('Lieferadresse (optional)')
                ->rows(2)
                ->placeholder("Name\nStraße, Hausnummer, PLZ Ort")
                ->helperText('Nur, wenn die Lieferanten woanders hin liefern als zum Abholort — sonst steht der Abholort in der Bestellung.')
                ->columnSpanFull(),
            TextInput::make('max_participants')
                ->label('Maximale Teilnehmerzahl (optional)')
                ->integer()
                ->minValue(2)
                ->maxValue(100)
                ->placeholder('z. B. 8')
                ->helperText('Falls der Abholort begrenzt ist. Leer lassen = unbegrenzt.'),
            Repeater::make('pickupDates')
                ->relationship()
                ->label('Abholtermine')
                ->mutateRelationshipDataBeforeFillUsing(fn (array $data): array => [
                    ...$data,
                    'window' => ['start' => $data['scheduled_at'] ?? null, 'end' => $data['ends_at'] ?? null],
                ])
                ->mutateRelationshipDataBeforeCreateUsing(fn (array $data): array => static::pickupWindowToColumns($data))
                ->mutateRelationshipDataBeforeSaveUsing(fn (array $data): array => static::pickupWindowToColumns($data))
                ->schema([
                    DateRangePicker::make('window')
                        ->label('Zeitfenster')
                        ->required()
                        ->withTime()
                        ->displayFormat('d.m.Y H:i')
                        ->startPlaceholder('Von')
                        ->endPlaceholder('Bis'),
                    TextInput::make('location')
                        ->label('Spezifischer Ort (optional)')
                        ->placeholder('Falls abweichend vom Hauptort')
                        ->maxLength(255),
                    TextInput::make('notes')
                        ->label('Hinweis (optional)')
                        ->placeholder('z. B. „nur Samstags“')
                        ->maxLength(255),
                ])
                ->columns(3)
                ->columnSpanFull()
                ->defaultItems(0)
                ->addActionLabel('Abholtermin hinzufügen')
                ->helperText('1–3 Termine, zu denen Teilnehmer abholen können. Leg sie fest, sobald der Liefertermin absehbar ist — spätestens bevor die Abholung beginnt.'),
        ];
    }

    /**
     * The picked time window goes into the start and end columns.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function pickupWindowToColumns(array $data): array
    {
        $window = $data['window'] ?? [];
        unset($data['window']);

        return [
            ...$data,
            'scheduled_at' => $window['start'] ?? null,
            'ends_at' => $window['end'] ?? null,
        ];
    }

    /**
     * What the round costs on top of the goods.
     */
    public static function financeFieldset(): Fieldset
    {
        return Fieldset::make('Finanzen')
            ->schema(static::financeFields())
            ->columns(2)
            ->columnSpanFull();
    }

    /**
     * @return array<int, mixed>
     */
    public static function financeFields(): array
    {
        return [
            TextInput::make('lead_fee_percent')
                ->label('Aufwandsentschädigung für den Lead')
                ->numeric()
                ->step(0.01)
                ->minValue(0)
                ->maxValue(50)
                ->suffix('% der Bestellsumme')
                ->default(2.5)
                ->required()
                ->helperText('Bekommt der Lead fürs Koordinieren der Runde. Wandert mit, falls der Lead-Status während der Runde übergeben wird. Typisch: 0–5 %.'),
            TextInput::make('platform_fee_percent')
                ->label('Beitrag an den Foodpecker-Verein')
                ->numeric()
                ->step(0.01)
                ->minValue(0)
                ->maxValue(10)
                ->suffix('% der Bestellsumme')
                ->default(fn (): float => (float) config('foodpecker.platform_fee_percent', 1.0))
                ->required()
                ->helperText('Finanziert Betrieb und Weiterentwicklung der Plattform.'),
        ];
    }

    /**
     * What the carts for the next round hold of a product, e.g.
     * "In den Warenkörben: 18 kg von 4 Personen".
     */
    private static function nextRoundHint(Product $product): ?string
    {
        $wishes = static::nextRoundWishes()->get($product->id);

        if ($wishes === null) {
            return null;
        }

        $people = $wishes->pluck('user_id')->unique()->count();

        return sprintf(
            'In den Warenkörben: %s von %s',
            CartItem::formatRange($wishes->sum(fn (CartItem $item): float => $item->effectiveMin()), $wishes->sum(fn (CartItem $item): float => $item->effectiveMax()), $product->unitLabel()),
            $people === 1 ? '1 Person' : $people.' Personen',
        );
    }

    /**
     * What the carts for the next round hold per supplier among the products
     * to pick from, e.g. "In den Warenkörben: 3 Produkte von 4 Personen ·
     * ≈ 84,20 €" — the goods the group would order with today's list prices.
     *
     * @return array<int, string> Keyed by supplier id.
     */
    private static function nextRoundSupplierHints(): array
    {
        $group = static::currentGroup();
        $products = static::selectableProducts()->keyBy('id');
        $wishes = static::nextRoundWishes()->filter(fn (Collection $items, int $productId): bool => $products->has($productId));

        if ($group === null || $wishes->isEmpty()) {
            return [];
        }

        $estimate = app(PriceEstimator::class)->estimateNextRound($group);

        return $wishes
            ->groupBy(fn (Collection $items, int $productId): int => (int) $products->get($productId)->supplier_id, preserveKeys: true)
            ->map(function (Collection $bySupplier) use ($estimate): string {
                $people = $bySupplier->flatten(1)->pluck('user_id')->unique()->count();
                $goodsCents = $bySupplier->keys()->sum(fn (int $productId): int => $estimate->forProduct($productId)?->distribution->totalPriceCents() ?? 0);

                return sprintf(
                    'In den Warenkörben: %s von %s',
                    $bySupplier->count() === 1 ? '1 Produkt' : $bySupplier->count().' Produkte',
                    $people === 1 ? '1 Person' : $people.' Personen',
                ).($goodsCents > 0 ? ' · ≈ '.Money::format($goodsCents) : '');
            })
            ->all();
    }

    /**
     * The wishes for the next round, by product.
     *
     * @return Collection<int, Collection<int, CartItem>>
     */
    private static function nextRoundWishes(): Collection
    {
        return once(fn () => static::currentGroup()?->nextRoundItems()->get()->groupBy('product_id') ?? collect());
    }

    private static function currentGroup(): ?Group
    {
        $tenant = Filament::getTenant();

        return $tenant instanceof Group ? $tenant : null;
    }

    /**
     * @return Collection<int, Product>
     */
    private static function selectableProducts(): Collection
    {
        return once(fn () => Product::visibleTo(static::currentGroup())
            ->with(['supplier', 'priceTiers'])
            ->orderBy('name')
            ->get());
    }
}
