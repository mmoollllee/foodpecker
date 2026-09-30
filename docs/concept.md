# Bulk Buying Platform — Projektübersicht

## Einleitung und Werte

Diese Open-Source-Plattform ermöglicht es Gruppen, gemeinsam Lebensmittel und Grundversorgungsgüter in größeren Mengen möglichst direkt beim Erzeuger zu kaufen und dabei von besseren Preisen zu profitieren. Wo bestellt wird — beim Erzeuger, auf dem Hof, in der Mühle oder beim Händler —, heißt in der Plattform einheitlich **Lieferant**.

Die Plattform basiert auf vier Grundwerten:

- **Zusammenarbeit**: Moderatoren starten Runden, jeder kann mitbestellen und Vorschläge machen, Entscheidungen werden transparent mit allen Beteiligten getroffen.
- **Fairness**: Niemand wird zu Mengen gezwungen, denen er nicht zustimmt. Verpackungsbeschränkungen werden gemeinsam und gerecht gelöst.
- **Flexibilität**: Zeitpläne können verschoben werden, Rollen können (mit Zustimmung) übergeben werden, das System passt sich an, wie reale Gruppen tatsächlich funktionieren.
- **Vertrauen**: Wer bei einer Gruppe mitmacht, ist ein Freund. Konflikte und Probleme werden außerhalb der Plattform persönlich geklärt und abgewickelt. Die Plattform unterstützt diesen Prozess durch Transparenz und Historie, aber sie ersetzt nicht das persönliche Gespräch.

## Architektur

Das System ist Multi-Tenant aufgebaut: Verschiedene Gruppen nutzen eine gemeinsame Plattform, haben aber eigene isolierte Räume. Produkte und Preise **können** tenant-übergreifend geteilt werden, müssen es aber nicht.

Technologie-Stack:
- **Backend**: Laravel
- **Admin-Panel / UI**: FilamentPHP
- **Lizenz**: Open Source

## Rollen und Berechtigungen

Es gibt drei Rollen pro Tenant:

- **Owner**: Ersteller der Gruppe. Kann die Owner-Rolle an ein anderes Mitglied übergeben (sobald es zustimmt) oder die Gruppe löschen. Hat alle Berechtigungen.
- **Moderator**: Kann Produkte und Lieferanten erstellen und bearbeiten, Runden einleiten, neue Teilnehmer einladen und deren Rollen zuweisen.
- **Participant**: Kann einkaufen und seinen Warenkorb füllen — auch für die nächste Runde. Sieht alle anderen Warenkörbe. Hat keine Verwaltungsrechte.

Alle Mitglieder können sehen, was andere in ihren Warenkörben haben — volle Transparenz innerhalb der Gruppe.

### Profil

Bei der Registrierung gibt jede Person ihre **Handynummer**, ihren **Wohnort mit PLZ** und die **Anzahl Personen in ihrem Haushalt** an, für die sie mit einkauft. Im eigenen Profil lassen sich diese Angaben ändern, ein **Profilfoto** hochladen und optional ein **Spitzname** angeben — wie man genannt werden möchte. Die Mitglieder einer Gruppe sehen gegenseitig Foto und Kontaktdaten — praktisch für Absprachen und die Abholung. Moderatoren und Owner können mehrere Personen auf einmal einladen, indem sie die E-Mail-Adressen durch Komma getrennt eingeben. Wer den Einladungslink hat, kann beitreten — auch mit einem Konto unter einer anderen E-Mail-Adresse; die Einladung wandert dann auf diese Adresse.

## Lieferanten und Produkte

### Lieferanten

Lieferanten — Erzeuger, Höfe, Mühlen oder Händler — können von allen Moderatoren angelegt werden, auch direkt beim Anlegen eines Produkts. Je Lieferant kann entschieden werden, ob er für andere Gruppen freigegeben wird oder nicht:

- **Privat**: Lieferant ist nur im eigenen Tenant sichtbar
- **Öffentlich**: Lieferant wird mit anderen Tenants geteilt und kann von allen Gruppen verwendet werden
- Versandkosten-Hinweise

### Produkte

Jedes Produkt hat:
- Name und Lieferant
- Maßeinheit (Kilogramm, Stück, Glas, etc.)
- **Verteilung**: in Portionen einer festen Größe (z. B. 0,5 kg aus dem Sack, 1 Glas aus dem Karton) oder nur ganze Packungen ([Szenarien](#verpackungs-szenarien))
- **Gebindegrößen** mit [(prognostiziertem) Preis](#preise-als-richtwerte), optional Mindestbestellmenge und Artikelnummer des Lieferanten
- Sichtbarkeit: privat oder öffentlich

**Eigene Gebinde einer Gruppe**: Hat eine Gruppe mit einem Lieferanten eine Sondergröße abgesprochen — etwa „2,5 kg abgepackt“ bei OBEG —, hinterlegt ein Owner oder Moderator sie auf der Produktseite unter „Eigene Gebinde“, auch bei geteilten Produkten, die eine andere Gruppe pflegt. Nur diese Gruppe sieht und bestellt sie; für alle anderen bleibt der Katalog, wie er ist. Bestellvorschläge kombinieren die eigenen Gebinde mit denen des Katalogs, Preisanfragen und Rückmeldungen nennen sie mit, und was die Gruppe dafür bezahlt hat, sehen andere Gruppen nicht.

Nur wenn der Lieferant bereits **öffentlich** ist, können dessen Produkte ebenfalls öffentlich erstellt werden. Bei privaten Lieferanten sind auch alle Produkte automatisch privat.

### Preise als Richtwerte

Der prognostizierte Preis sind die Preise der Gebindegrößen. Daneben listet das System die Preise aus tatsächlich abgeschlossenen Bestellungen als Richtwerte. So entsteht über die Zeit ein realistisches Bild der tatsächlichen Preise der Lieferanten, das allen teilnehmenden Gruppen bei der Planung hilft.

Sobald die finale Bestellung steht, kann der Lead die Preise, die die Lieferanten in der Runde bestätigt haben, mit einem Klick ins Sortiment übernehmen — nur für Produkte, die er ändern darf, und ohne Gebinde, die nicht lieferbar waren. Vorher nicht: Bis zur Wahl zeigt der Unterschied zum Listenpreis der Gruppe, was die Lieferanten geändert haben.

### Aktivitäten-Stream

Produkte und Lieferanten haben jeweils einen **Aktivitäten-Stream**, der dokumentiert:
- Wer hat wann was geändert oder aktualisiert
- Notizen (evntl. mit Dateianhängen) von Moderatoren oder Leads, z.B.:
  > „Lieferant XY war am XX.XX. nicht besonders gut auf uns zu sprechen. Nächstes Mal besonders freundlich und vorsichtig anfragen ✌️"

Diese Notizen und Dokumente sind besonders bei öffentlichen Lieferanten wertvoll, da andere Gruppen von den Erfahrungen profitieren können.

Auch die Gruppe selbst führt einen **Verlauf**: wer beigetreten, ausgetreten oder entfernt wurde, wer welche Rolle bekommen hat und wer die Gruppe übernommen hat. So lässt sich nachvollziehen, wer was geändert hat.

### Verpackungs-Szenarien

Das System muss verschiedene Verpackungslogiken unterstützen. Die Gebindegrößen eines Produkts lassen sich dabei **kombinieren**: 17 kg Mehl können 1 × 10 kg, 1 × 5 kg und 2 × 1 kg sein. Das System wählt die Kombination mit dem niedrigsten Preis pro Einheit, die zu den Wünschen passt — flexible Wünsche nehmen dafür lieber etwas mehr. Ist eine größere Kombination insgesamt günstiger — etwa ein 25-kg-Sack statt sieben 3-kg-Kartons —, nimmt das System diese; was übrig bleibt, wird anteilig mitbezahlt und kostet trotzdem weniger. Der Lead kann die Anzahl je Größe von Hand festlegen.

**Szenario 1 — Feste Paketgrößen (z.B. Dinkelmehl):**
Dinkelmehl wird ausschließlich in 25 kg oder 50 kg Säcken gekauft. Die kollektive Bestellmenge muss ein Vielfaches dieser Sackgrößen sein. Eines Sack kann individuell aufgeteilt werden (z.B. jemand nimmt 500 g, jemand anderes 5 kg,...).

**Szenario 2 — Mengenstaffel mit Preisvorteil (z.B. Reis):**
Reis wird in 10 kg, 25 kg oder 50 kg Säcken gekauft. Je größer der Sack, desto günstiger der Kilopreis für alle. Das System kombiniert die Größen so, dass es für die Gruppe am günstigsten wird; alle zahlen denselben Mischpreis pro kg.

**Szenario 3 — Palettenweise mit teilbaren Einheiten (z.B. Senf):**
Senf wird in Gläsern auf Paletten gekauft. Die Gesamtbestellung muss in 12er-Schritten (Gläser) erreicht werden. Paletten können aber in einzelne Gläser an die Teilnehmer aufgeteilt werden.

**Szenario 4a — Mehrere feste Packungsgrößen, nicht teilbar (z.B. Spaghetti):**
Spaghetti gibt es in 250 g Packungen oder in 2 kg Packungen. Jede Packung geht an genau eine Person — die Packungen selbst sind nicht teilbar. Teilnehmer können zwischen den Größen wählen, die zu ihrem Wunsch passen — wer zwischen 250 und 500 g möchte, bekommt keinen 2-kg-Beutel angeboten; sonst bekommt jede Person die Packungen, die zu ihrem Wunsch passen (2,5 kg = 1 × 2 kg + 2 × 250 g), und zahlt genau diese.

**Szenario 4b — Großgebinde mit individueller Abwiegung (z.B. Spirelli):**
Spirelli kommen in 5 kg Kartons. Die kollektive Bestellung muss in 5 kg Schritten erfolgen, aber innerhalb eines Kartons können die Nudeln individuell abgewogen und aufgeteilt werden.

## Runden — Der Bestellzyklus

Eine Runde ist ein kompletter Bestellzyklus mit klar definierten Phasen.

### Runde öffnen

Jeder Moderator kann eine neue Runde starten. Pro Gruppe läuft immer nur eine Runde: Die nächste lässt sich schon als Entwurf vorbereiten und starten, sobald die laufende abgeschlossen oder abgebrochen ist. Dabei werden folgende Parameter und Phasen mit voraussichtlichen Deadlines definiert:

- **Einkaufsphase**: ca. 2 Wochen
- **Anpassungsphase**: Lead fragt Preise und Versandkosten bei den Lieferanten an, basierend auf den potentiellen Mengen, und trägt ihre Rückmeldungen ein. Der Bestellvorschlag entsteht dabei automatisch. ca. 5 Werktage
- **Finalisierungs- / Bestätigungsphase**: Die finale Bestellung muss intern von allen Teilnehmern abgesegnet werden. Teilnehmer können Gegenvorschläge erstellen. z.B. 1 Woche
- **Zahlungsphase**: ca. 1 Woche zum Bezahlen (an Lead außerhalb des Systems)
- **Bestellung bei den Lieferanten**: Sobald die finale Bestellung steht — Zahlungen dürfen noch unterwegs sein
- **Wartezeit auf Lieferung**: Anhand Bestellbestätigung
- **Abholtermine**: 1–3 Zeitfenster (z. B. Samstag 10–12 Uhr), zu denen die Abholung beim Lead möglich ist. Sie können auch später festgelegt werden, sobald der Liefertermin absehbar ist — spätestens bevor die Abholung beginnt.
- **Abholort**: Muss definiert werden
- **Lieferadresse**: Optional, wenn die Lieferanten woanders hin liefern als zum Abholort (z. B. zum Lead nach Hause)
- **Maximale Teilnehmerzahl**: Optional, falls der Abholort beispielsweiße nur für max. 5 Personen ausgelegt ist.
- **Aufwandsentschädigung des Leads**: In Prozent der Bestellsumme (siehe unten)
- **Mengen anpassen**: Optional eine Toleranz in Prozent (z. B. ±20 %), um die exakte Wünsche wandern dürfen, damit Gebinde aufgehen (siehe [Warenkörbe](#warenkörbe-und-flexibilität))

Alle Termine können bei Bedarf verschoben werden (z.B. wenn der Lieferant langsamer ist oder die Lieferung sich verzögert, oder jemand noch keine Rückmeldung gegeben hat und der Lead noch warten möchte).

### Runden-Lead

Der Ersteller der Runde ist der initiale Lead. Der Lead:
- Holt die Preise und Versandkosten bei den Lieferanten ein
- Schlägt die finale Bestellung vor
- Kann den Lead-Status an jemand anderen übergeben (mit Zustimmung der anderen Person)
- Entscheidet, welche Bestellversion tatsächlich bei den Lieferanten aufgegeben wird
- Markiert eingegangene Zahlungen als erledigt oder ausstehend
- Markiert die Abholungen der einzelnen Teilnehmer
- Verwaltet die Abholtermine

Der Lead kann Teilnehmer aus einer Runde entfernen. Zum Beispiel wenn diese keinem finalen Bestell-Vorschlag zustimmen. Entfernte Teilnehmer bleiben Mitglied der Gruppe und können an folgenden Runden teilnehmen. Nur der Gruppen-Owner kann jemanden aus der Gruppe entfernen (und jeder kann austreten).

## Finanzielles Modell

Jede Bestellrunde enthält drei finanzielle Komponenten zusätzlich zum reinen Warenwert:

### Aufwandsentschädigung Lead

Der Lead bekommt für das Management der Bestellrunde eine **Aufwandsentschädigung in Prozent** der Bestellsumme. Der Prozentsatz wird beim Öffnen der Runde festgelegt.

**Wichtig**: Die Aufwandsentschädigung steht immer demjenigen Lead zu, der die Bestellrunde **zu Ende bringt** — nicht zwangsläufig dem ursprünglichen Ersteller. Wird der Lead-Status während der Runde übergeben (mit Zustimmung), wandert auch der Anspruch auf die Aufwandsentschädigung mit.

### Gutschriften der Lieferanten

Schreibt ein Lieferant etwas gut — etwa das Pfand für zurückgegebene Eimer —, trägt der Lead die Gutschrift mit der Rückmeldung des Lieferanten ein. Sie wird wie der Versand im Verhältnis zum Warenwert verteilt, den jemand von diesem Lieferanten bekommt, und von den Anteilen abgezogen.

### Beitrag an den Plattform-Verein

**1 % der Bestellsumme** soll an den Plattformbetreiber gehen. Dies finanziert den Betrieb, die Weiterentwicklung und die Infrastruktur der Open-Source-Plattform. Diese Spende geht zunächst an den Gruppen-Lead, der Gruppen-Lead überweist sie kollektiv an den Plattformbetreiber.
Der 1% Betrag kann von jedem Teilnehmer freiwillig erhöht werden. Eine bequeme Möglichkeit ist die **„Bestellsumme aufrunden"-Funktion**, mit der Teilnehmer ihren persönlichen Anteil auf den nächsten vollen Euro oder die nächsten vollen 10 Euro (oder einen frei gewählten Betrag) aufrunden können.

## Warenkörbe und Flexibilität

Jeder Teilnehmer fügt Artikel mit einer von zwei Mengenangaben in seinen Warenkorb:

- **Exakte Menge**: „Ich will genau Menge X"
- **Flexible Spanne**: „Ich bin flexibel zwischen Menge X und Y"

Beispiele:
- „Ich möchte genau 2 Gläser Senf"
- „Ich bin flexibel zwischen 1 und 3 kg Mais"

Mengen gibt es nur in ganzen Portionen des Produkts — ganze Gläser, ganze 350-g-Packungen, beim Sack etwa 100 g. So bekommt niemand ein halbes Glas oder eine angebrochene Packung.

Legt die Runde eine **Toleranz** fest („Mengen werden angepasst ±20 %“), dürfen exakte Wünsche um diesen Anteil nach oben oder unten wandern — aber nur, wenn die Wünsche sonst nicht in ganze Gebinde passen. Dann wählt das System die günstigste passende Gebindemenge innerhalb der Toleranz, bei gleichem Preis pro Einheit die, die den Wünschen am nächsten liegt, und verteilt sie im Verhältnis zu den Wünschen. Wünsche, die aufgehen, bleiben genau so. Wer bei einem Wunsch **„Genau diese Menge“** ankreuzt, behält ihn in jedem Fall — dann gleichen die anderen aus.

**Ganze Gebinde**: Lässt sich eine exakte Menge genau aus Gebinden zusammensetzen — 25 kg Reis als ein Sack, 30 kg als ein 25-kg-Sack und ein 5-kg-Beutel —, bekommt die Person sie auf Wunsch **ganz und ungeöffnet**, so wie sie vom Lieferanten kommen, und zahlt genau deren Preis. Das System nimmt die günstigste solche Kombination. Die anderen teilen sich die übrigen Gebinde und das, was davon übrig bleibt — den Rest geöffneter Gebinde zahlen also nur die, die daraus etwas bekommen; wer ganze Gebinde nimmt, zahlt davon nichts. Vorausgewählt ist das, wenn die Gebinde pro Einheit nicht mehr kosten als die günstigste Größe; sind teurere dabei (etwa „5 kg abgepackt“), nur, wenn man es ausdrücklich wählt — das Formular zeigt den Aufpreis. Ganze Gebinde wandern nicht mit der Toleranz. Ist eine Größe nicht lieferbar, sucht das System eine andere Kombination; findet es keine, erreicht eine Größe ihre Mindestbestellmenge nicht oder legt der Lead weniger Gebinde fest, wird die Menge wie jeder exakte Wunsch aus den Gebinden der Gruppe aufgeteilt; setzt der Lead die Menge der Person von Hand, ebenso.

Diese Angaben helfen dem Lead und dem System, eine faire Aufteilung vorzuschlagen, welche die Verpackungsbeschränkungen einhält.

Eingekauft wird wie in einem Onlineshop: Das Sortiment der Runde lässt sich nach Kategorie und Lieferant durchstöbern und durchsuchen. Schon beim Eintippen der Menge zeigt das System den **voraussichtlichen Preis** — berechnet mit den Gebinden, die die Gruppe mit ihren aktuellen Wünschen bestellen würde, inklusive Aufwandsentschädigung und Vereinsbeitrag; der Versand kommt erst mit den Rückmeldungen der Lieferanten dazu. Bei flexiblen Wünschen erscheint eine Spanne. Wo im Gebinde noch Platz ist, zeigt das Sortiment das an („noch 3 Glas frei im Gebinde“).

### Ein Warenkorb, auch für die nächste Runde

Bedarf entsteht, wenn der Hafer ausgeht — nicht, wenn eine Runde startet. Deshalb hat jedes Mitglied **einen Warenkorb**, den es jederzeit füllen kann. Wohin ein Artikel kommt, entscheidet Foodpecker: Kauft gerade eine Runde ein, führt sie das Produkt und macht die Person mit, kommt er in diese Runde. Sonst wartet er im selben Warenkorb auf die **nächste Runde** — wenn keine Runde läuft, der Einkauf der laufenden vorbei ist, sie das Produkt nicht hat oder voll ist. „Mein Warenkorb“ zeigt beides untereinander: „In ‚Runde‘“ und „Für die nächste Runde“, dort jeweils mit dem Grund, warum ein Artikel nicht in der laufenden Runde ist. Für die nächste Runde wird mit den Listenpreisen und dem geschätzt, was die anderen dafür im Warenkorb haben; Aufwandsentschädigung, Vereinsbeitrag und Versand kommen erst mit der Runde dazu.

Was in den Warenkörben für die nächste Runde liegt, sehen alle auf der Seite **„Nächste Runde“** — pro Lieferant mit Personen, Mengen, den Gebinden, die die Gruppe damit bestellen würde, was darin noch frei ist, und dem Warenwert. Wer Runden starten darf, bekommt auf dem Dashboard einen Hinweis, sobald mindestens zwei Personen etwas für die nächste Runde im Warenkorb haben, und legt die Runde mit „Runde damit anlegen“ an: Das Sortiment ist dann schon darauf vorausgewählt. Gestartet wird die Runde weiterhin von Hand — sie braucht einen Lead und einen Abholort.

**Beim Start** übernimmt die Runde alles aus den Warenkörben, was in ihr Sortiment passt — mit dem Datum, seit dem es im Warenkorb liegt, und dem Hinweis „bitte prüfen“, bis die Person es ändert oder „Passt alles“ klickt. Der Lead sieht, wessen übernommene Artikel noch niemand angeschaut hat. Was nicht passt, wartet weiter, jeweils mit dem Grund: nicht im Sortiment dieser Runde, die Menge passt nicht mehr (etwa nach einer geänderten Portionsgröße), die Runde ist voll oder das Produkt gibt es nicht mehr. Ändert die Person einen solchen Artikel so, dass er passt, kommt er beim Speichern in die Runde. Ebenso übernimmt die Runde, was jetzt passt, wenn der Lead im Einkauf das Sortiment erweitert oder das Teilnehmerlimit anhebt oder aus der Anpassung zurück in den Einkauf geht. Hat die Runde eine maximale Teilnehmerzahl, kommt zuerst dran, wer es zuerst in den Warenkorb gelegt hat.

**Jedes Produkt liegt nur einmal im Warenkorb**: Was schon darin ist — in der laufenden Runde oder für die nächste —, lässt sich nicht noch einmal hinzufügen, sondern nur dort ändern. Solange die Bestellung einer Runde noch nicht steht (Anpassung und Bestätigung, von dort kann es zurück in den Einkauf gehen), gehören ihre Wünsche noch zum Warenkorb: Reis, den jemand in der Runde hat, kommt erst ab der Zahlung in den Warenkorb für die nächste Runde. Legt der Lead auf der Rundenseite ein Produkt für jemanden in die Runde, das diese Person für die nächste Runde im Warenkorb hat, wandert dieser Wunsch in die Runde — mit „bitte prüfen“ für die Person.

**Was eine Runde nicht bestellt, kommt zurück in den Warenkorb**: Steht die finale Bestellung und bekommt jemand ein Produkt nicht — weil es gestrichen wurde, etwa weil der Sack nicht voll wurde, oder weil die Person nichts davon bekommt —, liegt der Wunsch wieder im Warenkorb für die nächste Runde. Die Warenkörbe einer abgebrochenen Runde ebenso. So sammelt sich Bedarf über mehrere Runden, bis ein Gebinde aufgeht. Ausgeschlossene Personen bekommen ihre Wünsche nicht zurück, und was jemand inzwischen selbst für die nächste Runde in den Warenkorb gelegt hat, bleibt, wie es ist. Wer die Gruppe verlässt, dessen Warenkorb wird geleert.

## Bestellprozess im Detail

### 1. Einkaufsphase (ca. 2 Wochen)
Was in den Warenkörben schon für die nächste Runde lag, ist beim Start in dieser Runde (siehe [Ein Warenkorb, auch für die nächste Runde](#ein-warenkorb-auch-für-die-nächste-runde)) — die Einkaufsphase ist dann auch die Zeit, es zu prüfen. Teilnehmer füllen ihre Warenkörbe mit exakten oder flexiblen Mengenangaben. Alle sehen die Warenkörbe der anderen — mit voraussichtlichen Preisen pro Person und Produkt. Eine Übersichtsseite zeigt die Anzahl der Teilnehmer, die kummulierten Mengen, den Zeitplan und die übrigen Rahmenbedingungen der Bestellrunde.

### 2. Anpassungsphase
Mit dem Ende des Einkaufs entsteht der Bestellvorschlag automatisch aus den Warenkörben. Der Lead fragt pro Lieferant mit einer vorformulierten Mail (inklusive Artikelnummern und der Kundennummer der Gruppe) Preise und Versandkosten an, fasst bei Bedarf nach und trägt die Rückmeldung pro Lieferant ein: bestätigte Preise pro Gebinde, Gebinde, die nicht lieferbar sind, die Versandkosten und eine Gutschrift. Diese Rückmeldung gilt für alle Vorschläge der Runde; der Vorschlag rechnet sich bei jeder Änderung neu. Der Lead kann die Mengen pro Person von Hand anpassen (z. B. auf- oder abrunden), die Anzahl der Gebinde festlegen und den Vorschlag dann in einem Schritt zur Abstimmung stellen.

Damit Gebinde aufgehen, kann der Lead auch **Personen etwas zuteilen, die das Produkt nicht bestellt haben** — etwa den Rest eines Sacks sich selbst oder jemandem, der sich dafür meldet —, und ein **Produkt aufnehmen**, das niemand im Warenkorb hatte. Wer so etwas bekommt, entscheidet über die Position mit. Ein Produkt, dessen Gebinde niemand füllt, **streicht** der Lead: Es wird nicht bestellt und bleibt gestrichen, bis er es wieder aufnimmt; wer es bestellt hatte, stimmt über das Streichen ab.

Auch **alle anderen** können in dieser Phase ihre eigene Menge im Vorschlag des Leads ändern — den Rest eines Gebindes dazunehmen oder etwas abgeben, wenn dadurch ein Gebinde wegfallen kann. Das geht nur, wenn die Gebinde danach besser aufgehen als vorher, nie schlechter; die eigene Anpassung lässt sich jederzeit zurücknehmen.

### 3. Finalisierungs- / Bestätigungsphase
Der Lead schlägt eine finale Bestellversion vor, die:
- Alle (eventuell frisch aktualisierten) Verpackungsbeschränkungen einhält
- Die individuellen Wünsche und Flexibilitätsangaben fair berücksichtigt
- Die von den Lieferanten bestätigten Preise inkl. Versandkosten enthält — pro Lieferant, verteilt im Verhältnis zum Warenwert, den jemand von diesem Lieferanten bekommt
- Die Aufwandsentschädigung, den Vereinsbeitrag und ggf. Spenden ausweist

**Abstimmung:**
Jeder Teilnehmer gibt pro Bestellposition einen Daumen hoch oder Daumen runter:
- **Daumen hoch**: Akzeptiert den Teil des Vorschlags
- **Daumen runter**: Lehnt den Teil des Vorschlags ab – Begründung notwendig!

**Mehrere Versionen:**
Mehrere Bestellversionen können parallel existieren. Jeder Teilnehmer kann mehreren Versionen gleichzeitig zustimmen. Jeder Teilnehmer kann Bestellversionen vorschlagen: Ein Gegenvorschlag ist eine Kopie eines Vorschlags mit denselben Preisen und Korrekturen, die sich anpassen lässt. Wer mit allem einverstanden ist, stimmt mit einem Klick allen eigenen Positionen zu.

Jede neue Version und jeder Gegenvorschlag zeigt, was sich gegenüber dem kopierten Vorschlag geändert hat: neue und entfallene Produkte, andere Gebinde und Preise, wer wie viel mehr oder weniger bekommt, Versand pro Lieferant und was jede Person am Ende zahlt — die eigenen Änderungen hervorgehoben.

**Entscheidung des Leads:**
Der Lead sieht alle Versionen mit den jeweiligen Zustimmungen und wählt eine aus. Es können nur Versionen platziert werden, denen alle vorgesehenen Teilnehmer einstimmig zugestimmt haben. Der Lead kann nicht über die Entscheidung eines Teilnehmers hinweggehen, aber einzelne Teilnehmer aus der Bestellung ausschließen.

**Konsens-Regel (verbindlich, so setzt die Plattform sie durch):**
1. Über eine Position entscheiden die **Betroffenen** — alle, die das Produkt bestellt haben, auch wenn der Vorschlag ihnen nichts davon gibt. So kann niemand still übergangen werden. Andere Teilnehmer dürfen ihre Meinung abgeben, können aber keine Position blockieren, die sie nicht bestellt haben.
2. Eine Position ist angenommen, wenn **alle Betroffenen Daumen hoch** gegeben haben. Ein Daumen runter braucht immer eine Begründung. Eine Stimme gilt für **jeden Vorschlag der Runde**, der der Person dieselbe Menge (bei ganzen Packungen dieselben Packungen, bei abgewogener Ware auch wieder ganz bzw. wieder abgewogen) gibt und höchstens 2 % mehr kostet als der Anteil, dem sie zugestimmt hat — auch für spätere Versionen und Gegenvorschläge. So muss niemand neu abstimmen, nur weil sich der Rest eines Gebindes um ein paar Cent anders verteilt; wird es spürbar teurer, wird neu gefragt. Wer über dieselbe Menge mehrmals abstimmt, dessen letzte Stimme zählt.
3. Ein Vorschlag ist **einstimmig**, wenn jede seiner Positionen angenommen ist und keine ausgeschlossene Person mehr darin vorkommt.
4. Nur ein einstimmiger Vorschlag kann als finale Bestellung gewählt werden — vom Lead (ersatzweise vom Gruppen-Owner) in der Bestätigungsphase. Mit der Wahl beginnt die Zahlungsphase; ohne gewählten einstimmigen Vorschlag gibt es keine.
5. Ein zur Abstimmung freigegebener Vorschlag ändert sich nicht mehr. Änderungen bedeuten eine neue Version; neu abstimmen muss darin, wessen Menge oder Preis sich geändert hat.

**Ausschluss einzelner Teilnehmer (letzter Ausweg):**
Führen mehrere Vorschläge nicht zum Ergebnis, weil einzelne Personen nicht zustimmen oder sich nicht melden, darf der Lead sie aus der Bestellung ausschließen — damit niemand eine Bestellung dauerhaft blockieren kann:
1. Das geht nur beim Vorbereiten eines neuen Vorschlags, also in der Anpassungs- und Bestätigungsphase, bevor bezahlt wird: Der Lead erstellt eine **neue Version** und schließt im Entwurf, **vor der Freigabe zur Abstimmung**, eine Person aus. Zur Wahl steht nur, wer einem freigegebenen Vorschlag nicht zugestimmt oder nicht abgestimmt hat. Der Lead selbst kann nicht ausgeschlossen werden.
2. Ein **Grund ist Pflicht** und für alle in der Runde sichtbar, ebenso wer wann ausgeschlossen hat.
3. Die Person **bleibt Mitglied der Gruppe** und kann an späteren Runden teilnehmen. Ihr Warenkorb bleibt sichtbar, zählt aber nicht mehr, und sie kann nicht mehr abstimmen.
4. Der Entwurf wird mit den bestätigten Preisen **ohne die Person neu berechnet**; Mengen, die von Hand gesetzt wurden, bleiben. Freigegebene Vorschläge, in denen sie noch etwas bekommt, werden **zurückgezogen** — auch eine bereits gewählte finale Bestellung; die zugehörigen offenen Zahlungen entfallen.
5. Wessen Menge oder Preis sich durch den Ausschluss ändert, **stimmt über die neue Version neu ab**.
6. Solange noch nicht bezahlt wird, kann der Lead den Ausschluss rückgängig machen; Entwürfe werden dann wieder mit der Person berechnet. Zurückgezogene Vorschläge bleiben zurückgezogen.

### 4. Zahlungsphase
Teilnehmer zahlen den Lead außerhalb der Plattform (Banküberweisung, PayPal, bar, etc.). Hat der Lead seine Bankverbindung hinterlegt (im Profil oder direkt in der Zahlungsphase), sieht jeder Empfänger, IBAN, seinen Betrag und einen Verwendungszweck („Runde – Name“) zum Kopieren in die Banking-App; mit einem PayPal.Me-Namen zahlt man per Klick über PayPal. Die Benachrichtigung zur Zahlung nennt die Bankverbindung ebenfalls. Der Lead markiert im System, wer bezahlt hat und wer nicht — kam nur ein Teil, trägt er den Betrag ein und der Rest bleibt offen. Bezahlt werden kann bis zur Abholung; die Bestellung wartet nicht darauf.

### 5. Bestellung bei den Lieferanten
Sobald die finale Bestellung steht, gibt der Lead sie bei den Lieferanten auf — auch schon, bevor alle bezahlt haben; offene Zahlungen erscheinen beim Phasenwechsel als Hinweis. Die vorformulierten Mails nennen Gebinde, Artikelnummern, Preise, Versand, Gutschrift, die Kundennummer der Gruppe und die Lieferadresse. Holt die Gruppe die Ware beim Lieferanten ab, fragen sie stattdessen, wann sie bereitsteht. Pro Lieferant hakt der Lead ab, wann bestellt ist; alle sehen den Stand („Bestellt 2/3“).

### 6. Wartezeit auf Lieferung
Variabel je nach Lieferant. Der Lead hakt pro Lieferant ab, wann die Ware angekommen ist, und kann Status-Updates an die Gruppe schicken. Offene Bestellungen und Lieferungen halten die Runde nicht auf, erscheinen aber beim Phasenwechsel als Hinweis und auf dem Dashboard des Leads.

**Lieferdifferenzen**: Kommt weniger an als bestellt — ein fehlender Karton, zerbrochene Gläser, eine falsche Sorte, die niemand will —, trägt der Lead pro Position ein, was angekommen ist, mit einer Notiz. Was fehlt, geht zuerst vom Überhang ab, der Rest anteilig von allen, die etwas davon bekommen; der Lead kann pro Person festlegen, wer verzichtet. Jede Person bekommt den Preis der fehlenden Ware samt Beiträgen zurück: Wer noch nicht bezahlt hat, zahlt einfach weniger, sonst zahlt der Lead zurück und hakt die Erstattung ab. Das geht bis nach dem Abschluss der Runde.

### 7. Abholung
Es gibt 1–3 Zeitfenster, in denen die Teilnehmer ihre Ware beim Lead bzw. am definierten Abholort abholen können. Der Lead legt sie fest, spätestens bevor die Abholung beginnt; den Abholort gibt er schon beim Start der Runde an. Der Lead oder jeder Teilnehmer für sich markiert im System, wer die Ware bereits abgeholt hat.

Für die Ausgabe gibt es eine **Packliste** zum Drucken: pro Person, in der Reihenfolge der Abholtermine, was sie bekommt (mit Kästchen zum Abhaken; ganze Gebinde als „ungeöffnet“), und darunter pro Produkt, wie die Gebinde aufgeteilt werden — bei Lieferdifferenzen mit dem, was tatsächlich da ist.

## Historie und Notizen

Nach Abschluss einer Runde landen die Bestellungen in der Historie:
- Jeder Teilnehmer sieht seine eigenen vergangenen Bestellungen mit Mengen und Preisen
- Die Preise sind nach Bestellung eingefroren und werden nicht mehr durch spätere Preisänderungen aktualisiert
- Die tatsächlich gezahlten Preise fließen als Richtwerte zurück in die Produktdaten (siehe [Preise als Richtwerte](#preise-als-richtwerte))
- Bei weiteren Runden können Teilnehmer ihre vorherigen Mengen als Referenz nutzen
- Leads können Dokumente, Preislisten, Emails, Notizen, Bestellbestätigungen,... hochladen und der Bestellrunde hinterlegen und diese auch als Notiz zu Produkten oder Lieferanten ergänzen.

### Nachträgliche Notizen

Im Sinne des Werts „Vertrauen" gibt es **keinen formalen Rückzahlungs- oder Konfliktlösungs-Workflow** in der Plattform. Konflikte werden persönlich außerhalb der Plattform geklärt.

Die Plattform unterstützt diesen Prozess aber durch **Notizen an Bestellrunden**:
- Jeder Teilnehmer kann nachträglich Notizen zu einer abgeschlossenen Bestellrunde hinzufügen
- Diese Notizen sind in der Historie sichtbar
- Beispiel: „Lieferung war 3 Wochen verspätet, beim nächsten Mal früher bestellen" oder „Qualität der Spaghetti war diesmal nicht gut. Total hart." + Antwort von anderem Teilnehmer "Schonmal mit heißen Wasser kochen probiert?".

So lernt die Gruppe aus jeder Runde, und beim Start der nächsten Runde sieht man auf einen Blick, was beim letzten Mal schiefgelaufen ist und worauf man achten sollte.

## Benachrichtigungen

Alle Benachrichtigungen werden per E-Mail über die Plattform verschickt und sind **manuell ausgelöst** — nicht automatisch bei jeder Änderung.

**Workflow:**
1. Der Lead bearbeitet Produkte, Preise, Mengen oder den Zeitplan
2. Änderungen werden gespeichert, aber **nicht sofort** und einzeln an Teilnehmer als Benachrichtigung versendet
3. Wenn der Lead fertig ist, klickt er auf „Benachrichtigung senden" — oder schreibt die Nachricht direkt im Dialog des Phasenwechsels
4. Das System generiert automatisch einen Entwurf je nach Arbeitsschritt, der zusammenfasst, was sich seit der letzten Benachrichtigung geändert hat
5. Der Lead kann den Entwurf bearbeiten und ergänzen
6. Erst dann wird die E-Mail an alle relevanten Teilnehmer geschickt

Das verhindert E-Mail-Spam und stellt sicher, dass Benachrichtigungen aussagekräftig und mit menschlichem Kontext versehen sind.

Die Entwürfe sind so geschrieben, dass auch Neue ohne Rückfrage mitkommen: freundlich, per „ihr“, mit der Frist im Betreff und in der Einleitung. Zu jedem Schritt steht darin, **was jetzt zu tun ist** (Warenkorb füllen, Gebinde auffüllen, abstimmen, bezahlen, Termin wählen, abholen) und **worauf alle achten** — etwa: nur bestellen, was man abnimmt; bis zur Abholung die Mails lesen; auch abstimmen, wenn man einverstanden ist, denn ohne alle Stimmen wird nicht bestellt; die Ware beim Abholen gleich prüfen und Fehlendes melden. Darunter folgt der restliche **Zeitplan** der Runde mit Abholterminen und Abholort.

**Persönlich, ohne jemanden vorzuführen**: Unter dem gemeinsamen Text steht in jeder Mail, was nur die Empfängerin oder den Empfänger betrifft — der eigene Betrag mit Verwendungszweck und PayPal-Link, solange er offen ist, die Positionen, bei denen die eigene Stimme noch fehlt, und Geld, das man zurückbekommt. So muss niemand erst in der Runde nachsehen, und niemand wird vor den anderen genannt.

**Erinnerungen** („⏰ Erinnerung: Abstimmung“ und „⏰ Erinnerung: Zahlung“) gehen nur an die, deren Stimme noch fehlt bzw. die noch zahlen müssen — der Lead löst sie per Button in der Runde aus, sieht den Text vorher und kann ihn anpassen. Sie sprechen die Person direkt an („Hallo, …“) und bleiben kurz.

**Beim Abbrechen** steht der Grund aus dem Dialog automatisch in der Nachricht an die Gruppe.

## Email-Vorlagen

Auch für die Kommunikation mit Lieferanten werden für die verschiedenen Aktionen Emails generiert: die erste Preisanfrage, eine Erinnerung, wenn die Antwort ausbleibt, und die Bestellung — jeweils mit den Artikelnummern des Lieferanten und der Kundennummer der Gruppe, so dass nicht aus Versehen wichtige Eckpunkte vergessen werden. Kundennummer und ob die Gruppe selbst abholt, hinterlegt ein Moderator pro Lieferant — bei geteilten Lieferanten für jede Gruppe eigen.
