# 🪶 Foodpecker

**Hamstern Pro**
> Eine Open-Source-Plattform für kollektive Sammelbestellungen direkt beim Hersteller.

---

## Was ist Foodpecker?

Foodpecker hilft Freundesgruppen, Lebensmittel und Grundversorgungsgüter (Reis, Mais, Nudeln, Senf, …) gemeinsam in großen Mengen direkt beim Hersteller zu bestellen. Durch das Bündeln der Mengen werden Großgebinde- und Palettenpreise erreichbar. Gut für große Speisekammern.

Der Name ist ein Wortspiel mit dem englischen *Woodpecker*, genauer dem **[Eichelspecht](https://www.youtube.com/watch?v=3CWGne2eGf4)** (*Acorn Woodpecker*): Gemeinsam mit seinem Schwarm lagert er tausende Eicheln in einem Speicherbaum ein und wacht über sie. Genauso beschafft und verwaltet eine Foodpecker-Gruppe ihre Vorräte kollektiv.

## Grundwerte

- **Zusammenarbeit** — Jeder kann Vorschläge machen und mitgestalten. Entscheidungen sind transparent und für alle sichtbar.
- **Fairness** — Niemand wird zu Mengen gezwungen, die er nicht möchte. Verpackungsbeschränkungen werden gemeinsam gelöst.
- **Flexibilität** — Zeitpläne lassen sich verschieben, Rollen mit Zustimmung übergeben. Das System passt sich an reale Gruppen an.
- **Vertrauen** — Nur für Freunde gedacht! Konflikte werden persönlich geklärt; die Plattform ist nur ein Hilfsmittel und Excel-Ersatz.

## Kernfunktionen

- **Multi-Tenancy** — Mehrere Gruppen nutzen eine Plattform, jede in ihrem eigenen Raum. Hersteller und Produkte können für alle Gruppen freigegeben und gemeinsam gepflegt werden; echte Bestellpreise fließen als Richtwerte zurück in die Produktdaten.
- **Flexible Verpackungslogik** — Abwiegbare Großgebinde, Mengenstaffeln mit Preisvorteil, teilbare Paletten und nicht teilbare Packungen.
- **Kollaborative Bestellrunden** — Über einen oder mehrere Hersteller, mit definiertem Zeitplan (Einkauf → Verhandlung → Bestätigung → Zahlung → Bestellung → Lieferung → Abholung) und koordiniert von einem Lead.
- **Flexible Warenkörbe** — Pro Artikel entweder eine exakte Menge oder eine flexible Spanne („zwischen 1 und 3 kg") für faire Aufteilung.
- **Konsens-basierte Bestellung** — Lead und Teilnehmer schlagen Bestellversionen vor, alle stimmen pro Position mit Daumen hoch/runter ab. Aufgegeben wird nur eine einstimmig bestätigte Version.
- **Manuelle, editierbare Benachrichtigungen** — Das System erzeugt einen Änderungs-Entwurf, den der Lead vor dem Versand anpassen kann. Kein E-Mail-Spam.
- **Aktivitäten-Stream, Notizen & Historie** — Wer hat wann was geändert? Notizen zu Herstellern und Runden sowie vergangene Bestellungen mit eingefrorenen Preisen helfen bei der nächsten Runde.
- **Faires Finanzmodell** — Aufwandsentschädigung (in %) für den Lead, 1 % Plattformbeitrag an eine Foodpecker-Organisation (z.B. Verein, tbd).

Details im [Konzept](docs/concept.md), Ausblick in der [Vision](docs/vision.md).

## Status

🚧 **In Konzeption / früher Entwicklung.** Das Feature-Konzept steht weitgehend. Im Code gibt es bisher nur das Grundgerüst (Laravel + Filament mit Login, Registrierung und Passwort-Reset); Gruppen, Rollen, Hersteller, Produkte und Runden sind noch nicht umgesetzt. Achtung: Hier wird gevibecoded oder wie das heißt.

## Entwicklung

[Laravel](https://laravel.com) 13 mit [Filament](https://filamentphp.com) 5 als UI, Tests mit [Pest](https://pestphp.com). Voraussetzungen: PHP 8.3+, Composer, Node.js (aktuelle LTS).

```bash
composer setup   # Abhängigkeiten, .env, App-Key, SQLite-Datenbank, Frontend-Build
composer dev     # Server, Queue, Logs und Vite
composer test    # Tests
```

> **Hinweis:** Die Dev-Abhängigkeit `filament/blueprint` ist ein kostenpflichtiges Paket aus Filaments privatem Composer-Repository. Ohne Lizenz schlägt `composer install` fehl.

## Mitmachen

Beiträge, Ideen und Feedback sind willkommen! Da das Projekt noch in der frühen Phase ist:

1. Lies die [docs](docs/)
2. Öffne ein Issue, um Features oder Konzeptfragen zu diskutieren
3. Fork das Repo und stelle einen Pull Request für Code-Beiträge

## Lizenz

[GNU Affero General Public License v3](LICENSE) oder eine spätere Version.
