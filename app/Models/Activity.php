<?php

namespace App\Models;

use App\Enums\GroupRole;
use App\Enums\RoundPhase;
use App\Services\Money\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class Activity extends Model
{
    protected $fillable = [
        'group_id',
        'user_id',
        'subject_type',
        'subject_id',
        'action',
        'properties',
    ];

    protected function casts(): array
    {
        return [
            'properties' => 'array',
        ];
    }

    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }

    /**
     * Human readable sentence for the activity stream and notification
     * drafts, e.g. "Marie: Phase Einkauf → Anpassung".
     */
    public function describe(): string
    {
        return $this->actor().': '.$this->describeAction();
    }

    /**
     * Who did it — the system when nobody was logged in.
     */
    public function actor(): string
    {
        return $this->user?->first_name ?? 'System';
    }

    /**
     * @param  array<int, string>  $fields
     */
    private function fieldLabels(array $fields): string
    {
        $labels = [
            'name' => 'Name',
            'visibility' => 'Sichtbarkeit',
            'description' => 'Beschreibung',
            'portion_size' => 'Portionsgröße',
            // Fields products had before package sizes could be combined.
            'estimated_price_cents' => 'Richtwert',
            'packaging_strategy' => 'Verpackung',
            'unit' => 'Einheit',
            'category' => 'Kategorie',
            'supplier_id' => 'Lieferant',
            // Before suppliers were called manufacturers.
            'manufacturer_id' => 'Lieferant',
            'image_path' => 'Bild',
            'slug' => 'URL-Kürzel',
            'website' => 'Website',
            'contact_email' => 'E-Mail',
            'contact_phone' => 'Telefon',
            'address' => 'Adresse',
            'shipping_notes' => 'Versandhinweise',
            'group_id' => 'Eigentümer-Gruppe',
        ];

        return collect($fields)->map(fn (string $field): string => $labels[$field] ?? $field)->implode(', ');
    }

    public function describeAction(): string
    {
        $properties = $this->properties ?? [];
        $title = isset($properties['title']) ? '„'.$properties['title'].'“' : null;
        $reason = filled($properties['reason'] ?? null) ? ' (Grund: '.$properties['reason'].')' : '';

        return match ($this->action) {
            'created' => match ($this->subject_type) {
                OrderProposal::class => 'Vorschlag '.($title ?? '').' erstellt',
                Round::class => 'Runde '.($title ?? '').' angelegt',
                Supplier::class => 'Lieferant '.($title ?? '').' angelegt',
                Product::class => 'Produkt '.($title ?? '').' angelegt',
                Group::class => 'Gruppe '.($title ?? '').' gegründet',
                default => 'angelegt',
            },
            'updated' => $this->subject_type === Round::class
                ? 'Eckdaten der Runde aktualisiert'
                : 'Geändert: '.$this->fieldLabels($properties['fields'] ?? []),
            'archived' => 'archiviert',
            'ownership_released' => 'Die Gruppe „'.($properties['group'] ?? '?').'“ wurde aufgelöst — der Eintrag gehört jetzt allen Gruppen',
            'restored' => 'wiederhergestellt',
            'tier_changed' => sprintf(
                'Preisstaffel „%s“ %s%s',
                $properties['label'] ?? '?',
                match ($properties['change'] ?? null) {
                    'added' => 'hinzugefügt',
                    'removed' => 'entfernt',
                    default => 'geändert',
                },
                isset($properties['price_cents']) && ($properties['change'] ?? null) !== 'removed' ? ' ('.Money::format((int) $properties['price_cents']).')' : '',
            ),
            'attachment_added' => 'Dokument hochgeladen: '.implode(', ', $properties['names'] ?? []),
            'supplier_inquired' => 'Preise bei „'.($properties['supplier'] ?? '?').'“ angefragt',
            'supplier_responded' => 'Rückmeldung von „'.($properties['supplier'] ?? '?').'“ eingetragen',
            'supplier_ordered' => 'Bei „'.($properties['supplier'] ?? '?').'“ bestellt',
            'supplier_delivered' => 'Lieferung von „'.($properties['supplier'] ?? '?').'“ ist angekommen',
            'catalog_prices_adopted' => ($properties['count'] ?? 0).' bestätigte Preise ins Sortiment übernommen',
            'cart_items_carried_over' => ($properties['count'] ?? 0) === 1
                ? '1 Artikel aus den Warenkörben für die nächste Runde übernommen'
                : ($properties['count'] ?? 0).' Artikel aus den Warenkörben für die nächste Runde übernommen',
            'cart_items_returned' => ($properties['count'] ?? 0) === 1
                ? '1 nicht bestellter Wunsch zurück in den Warenkorb für die nächste Runde'
                : ($properties['count'] ?? 0).' nicht bestellte Wünsche zurück in die Warenkörbe für die nächste Runde',
            'phase_changed' => sprintf(
                'Phase %s → %s%s',
                RoundPhase::tryFrom($properties['from'] ?? '')?->getLabel() ?? '?',
                RoundPhase::tryFrom($properties['to'] ?? '')?->getLabel() ?? '?',
                $reason,
            ),
            'proposal_published' => 'Vorschlag '.($title ?? '').' zur Abstimmung freigegeben',
            'proposal_withdrawn' => 'Vorschlag '.($title ?? '').' zurückgezogen'.$reason,
            'proposal_chosen' => 'Vorschlag '.($title ?? '').' als finale Bestellung gewählt',
            'participant_excluded' => ($properties['name'] ?? 'Jemand').' aus der Bestellung ausgeschlossen'.$reason,
            'participant_readmitted' => ($properties['name'] ?? 'Jemand').' wieder in die Bestellung aufgenommen',
            'lead_handover_requested' => 'Lead-Übergabe an '.($properties['to'] ?? '?').' angefragt',
            'lead_handed_over' => 'Lead-Rolle von '.($properties['from'] ?? '?').' an '.($properties['to'] ?? '?').' übergeben',
            'lead_handover_declined' => ($properties['to'] ?? 'Jemand').' hat die Lead-Übergabe abgelehnt',
            'lead_handover_cancelled' => 'Lead-Übergabe an '.($properties['to'] ?? '?').' zurückgezogen',
            'owner_transfer_requested' => 'Owner-Übergabe an '.($properties['to'] ?? '?').' angefragt',
            'owner_transferred' => 'Owner-Rolle von '.($properties['from'] ?? '?').' an '.($properties['to'] ?? '?').' übergeben',
            'owner_transfer_declined' => ($properties['to'] ?? 'Jemand').' hat die Owner-Übergabe abgelehnt',
            'owner_transfer_cancelled' => 'Owner-Übergabe an '.($properties['to'] ?? '?').' zurückgezogen',
            'member_joined' => 'der Gruppe als '.(GroupRole::tryFrom($properties['role'] ?? '')?->getLabel() ?? 'Mitglied').' beigetreten',
            'member_left' => 'hat die Gruppe verlassen',
            'member_removed' => ($properties['name'] ?? 'Jemand').' aus der Gruppe entfernt',
            'role_changed' => sprintf(
                'Rolle von %s: %s → %s',
                $properties['name'] ?? '?',
                GroupRole::tryFrom($properties['from'] ?? '')?->getLabel() ?? '?',
                GroupRole::tryFrom($properties['to'] ?? '')?->getLabel() ?? '?',
            ),
            'invitation_withdrawn' => 'Einladung an '.($properties['email'] ?? '?').' zurückgezogen',
            'invited' => ($properties['email'] ?? 'Jemand').' als '.(GroupRole::tryFrom($properties['role'] ?? '')?->getLabel() ?? 'Mitglied').' eingeladen',
            'note_added' => 'Notiz geschrieben',
            'payment_marked' => 'Zahlung von '.($properties['name'] ?? '?').' als „'.($properties['status'] ?? '?').'“ markiert',
            'pickup_marked' => ($properties['name'] ?? 'Jemand').' hat abgeholt',
            'share_adjusted' => sprintf('%s nimmt %s: %s', $properties['name'] ?? 'Jemand', $properties['product'] ?? '?', $properties['quantity'] ?? '?'),
            'share_adjustment_withdrawn' => ($properties['name'] ?? 'Jemand').' hat die eigene Anpassung bei '.($properties['product'] ?? '?').' zurückgenommen',
            'product_dropped' => ($properties['product'] ?? 'Ein Produkt').' im Entwurf gestrichen',
            'product_restored' => ($properties['product'] ?? 'Ein Produkt').' wieder in den Entwurf aufgenommen',
            'product_added' => ($properties['product'] ?? 'Ein Produkt').' für '.($properties['name'] ?? '?').' in den Entwurf aufgenommen',
            'delivery_corrected' => sprintf('Lieferdifferenz bei %s: %s angekommen', $properties['product'] ?? '?', $properties['delivered'] ?? '?'),
            'delivery_correction_cleared' => ($properties['product'] ?? 'Ein Produkt').' ist vollständig angekommen',
            'refund_paid' => 'Erstattung an '.($properties['name'] ?? '?').' ausgezahlt',
            default => $this->action,
        };
    }
}
