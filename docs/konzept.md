# wp_tax_label — Konzept

Stand 2026-11-10 · vor 1.0 · Grundlage D-1292, D-1293, D-1294 ([Log](https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/NewConcept/90-decision-log.md)) und Stefans Antworten im Thread «Label-Modul mit Etiketten-Editor bauen» vom 10.11.2026.

Das Modul übernimmt **alles zum Etikett**: Editor, Layout, Renderer, Druckdialog und die Etiketten-Abilities. Installiert hängt es sich in die Taxonomy-Logistik ein; fehlt es, zeigen die Gastseiten keinen Druckknopf.

## 1 · Stufen

```mermaid
flowchart LR
  S1["Stufe 1 · Etikett visuell bauen"] --> S2["Stufe 2 · Etikett füllen"] --> S3["Stufe 3 · A4-Dokumente"]
```

| Stufe | Inhalt | Status |
|---|---|---|
| 1 | Umzug aus Modeller und Lager, Editor mit Vorschau und JSON, neue Elemente | **dieses Paket** |
| 2 | Felder füllen: Feldauswahl im Element, Ersatzregeln «wenn A leer, dann B», je Knoten | offen (Abschnitt 8) |
| 3 | A4-Dokumente mit wiederkehrenden Zeilen (Rechnung, Stückliste, Bestückungsliste), Logo-Galerie | Version 2 |

## 2 · Was wohin gehört (D-1292)

```mermaid
flowchart LR
  subgraph M["Modeller (bleibt)"]
    J["Druckaufträge · Druckdienst · REST"]
    SC["Scanner (Etikettenarten melden die Module, D-1632)"]
    R["Sätze im Knoten «Etiketten»"]
    D["ModelDoor"]
  end
  subgraph L["wp_tax_label"]
    E["Editor"]
    RE["Renderer (PDF + SVG)"]
    B["Druckdialog"]
    A["Abilities taxmod-label/…"]
  end
  E --> RE
  B --> RE
  L -- "nur über" --> D
  D --> R
  D --> J
```

- **Zieht ins Modul:** LabelDocument, LabelElement, LabelLayout, LabelFormat, LabelTemplate, LabelContent, FilledLabel, PdfDocument, HelveticaMetrics, QrCode, ReedSolomon, LabelPrinter, LabelButton, LabelPreview, LabelPrint, Ability `print-label`; aus dem Lager LabelTemplates, LabelContents, LabelChanges, LabelAbilities.
- **Bleibt im Modeller:** Druckaufträge samt Druckdienst und REST, Scanner, die Etiketten-Sätze. Die Etikettenarten (Buchstabe vor der ID) meldet das Lager über `taxmod_label_kinds` (D-1632); dieses Modul prüft Codes dagegen (`LabelKinds`).
- **Zugriff** auf Sätze und Druckaufträge nur über `ModelDoor` (D-1292).
- **Andocken:** Die Gastseite fragt einen benannten Filter (`taxmod_label_button`, `taxmod_config_tabs`); das Modul beantwortet ihn. Eine neue Andockstelle wird beim Architektur-Thread angefragt.

Übergang: erst das Modul vollständig und geprüft, dann Modeller und Lager **in einem Einspielvorgang** ohne Etikettencode, sonst antworten zwei Handler auf `taxmod_label_button`.

## 3 · Das Etikett

Ein Etikett ist ein Satz im Knoten «Etiketten» (D-1153). Die Maße bleiben Felder (Breite, Höhe, Rolle, Anzahl). Das Layout-JSON speichert nur die Elemente (Stefan 10.11.: «Felder, JSON zeigt sie»).

```mermaid
flowchart LR
  F["Felder: Breite · Höhe · Rolle · Anzahl"] --> V["Code-Editor zeigt «label»-Kopf"]
  J["Feld Layout-JSON: elements"] --> V
  V -- "Speichern" --> F
  V -- "Speichern" --> J
```

Der Code-Editor zeigt beides als ein Dokument. Beim Speichern geht der Kopf zurück in die Felder, die Elemente ins Layout-Feld. So gibt es jede Angabe genau einmal.

```json
// CONTRACT — was der Code-Editor zeigt
{
  "label": { "w": 62, "h": 30, "roll": 62, "copies": 1 },
  "elements": [
    { "type": "qr", "field": "code", "x": 3, "y": 3, "w": 24, "h": 24 },
    { "type": "text", "field": "title", "x": 30, "y": 3, "w": 29, "h": 12, "pt": 28, "bold": true, "fit": "shrink" }
  ]
}
```

Ein gespeichertes Layout im alten Format (nur eine Liste von Elementen, deutsche Schlüssel wie `typ`, `feld`) wird weiter gelesen.

**Drehen** ist nur eine Ansicht im Editor. Wie gedreht gedruckt wird, entscheidet der Drucker (D-1191, Stefan 10.11.: «Nur Ansicht»).

## 4 · Elemente

| Typ | Zweck | Eigene Eigenschaften |
|---|---|---|
| `text` | Feldwert oder fester Text | `field` oder `text`, `pt`, `bold`, `lines`, `center`/`right`, `bottom`, `short`, `fit`, `turn` (0/90/180/270 Grad im Uhrzeigersinn, D-1687) |
| `qr` | QR-Code (wie heute) | `field`, `caption` (alle Codes, D-1686: Wert unten/oben/links/rechts, Größe `pt`, `bold`) |
| `datamatrix` | DataMatrix ECC 200, klein und dicht | `field` |
| `code128` | 1D-Code, liest jeder Scanner | `field`, `human` (Klartext darunter) |
| `ean13` | Handelsware, 12/13 Ziffern | `field`, `human` |
| `code39` | alte Scanner, Industrie | `field`, `human` |
| `image` | Bild/Logo aus der WP-Mediathek | `media` (`media:<id>`), `keep` (Seitenverhältnis) |
| `line` | waagrechte oder senkrechte Linie, Schnittmarke (D-1237): ein gefüllter Balken über die Box | — |
| `rect` | Rahmen, ein Rechteck aus vier Linien | `stroke` (Strichstärke in mm, Standard 0,3) |

Alle Elemente haben `x`, `y`, `w`, `h` in mm ab der linken oberen Ecke, dazu `example` (Beispielwert für die Vorschau, D-1154).

**Text und Rahmen** (Stefan 10.11.):

| `fit` | Verhalten |
|---|---|
| `shrink` (Standard) | Die Schrift wird kleiner, bis der Text in den Rahmen passt. Mit `lines` > 1 (Stefan 12.12.2026): erst auf die Zeilen umbrechen, ein Wort ab 12 Buchstaben, das breiter als die Zeile ist, an einer Silbe trennen; erst danach verkleinern. Passt es auch bei 7 pt nicht, bleiben die Zeilen stehen und die letzte endet mit «…». Teilenummern (mit Ziffern) werden nicht an Silben getrennt. |
| `grow-down` | Die Schrift bleibt bei `pt`, der Text bricht um, der Rahmen wird höher. |
| `grow-right` | Die Schrift bleibt bei `pt`, eine Zeile, der Rahmen wird breiter. |

Wächst ein Rahmen über das Etikett hinaus, ist das ein Fehler (Abschnitt 6).

**Bilder** kommen nur aus der Mediathek (Stefan 10.11.). Die Grenzschicht löst `media:<id>` in eine Datei auf; der Kern bekommt nur die Bytes. Erlaubt sind JPEG und PNG.

### Scanbarkeit

Stefan 10.11.: Ein Code war einmal zu klein zum Scannen, und die Drucker lösen nicht immer hoch auf. Der Renderer sichert deshalb ab:

```mermaid
flowchart LR
  W["Box des Codes"] --> M["Modulbreite = Box ÷ Module"]
  D["Druckerauflösung (dpi)"] --> R["auf ganze Druckpunkte abrunden"]
  M --> R --> C{"≥ Mindestmaß?"}
  C -- ja --> P["zeichnen, mittig in der Box"]
  C -- nein --> F["Fehler im Editor, Druck verweigert"]
```

- **Ganze Druckpunkte:** Jedes Modul (QR, DataMatrix) und jeder schmale Balken (1D) ist eine ganze Zahl von Druckpunkten breit. Sonst rundet der Drucker ungleich, und Balken verschmelzen.
- **Mindestmaß:** 2D-Modul mindestens 3 Punkte und 0,33 mm; schmaler 1D-Balken mindestens 2 Punkte und 0,25 mm. Darunter meldet der Editor einen Fehler und der Druck wird verweigert.
- **Ruhezone:** QR 4 Module, DataMatrix 1 Modul, 1D 10 schmale Balken links und rechts. Sie zählt zur Box; der Code wird kleiner, nicht die Ruhezone.
- **Fehlerkorrektur:** QR mindestens Stufe M; DataMatrix ECC 200 hat sie fest eingebaut.
- **Auflösung:** Ohne bekannten Drucker rechnet der Editor mit 203 dpi, dem schlechtesten Drucker im Haus (Phomemo).

## 5 · Ein Renderer, zwei Zeichenflächen

```mermaid
flowchart LR
  L["LabelLayout + Werte"] --> D["LabelDrawing"]
  D --> C{"Canvas"}
  C --> P["PdfCanvas → Druck"]
  C --> S["SvgCanvas → Editor-Vorschau"]
```

Die Barcode-Logik und die Textanpassung gibt es nur einmal, in PHP. Der Editor holt die Vorschau als SVG per REST. Was der Editor zeigt, ist also genau das, was gedruckt wird. Das ist der «Editor-Renderer» aus Stefans Wunsch.

```php
// CONTRACT
interface Canvas
{
    public function page(float $widthMm, float $heightMm): void;
    public function rectangle(float $xMm, float $yMm, float $wMm, float $hMm): void;
    public function text(float $xMm, float $baselineMm, string $text, float $pt, bool $bold): void;
    public function image(float $xMm, float $yMm, float $wMm, float $hMm, Picture $picture): void;
}
```

Barcodes zeichnen sich als Rechtecke (Module oder Balken), wie der QR-Code heute.

## 6 · Der Editor

Ort: **Einstellungen › Druck › Etiketten**, wo heute die Etikettenvorlagen sind (Stefan 10.11.). Seite über `ListPage::page`, eigenes JavaScript ohne Build und ohne CDN (D-1292).

```mermaid
flowchart LR
  T["Werkzeugleiste: Öffnen · Neu · Kopieren · Speichern · Drehen · PDF"] --- V
  P["Palette: Text · QR · DataMatrix · Code128 · EAN-13 · Code39 · Bild · Linie · Rahmen"] --> V["Vorschau (SVG, mm-Raster)"]
  V <--> E["Eigenschaften des gewählten Elements"]
  V <--> J["Code-Editor (JSON)"]
  J --> F["Fehlerliste"]
```

- **Ziehen und Ablegen:** Element aus der Palette auf die Vorschau ziehen; verschieben, Größe an den Griffen ändern; Raster 0,5 mm; Pfeiltasten verschieben um 0,5 mm.
- **Rollen:** Häkchen je Rolle; angehakt erlaubt die Rolle das Etikett, abgehakt verlässt es sie (Stefan 10.11.: «was hin kann sollte auch weg können»).
- **Etikett-Einstellungen** als Eingabefelder über der Vorschau: Breite, Höhe, Rolle, Anzahl. Sie schreiben sofort in den «label»-Kopf des JSON (Stefan 10.11.: «soll der Nutzer natürlich nicht ins JSON eintippen»). Niemand muss JSON tippen; wer will, kann es.
- **Eigenschaften:** Feld oder fester Text, Schriftgröße, fett, Ausrichtung, `fit`, Beispielwert; Bild über die Mediathek-Auswahl.
- **Code-Editor:** zeigt das JSON aus Abschnitt 3 und folgt jeder Änderung in der Vorschau, und umgekehrt.
- **Fehler** zeigt der Editor sofort, mit Zeile und Element. Ein Etikett mit Fehlern lässt sich nicht speichern.
  - JSON nicht lesbar (mit Zeilennummer)
  - Element ragt über das Etikett
  - Code-Wert passt nicht (EAN-13 braucht 12 oder 13 Ziffern; Code39 nur A–Z, 0–9, `-. $/+%`)
  - Bild fehlt in der Mediathek
- **Öffnen / Neu / Kopieren:** Liste der Etiketten nach Kategorie; Kopieren legt einen neuen Satz in derselben Kategorie an.
- **Drehen:** dreht nur die Ansicht in 90°-Schritten.
- **PDF:** das echte Etikett als PDF mit Beispielwerten, ohne Druck.
- **Rückgängig:** jeder Schritt im Editor lässt sich zurücknehmen; Löschen eines Etiketts gibt das alte Etikett für «Wiederherstellen» zurück (wie `label-remove` heute).

## 7 · Abilities und Andockstellen

| Heute | Neu |
|---|---|
| `taxmod-stock/labels` | `taxmod-label/labels` |
| `taxmod-stock/label-save` | `taxmod-label/label-save` |
| `taxmod-stock/label-remove` | `taxmod-label/label-remove` |
| `taxmod/print-label` | `taxmod-label/print` |
| — | `taxmod-label/preview` (SVG oder PDF eines Layouts) |

Druckaufträge-Abilities (`print-jobs`, `print-job`) bleiben im Modeller und behalten ihre Namen.

Andockstellen (D-1292, D-1294):

| Filter | Wer fragt | Was das Modul antwortet |
|---|---|---|
| `taxmod_label_button` | Gastseiten (Modeller, Lager …) | den Druckknopf mit Dialog |
| `taxmod_logistics_pages`, Bereich `print` | Lager-Menü | die Seite «Druck › Etiketten» |
| `taxmod_print_render` | Druckaufträge ohne fertiges PDF («Nochmal drucken») | das PDF |
| `taxmod_label_for` | Ability `taxmod-label/print` | der Besitzer des Codes (Lager: M-, P-, O-, K-) baut das Etikett wie sein Dialog (D-1235) |

**Der Dialog in einer Liste (D-1494).** Eine Liste zeichnet den Druckknopf je Zeile. Bietet der Dialog die Etiketten und Drucker des Katalogs an, trägt die Zeile nur, was ihr eigen ist: Code, Titel, Satz und die Werte des Moduls. Das gewählte Etikett füllt der Server beim Drucken aus demselben Katalog, und er prüft dort, ob die Rolle des Druckers es erlaubt und ob der Drucker zum Arbeitsplatz der Person gehört (D-1502). Bringt eine Gastseite eine eigene Vorlage mit (D-1153), postet der Dialog wie bisher die gefüllten Dokumente.

```mermaid
flowchart LR
  Z["Zeile: Code · Titel · Satz · Werte · Wahl"] -- "Drucken / Vorschau" --> S["Server"]
  K["Katalog (Etiketten, Drucker)"] --> S
  S --> D["gefülltes Etikett → PDF / Druckauftrag"]
```

Gemessen 2026-11-20 mit den acht Materialetiketten und vier Druckern der Seite: 17,6 KB → 3,8 KB je Knopf. Geprüft von `scripts/dev/label-button-check.php`.

Freigegeben mit D-1296:

| Filter | Wer fragt | Wer antwortet |
|---|---|---|
| `taxmod_label_users` | Etiketten-Liste, Löschen | das Lager: Etikett-Id ⇒ Namen der Platzarten, die damit drucken; einmal je Seite gefragt (CD-7) |

Der Editor spricht über zwei REST-Wege `taxmod-label/v1/preview` und `…/save` (REST-Nonce, Recht des Modellers), die dieselbe Arbeit tun wie die Abilities.

Druckaufträge legt das Modul über `ModelDoor::queuePrint($pdf, $format, $code, $title, $copies, $delivery)` an; der Modeller speichert das fertige PDF und liefert es dem Druckdienst unverändert (D-1294).

**Porto-PDF auf 62 mm (D-1507).** Ein Porto-PDF, also das DHL-Etikett aus eBay oder eine im Post-Shop gekaufte Internetmarke, wird im Browser gelesen, auf seinen bedruckten Bereich zugeschnitten, gedreht und auf das 62-mm-Band des QL-810W gedruckt. Das PDF wird nicht hochgeladen und nicht gespeichert, und gedruckt wird nur auf Klick. Das Modul meldet dafür das Script `taxmod-label62` an, mit pdf.js in fester Version und lokal ausgeliefert. eBay und Versand hängen es nur über diesen Namen an. Fehlt das Etikettenmodul, zeigen sie keinen Knopf.

```mermaid
flowchart LR
  E["eBay: Link aus der DHL-Mail"] --> J["taxmod-label62 (Browser)"]
  V["Versand: PDF-Datei wählen"] --> J
  J -- "zuschneiden · drehen" --> D["Druckdialog 62 × 100 mm"]
```

Die Maße 62 mm Band, 58 mm Druckbreite, 100 mm Seite, 300 dpi und 12 mm Lücke prüft `tests/Core/Label62ScriptTest.php`.

**Ein Baustein zum Wählen und Lesen (D-1511).** Gleiche Funktion, gleicher Baustein: Wählen und Lesen eines Porto-PDF gibt es nur hier. Im Browser liefert `taxmodLabel62.pick()` die gewählte Datei und `taxmodLabel62.lines(datei)` den gedruckten Text als Zeilen von oben nach unten. Auf dem Server liest `PostageText` (vorher `LabelText` im eBay-Modul) die Zeilen, für andere Module über den Filter `taxmod_label_pdf_text`. Was die Zeilen bedeuten (Empfänger, Preis, Sendungsnummer), entscheidet das Modul, das sie braucht. Kein anderes Modul öffnet ein PDF selbst; das prüft der Wächter `standard-blocks-check` (Regel 3).

**Porto-PDF wird gespeichert (D-1513).** Stefan 20.11. 16:23: «Kannst du es dann nicht einfach speichern?» Es gibt einen Speicher für Porto-PDFs, hier im Etikettenmodul (`PostageStore`). Er versiegelt jedes PDF mit dem Tresor der Seite und legt es in `wp-content/taxmod-postage/` ab, das fürs Web gesperrt ist. Andere Module erreichen ihn nur über Filter und Aktionen und einen eigenen Schlüssel: `taxmod_postage_put` (Schlüssel, PDF → true oder Grund), `taxmod_postage_get`, `taxmod_postage_keys`, `taxmod_postage_printed`, `taxmod_postage_delete`. Er nimmt nur PDFs bis 2 MB. Die Marke trägt die Anschrift des Empfängers, deshalb geht ein PDF 14 Tage nach dem ersten Druck (täglich per WP-Cron). Ein ungedrucktes bleibt, bis es gedruckt oder gelöscht wird. Gespeichert wird nur auf Klick. Das ersetzt den Satz aus D-1507, dass das PDF nicht hochgeladen wird.


```mermaid
flowchart LR
  P["pick() · Datei"] --> L["lines() · Browser"]
  M["PDF vom Server (Mail, DHL-Link)"] --> S["PostageText · Filter"]
  L --> X["Versand: Felder füllen"]
  S --> Y["eBay: Etikett zur Sendung"]
```

**Porto über den Druckdienst (D-1517).** Stefan 20.11. 17:04: «jetzt mal aufs moderne Drucken umstellen … nur ein Bild in das Etikett». `taxmodLabel62.run` schneidet das Porto-PDF im Browser zu wie bisher. Hat der Arbeitsplatz der Person einen Standarddrucker (D-1502), geht das zugeschnittene Bild als PNG an den einen Endpunkt `PostagePrint`. Der prüft Recht, Nonce und Bild (nur PNG, höchstens 5 MB, plausible Größe). `PostageLabel` legt das Bild auf ein 100-mm-Etikett quer über die Rolle, so groß wie der Browser-Druck es hatte, und `ModelDoor::queuePrint` gibt es als Auftrag an diesen Drucker. Ohne Standarddrucker, bei Ablehnung oder bei einem fehlgeschlagenen Auftrag druckt der Browser wie bisher, mit Hinweis. Versand und eBay ändern nichts: sie rufen nur `taxmodLabel62.run`. Stefan 20.11. 18:28: «eigentlich müsste ja der Druckdialog kommen … der Drucker … mit der Voransicht». Vor dem Senden fragt deshalb immer der Druckdialog des Moduls (`PostagePrint::dialog`, Standard-Dialog mit Titelleiste): Drucker zur Wahl (die des Arbeitsplatzes, sein Standarddrucker vorgewählt; ohne Arbeitsplatz alle), Vorschau des zugeschnittenen Etiketts, «Drucken» und «Abbrechen»; «Ohne Drucker» druckt im Browser wie bisher. Der Server nimmt nur einen Drucker, den der Dialog anbietet. Abbrechen druckt nichts; `run` antwortet dann `false`. Gedruckt wird nur auf Klick. Fertige Aufträge entfernt die Aufbewahrung der Druckaufträge im Modeller (D-1307); ein Nachdruck kommt aus dem Porto-Speicher (D-1513).

```mermaid
flowchart LR
  K["Klick"] --> R["run(): PDF → Bild"]
  R -->|Drucker da| D["Druckdialog: Drucker, Vorschau"] -->|Drucken| E["PostagePrint: Recht → Nonce → PNG → Drucker"] --> Q["queuePrint · Druckdienst"]
  R -->|keiner / Fehler| B["Browser-Druck"]
```

## 8 · Stufe 2 — Felder füllen (offen)

Heute: ein Element liest ein Feld des Satzes nach Namen (D-1160), «A|B» nimmt das erste gefüllte (D-1217). Feste Felder wie `code`, `title`, `subtitle`, `inhalt` setzt der jeweilige Aufrufer im Code.

Zu entscheiden, bevor gebaut wird:

- Feldauswahl im Editor aus den Feldern des Knotens, statt Namen zu tippen.
- Ersatzregeln: Kette von Quellen, «wenn A leer, dann B».
- Regeln je Knoten: «ist es ein Widerstand, dann Widerstandswert».
- Woher die festen Felder (`code`, `title`, `inhalt`) kommen, wenn nicht aus dem Code.

## 9 · Stufe 3 — Dokumente (Version 2)

Dasselbe Layout auf A4, mit einem Bereich, der sich je Zeile wiederholt (Rechnung, Stückliste) und Seitenumbruch. Logo-Galerie. Druck über dieselben Druckaufträge (D-1292).

## 10 · Annahmen (nicht vom Konzept gedeckt)

- Raster 0,5 mm und Pfeiltasten-Schritt 0,5 mm.
- `human` (Klartext unter 1D-Codes) ist standardmäßig an; eine `caption` ersetzt ihn.
- D-1686: Beschriftung links/rechts steht waagerecht neben dem Code; ein Matrix-Code bleibt quadratisch und rückt mit der Beschriftung zur Mitte.
- D-1687: Ein gedrehter Text behält seinen Rahmen auf dem Etikett; Breite und Höhe gelten für ihn vertauscht (er läuft an der langen Seite entlang).
- PNG mit Transparenz wird auf Weiß gelegt.
- Mindestmaße für Codes (3 Punkte/0,33 mm 2D, 2 Punkte/0,25 mm 1D) und 203 dpi als Vorgabe.
- Feste Texte (`text` statt `field`) sind Daten des Etiketts, keine Software-Texte (AR-2).
- Neues Etikett ohne Größe-Schlüssel bekommt «BreitexHöhe» (z. B. `62x30`).
- Die Auflösung zum Prüfen ist im Editor wählbar (203 / 300 / 600 dpi und die der Drucker); sie kommt aus dem vorhandenen Feld «Auflösung (dpi)» des Druckers (`printer_dpi`, D-1296); leer heißt 203 dpi.
- Der Druckknopf des Moduls antwortet mit Priorität 20, damit er bis zum Einspielen ohne Etikettencode im Modeller gewinnt.
- Ein Bild wird nur gelesen, wenn es höchstens 4 MB hat.
- D-1517: Das Porto-Etikett ist immer 100 mm lang (die Seite, die der Brother-Treiber für Endlosband nimmt); ein längeres Etikett für große DHL-Labels ist nicht gebaut.
- D-1517: Der Versatz für Drucker, die mitten im Kopf anfangen (D-1190, Phomemo), wird beim Porto-Etikett nicht angewandt.
- D-1517: Der Browser wartet höchstens 30 s auf «gedruckt»; danach geht die Seite weiter und der Auftrag druckt, sobald der Druckdienst ihn holt.
