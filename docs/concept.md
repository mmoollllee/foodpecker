# Foodpecker — Konzept

Fachliches Konzept der Plattform. Überblick und Grundwerte stehen in der [README](../README.md), der langfristige Ausblick in der [Vision](vision.md).

## Architektur

Das System ist Multi-Tenant aufgebaut: Verschiedene Gruppen (Tenants) nutzen eine gemeinsame Plattform, haben aber eigene isolierte Räume. Hersteller und Produkte **können** gruppenübergreifend geteilt werden, müssen es aber nicht.

## Rollen und Berechtigungen

Es gibt drei Rollen pro Gruppe:

- **Owner**: Ersteller der Gruppe. Hat alle Berechtigungen, kann die Gruppe löschen und als Einziger Mitglieder aus der Gruppe entfernen. Austreten kann jeder; tritt der Owner aus, wird automatisch das dienstälteste Mitglied Owner.
- **Moderator**: Kann Produkte und Hersteller erstellen und bearbeiten, Runden starten, neue Teilnehmer einladen und deren Rollen zuweisen.
- **Participant**: Kann einkaufen und Warenkörbe füllen. Hat keine Verwaltungsrechte.

Alle Mitglieder können sehen, was andere in ihren Warenkörben haben — volle Transparenz innerhalb der Gruppe. Pro Runde kommt die Rolle des [Leads](#runden-lead) hinzu.

## Hersteller und Produkte

### Hersteller

Hersteller können von allen Moderatoren angelegt werden, inkl. Hinweisen zu Versandkosten. Je Hersteller kann entschieden werden, ob dieser für andere Gruppen freigegeben wird oder nicht:

- **Privat**: Hersteller ist nur in der eigenen Gruppe sichtbar
- **Öffentlich**: Hersteller wird mit anderen Gruppen geteilt und kann von allen Gruppen verwendet werden

Öffentliche Hersteller und ihre Produkte dürfen die Moderatoren aller Gruppen bearbeiten; der [Aktivitäten-Stream](#aktivitäten-stream) macht Änderungen nachvollziehbar. Perspektivisch braucht es dafür ein Bestätigungssystem für Änderungen, ähnlich wie bei Wikipedia.

### Produkte

Jedes Produkt hat:
- Name und Hersteller
- Maßeinheit (Kilogramm, Stück, Glas, etc.)
- [Verpackungsbeschränkungen](#verpackungs-szenarien)
- [(prognostizierten) Preis](#preise-als-richtwerte), ggf. je Packungsgröße
- Sichtbarkeit: privat oder öffentlich – öffentlich nur, wenn auch der Hersteller öffentlich ist

### Preise als Richtwerte

Neben dem eingepflegten, prognostizierten Preis listet das System auch die Preise aus tatsächlich abgeschlossenen Bestellungen als Richtwerte. Bei öffentlichen Produkten sehen alle Gruppen diese Preise. So entsteht über die Zeit ein realistisches Bild der tatsächlichen Hersteller-Preise, das allen teilnehmenden Gruppen bei der Planung hilft.

### Aktivitäten-Stream

Produkte und Hersteller haben jeweils einen **Aktivitäten-Stream**, der dokumentiert:
- Wer hat wann was geändert oder aktualisiert
- Notizen (evtl. mit Dateianhängen) von Moderatoren oder Leads, z.B.:
  > „Hersteller XY war am XX.XX. nicht besonders gut auf uns zu sprechen. Nächstes Mal besonders freundlich und vorsichtig anfragen ✌️"

Notizen und Anhänge sind wahlweise privat (nur eigene Gruppe) oder öffentlich. Öffentliche Notizen sind besonders bei öffentlichen Herstellern wertvoll, da andere Gruppen von den Erfahrungen profitieren können.

### Verpackungs-Szenarien

Das System muss verschiedene Verpackungslogiken unterstützen:

**Szenario 1 — Feste Paketgrößen, individuell abwiegbar (z.B. Dinkelmehl, Spirelli):**
Dinkelmehl wird ausschließlich in 25 kg oder 50 kg Säcken gekauft, Spirelli kommen in 5 kg Kartons. Die kollektive Bestellmenge muss in ganzen Säcken bzw. Kartons aufgehen. Deren Inhalt kann individuell abgewogen und aufgeteilt werden (z.B. jemand nimmt 500 g, jemand anderes 5 kg, …).

**Szenario 2 — Mengenstaffel mit Preisvorteil (z.B. Reis):**
Reis wird in 10 kg, 25 kg oder 50 kg Säcken gekauft. Je größer der Sack, desto günstiger der Kilopreis für alle. Das System zeigt die Optionen mit den jeweiligen Preisen an, damit die Gruppe entscheiden kann, welche Größe wirtschaftlich am sinnvollsten ist.

**Szenario 3 — Palettenweise mit teilbaren Einheiten (z.B. Senf):**
Senf wird in Gläsern auf Paletten gekauft. Die Gesamtbestellung muss in 12er-Schritten (Gläser) erreicht werden. Paletten können aber in einzelne Gläser an die Teilnehmer aufgeteilt werden.

**Szenario 4 — Mehrere feste Packungsgrößen, nicht teilbar (z.B. Spaghetti):**
Spaghetti gibt es in 250 g Packungen oder in 2 kg Packungen. Jede Packung geht an genau eine Person — die Packungen selbst sind nicht teilbar. Teilnehmer können aber zwischen den verschiedenen Größen wählen.

## Runden — Der Bestellzyklus

Eine Runde ist ein kompletter Bestellzyklus mit klar definierten Phasen (siehe [Bestellprozess im Detail](#bestellprozess-im-detail)). Sie kann Produkte mehrerer Hersteller umfassen.

### Runde öffnen

Moderatoren (und der Owner) können eine neue Runde starten und legen dabei fest:

- **Hersteller**: einer oder mehrere, deren Produkte in der Runde bestellt werden können
- **Zeitplan**: voraussichtliche Deadlines für die einzelnen Phasen
- **Abholort** und **1–3 feste Abholtermine**
- **Maximale Teilnehmerzahl**: optional, falls der Abholort beispielsweise nur für max. 5 Personen ausgelegt ist
- **Aufwandsentschädigung des Leads**: in Prozent der Bestellsumme (siehe [Finanzielles Modell](#finanzielles-modell))

Alle Termine können bei Bedarf verschoben werden (z.B. wenn der Hersteller langsamer ist oder die Lieferung sich verzögert, oder jemand noch keine Rückmeldung gegeben hat und der Lead noch warten möchte).
### Runden-Lead

Der Ersteller der Runde ist der initiale Lead und führt die Runde durch alle Phasen des [Bestellprozesses](#bestellprozess-im-detail). Außerdem kann der Lead:
- den Lead-Status an jemand anderen übergeben (mit Zustimmung der anderen Person)
- Teilnehmer aus einer Runde entfernen, z.B. wenn diese keinem finalen Bestellvorschlag zustimmen. Entfernte Teilnehmer bleiben Mitglied der Gruppe und können an folgenden Runden teilnehmen.

## Bestellprozess im Detail

### 1. Einkaufsphase (ca. 2 Wochen)
Teilnehmer füllen ihre Warenkörbe. Pro Artikel geben sie eine von zwei Mengenangaben an:

- **Exakte Menge**: „Ich möchte genau 2 Gläser Senf"
- **Flexible Spanne**: „Ich bin flexibel zwischen 1 und 3 kg Mais"

Diese Angaben helfen dem Lead und dem System, eine faire Aufteilung vorzuschlagen, welche die Verpackungsbeschränkungen einhält. Eine Übersichtsseite zeigt die Anzahl der Teilnehmer, die kumulierten Mengen, den Zeitplan und die übrigen Rahmenbedingungen der Bestellrunde.

### 2. Verhandlungsphase (ca. 5 Werktage)
Der Lead verhandelt mit den Herstellern basierend auf den potentiellen Gesamtmengen und holt die finalen Preise und Konditionen ein.

### 3. Finalisierungs- / Bestätigungsphase (ca. 1 Woche)
Der Lead schlägt eine finale Bestellversion vor, die:
- Alle (eventuell frisch aktualisierten) Verpackungsbeschränkungen einhält
- Die individuellen Wünsche und Flexibilitätsangaben fair berücksichtigt
- Die endgültigen verhandelten Preise inkl. Versandkosten enthält (je Hersteller gleichmäßig auf die Teilnehmer verteilt, die dort bestellen)
- Die Aufwandsentschädigung, den Plattformbeitrag und ggf. freiwillige Aufrundungen ausweist

**Abstimmung:**
Jeder Teilnehmer gibt pro Bestellposition einen Daumen hoch oder Daumen runter:
- **Daumen hoch**: Akzeptiert den Teil des Vorschlags
- **Daumen runter**: Lehnt den Teil des Vorschlags ab – Begründung notwendig!

**Mehrere Versionen:**
Mehrere Bestellversionen können parallel existieren. Jeder Teilnehmer kann Bestellversionen vorschlagen (Gegenvorschläge) und mehreren Versionen gleichzeitig zustimmen.

**Entscheidung des Leads:**
Der Lead sieht alle Versionen mit den jeweiligen Zustimmungen und wählt eine aus. Es können nur Versionen aufgegeben werden, denen alle vorgesehenen Teilnehmer einstimmig zugestimmt haben. Der Lead kann nicht über die Entscheidung eines Teilnehmers hinweggehen, aber einzelne Teilnehmer aus der Bestellung ausschließen.

### 4. Zahlungsphase (ca. 1 Woche)
Teilnehmer zahlen den Lead außerhalb der Plattform (Banküberweisung, bar, etc.). Der Lead markiert im System, wer bezahlt hat und wer nicht.

### 5. Bestellung bei den Herstellern
Erst wenn alle Teilnehmer der finalen Bestellversion bezahlt haben, gibt der Lead die Bestellungen tatsächlich bei den Herstellern auf.

### 6. Wartezeit auf Lieferung
Variabel je nach Hersteller (laut Bestellbestätigung). Der Lead kann Status-Updates an die Gruppe schicken.

### 7. Abholung
An den 1–3 festen Abholterminen holen die Teilnehmer ihre Ware beim Lead bzw. am definierten Abholort ab. Der Lead verwaltet diese Termine. Der Lead oder jeder Teilnehmer für sich markiert im System, wer die Ware bereits abgeholt hat.

## Finanzielles Modell

Zusätzlich zum reinen Warenwert enthält jede Bestellrunde folgende finanzielle Komponenten:

### Aufwandsentschädigung Lead

Der Lead bekommt für das Management der Bestellrunde eine **Aufwandsentschädigung in Prozent** der Bestellsumme. Der Prozentsatz wird beim Öffnen der Runde festgelegt.

**Wichtig**: Die Aufwandsentschädigung steht immer demjenigen Lead zu, der die Bestellrunde **zu Ende bringt** — nicht zwangsläufig dem ursprünglichen Ersteller. Wird der Lead-Status während der Runde übergeben (mit Zustimmung), wandert auch der Anspruch auf die Aufwandsentschädigung mit.

### Plattformbeitrag

**1 % der Bestellsumme** soll an den Träger der Plattform gehen (siehe [Vision](vision.md)). Der Beitrag geht zunächst an den Lead, der ihn gesammelt an den Träger überweist.

Jeder Teilnehmer kann den Beitrag freiwillig erhöhen. Eine bequeme Möglichkeit ist die **„Bestellsumme aufrunden"-Funktion**, mit der Teilnehmer ihren persönlichen Anteil auf den nächsten vollen Euro oder die nächsten vollen 10 Euro (oder einen frei gewählten Betrag) aufrunden können.

## Historie und Notizen

Nach Abschluss einer Runde landen die Bestellungen in der Historie:
- Jeder Teilnehmer sieht seine eigenen vergangenen Bestellungen mit Mengen und Preisen
- Die Preise sind nach Bestellung eingefroren und werden nicht mehr durch spätere Preisänderungen aktualisiert
- Bei weiteren Runden können Teilnehmer ihre vorherigen Mengen als Referenz nutzen
- Leads können Dokumente, Preislisten, E-Mails, Notizen, Bestellbestätigungen, … hochladen und der Bestellrunde hinterlegen und diese auch als Notiz zu Produkten oder Herstellern ergänzen.

### Nachträgliche Notizen

Im Sinne des Werts [„Vertrauen"](../README.md#grundwerte) gibt es **keinen formalen Rückzahlungs- oder Konfliktlösungs-Workflow** in der Plattform. Sie unterstützt die Gruppe stattdessen durch **Notizen an Bestellrunden**:
- Jeder Teilnehmer kann nachträglich Notizen zu einer abgeschlossenen Bestellrunde hinzufügen
- Diese Notizen sind in der Historie sichtbar
- Beispiel: „Lieferung war 3 Wochen verspätet, beim nächsten Mal früher bestellen" oder „Qualität der Spaghetti war diesmal nicht gut. Total hart." + Antwort von anderem Teilnehmer: „Schon mal mit heißem Wasser kochen probiert?"

So lernt die Gruppe aus jeder Runde, und beim Start der nächsten Runde sieht man auf einen Blick, was beim letzten Mal schiefgelaufen ist und worauf man achten sollte.

## Benachrichtigungen

Benachrichtigungen an die Teilnehmer einer Runde werden per E-Mail über die Plattform verschickt und sind **manuell ausgelöst** — nicht automatisch bei jeder Änderung.

**Workflow:**
1. Der Lead bearbeitet Produkte, Preise, Mengen oder den Zeitplan
2. Änderungen werden gespeichert, aber **nicht sofort** und einzeln an Teilnehmer als Benachrichtigung versendet
3. Wenn der Lead fertig ist, klickt er auf „Benachrichtigung senden"
4. Das System generiert automatisch einen Entwurf je nach Arbeitsschritt, der zusammenfasst, was sich seit der letzten Benachrichtigung geändert hat
5. Der Lead kann den Entwurf bearbeiten und ergänzen
6. Erst dann wird die E-Mail an alle relevanten Teilnehmer geschickt

Das verhindert E-Mail-Spam und stellt sicher, dass Benachrichtigungen aussagekräftig und mit menschlichem Kontext versehen sind.

## E-Mail-Vorlagen

Auch für die Kommunikation mit Herstellern sollen für die verschiedenen Aktionen E-Mails generiert werden. Zum Beispiel für die erste Preisanfrage und für die Bestellung, so dass nicht aus Versehen wichtige Eckpunkte vergessen werden.
