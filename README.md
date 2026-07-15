# KnowledgeGathering 🧠

*A self-hosted PHP web app for gathering knowledge (notes, photos, documents, links) and turning it into a browsable, linked knowledge base — powered by Claude. UI and generated content are in Dutch.*

KnowledgeGathering is een webapp waarmee je snel kennis vastlegt, waar die ook vandaan komt — een lezing, boek, artikel, gesprek, onderzoek of je eigen werk: typ een notitie, maak een foto van een sheet of poster, upload een PDF of plak een link. Claude zet dat materiaal om in losse, doorzoekbare **kennisconcepten** die onderling verbonden zijn — samen vormen ze een kennisgraaf die je kunt doorbladeren, visualiseren en exporteren.

De kennis wordt opgeslagen als **Open Knowledge Format (OKF v0.1)**: gewone markdown-bestanden met YAML-frontmatter in een mappenstructuur. Geen database, geen vendor lock-in — je kennis is altijd van jou en blijft leesbaar met elke teksteditor.

## Wat kan het?

- **Vastleggen**: notities, foto's (ook direct met de telefooncamera), PDF's, Word-documenten, tekstbestanden en URL's.
- **AI-verwerking**: Claude destilleert er herbruikbare concepten uit, kiest domeinen, legt kruisverbanden met eerdere concepten en schrijft alles als nette markdown.
- **Online onderzoek** (optioneel per vastlegging): Claude zoekt context op het web, bijvoorbeeld eerder werk van sprekers.
- **Personenlijst**: één klik verzamelt alle genoemde personen uit je kennisbank, ontdubbeld, met rol en bronverwijzingen — optioneel verrijkt met gevonden profiel-links.
- **Kennisgraaf**: interactieve visualisatie van alle concepten en hun verbindingen, plus een domeinkaart.
- **Export**: download de complete OKF-bundel van een project als zip.
- **Meerdere projecten**: elk onderwerp krijgt zijn eigen kennisbank.
- **Mobielvriendelijk**: gebouwd om op je telefoon te gebruiken terwijl je rondloopt.

## Vereisten

- **PHP 8.0 of hoger** met de extensies:
  - `curl` (Anthropic API-calls en het ophalen van URL's)
  - `zip` (export en het lezen van .docx-bestanden)
  - `fileinfo` (bestandstypen herkennen)
  - `mbstring` (tekstverwerking)
  - `gd` (optioneel maar aanbevolen: verkleint te grote foto's automatisch)
- **Apache** met `mod_rewrite` en `mod_headers` (voor de meegeleverde `.htaccess`), óf nginx met de regels uit [Beveiliging](#beveiliging).
- Een **Anthropic API-key** — aan te maken op [console.anthropic.com](https://console.anthropic.com/). Let op: het gebruik van de API kost geld (zie [Kosten](#kosten)).
- Werkt prima op **shared hosting** (alleen FTP-toegang is genoeg): geen Composer, geen database, geen shell nodig.

## Installatie

1. **Download de code**: clone deze repository of download de zip via de groene *Code*-knop op GitHub.

2. **Upload alle bestanden** naar je webserver, bijvoorbeeld naar `public_html/kennis/`. De app werkt in elke (sub)map.

3. **Maak het configuratiebestand aan**: kopieer `.env.example` naar `.env` (in dezelfde map als `config.php`) en vul in:

   ```
   ANTHROPIC_API_KEY=sk-ant-...     # je eigen Anthropic API-key
   APP_PASSWORD=kies-een-sterk-wachtwoord
   ```

4. **Controleer de schrijfrechten**: de map `data/` moet beschrijfbaar zijn voor de webserver. Op de meeste shared hosting is dat standaard zo; anders zet je de rechten van `data/` op `755` of `775` via je FTP-programma.

5. **Klaar.** Open de map in je browser (bijvoorbeeld `https://jouwdomein.nl/kennis/`), log in met het wachtwoord uit je `.env`, maak een project aan en leg je eerste notitie of foto vast.

### Lokaal draaien (testen)

```bash
cp .env.example .env    # en vul ANTHROPIC_API_KEY + APP_PASSWORD in
php -S localhost:8000
```

Open daarna http://localhost:8000. Let op: de ingebouwde PHP-server negeert `.htaccess`; gebruik dit alleen lokaal, niet voor productie.

## Configuratie

Alle instellingen staan in `.env`:

| Variabele | Verplicht | Uitleg |
|---|---|---|
| `ANTHROPIC_API_KEY` | ja | Je Anthropic API-key. |
| `APP_PASSWORD` | ja | Het wachtwoord waarmee gebruikers inloggen. Er is één gedeeld wachtwoord voor de hele app. |
| `CLAUDE_MODEL` | nee | Ander Claude-model. Standaard `claude-opus-4-8` (beste kwaliteit); `claude-sonnet-5` is sneller en goedkoper. |
| `INGEST_TOKEN` | nee | Bearer-token voor het programmatische invoer-endpoint (`api/ingest.php`). Leeg = uitgeschakeld. |

## Kosten

Elke vastlegging doet één API-call naar Anthropic; de personenlijst en "online onderzoek" doen zwaardere calls (met webzoeken). Met het standaardmodel (Opus) kost een dag intensief verzamelen met tientallen vastleggingen doorgaans enkele euro's tot ruim tien euro aan API-verbruik, afhankelijk van hoeveel foto's en PDF's je verwerkt. Wil je goedkoper werken, zet dan `CLAUDE_MODEL=claude-sonnet-5` in je `.env`. Je kunt in de [Anthropic Console](https://console.anthropic.com/) een uitgavenlimiet instellen.

## Het Open Knowledge Format (OKF)

Per project ontstaat deze structuur in `data/projects/<project>/okf/`:

```
okf/
├── index.md                  # overzicht van alle domeinen en concepten
├── ai-onderwijs/             # een domein (map)
│   ├── adaptief-leren.md     # een concept (markdown + YAML-frontmatter)
│   └── ...
├── tools/
├── personen/                 # automatisch gegenereerde persoonsprofielen
└── _media/                   # originele foto's en bronbestanden
```

Eén concept = één markdown-bestand. De frontmatter bevat type, titel, beschrijving, tags en verwijzingen naar verwante concepten; markdown-links tussen bestanden vormen de kennisgraaf. De export-zip bevat exact deze structuur, dus de bundel is direct bruikbaar in bijvoorbeeld Obsidian of op GitHub.

## Programmatische invoer (optioneel)

Voor gevorderd gebruik zijn er twee endpoints om kant-en-klare concepten in te schieten zonder AI-tussenstap:

- **`api/ingest.php`** — authenticatie met `Authorization: Bearer <INGEST_TOKEN>`. Kan ook projecten aanmaken en de bestaande concepten uitlezen (GET). Handig voor koppelingen met eigen scripts of agents.
- **`api/import.php`** — zelfde login-sessie + CSRF-token als de webapp; idempotent (bestaande concepten worden overgeslagen).

Het verwachte JSON-formaat staat in het commentaar boven in beide bestanden.

## Beveiliging

- Er is **één gedeeld wachtwoord** (geen gebruikersbeheer). Deel het alleen met wie mee mag verzamelen, en gebruik de app achter **HTTPS** — anders gaat het wachtwoord leesbaar over de lijn.
- De meegeleverde `.htaccess` schermt `data/` (je verzamelde kennis en uploads) en `.env` (je API-key) af. **Draai je nginx**, dan werkt `.htaccess` niet en moet je dit zelf blokkeren:

  ```nginx
  location ~ ^/pad-naar-app/data/  { return 404; }
  location ~ /\.(env|git|htaccess) { return 404; }
  ```

- Controleer na installatie of `https://jouwdomein.nl/kennis/data/projects.json` en `https://jouwdomein.nl/kennis/.env` een 404 geven.
- Media (foto's) worden alleen via een ingelogde sessie geserveerd (`api/media.php`).

## Problemen oplossen

| Probleem | Oplossing |
|---|---|
| "Let op: geen API-key gevonden op de server." | `.env` ontbreekt, staat in de verkeerde map (moet naast `config.php`) of `ANTHROPIC_API_KEY` is leeg. |
| "APP_PASSWORD is niet ingesteld op de server" | Vul `APP_PASSWORD` in je `.env` in. |
| Vastleggen geeft een fout over de API | Controleer je API-key en het tegoed/de limiet in de Anthropic Console. |
| Project of concepten "kwijt" | De app herstelt de index automatisch uit de mappen op schijf; controleer of `data/` beschrijfbaar is. |
| Foto-upload mislukt | Vergroot `upload_max_filesize` en `post_max_size` in PHP (bijv. naar 20M); veel hosters bieden hiervoor een instelling in het controlepaneel. |

## Licentie

[MIT](LICENSE) — vrij te gebruiken, aan te passen en te delen.
