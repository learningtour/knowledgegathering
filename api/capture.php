<?php
/**
 * KnowledgeGathering — capture-endpoint.
 * Ontvangt een notitie en/of foto's/documenten (multipart) en laat Claude
 * (Opus 4.8) er één of meer OKF-concepten van maken. Slaat die op als markdown.
 */
require_once __DIR__ . '/../lib.php';
kgRequireLogin();
kgRequirePost();
kgRequireCsrf();

// Geef de sessievergrendeling meteen vrij: de Claude-call duurt lang en zou
// anders álle andere requests van deze gebruiker (nieuwe foto's, notities,
// concepten laden) blokkeren tot hij klaar is. Na de auth-checks hebben we de
// sessie niet meer nodig.
session_write_close();

@set_time_limit(300);
ignore_user_abort(true); // verwerking afmaken ook als de gebruiker doorgaat

$projectId = trim((string)($_POST['project'] ?? ''));
$project = kgFindProject($projectId);
if (!$project) kgJson(['error' => 'Onbekend project'], 404);

$note    = trim((string)($_POST['text'] ?? ''));
$context = trim((string)($_POST['context'] ?? ''));
$urlsRaw = trim((string)($_POST['urls'] ?? ''));
$research = !empty($_POST['research']) && $_POST['research'] !== 'false' && $_POST['research'] !== '0';

// --- Inhoudblokken voor Claude opbouwen -----------------------------------
$content = [];
$savedFiles = [];          // alle bewaarde media (relatief t.o.v. okf-root)
$imageSources = [];        // alleen afbeeldingen, voor weergave op de conceptpagina
$attachmentSummary = [];
$sourceUrls = [];          // opgehaalde bron-URL's

// Media in de OKF-bundel zelf, zodat de foto bij de kennis hoort en meegaat
// in de export. Web-toegang loopt via api/media.php (data/ is afgeschermd).
$mediaDir = kgProjectOkfDir($projectId) . '/_media';
@mkdir($mediaDir, 0775, true);

$IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
$MAX_IMAGE_BYTES = 5 * 1024 * 1024;

if (!empty($_FILES['files'])) {
    $files = $_FILES['files'];
    $count = is_array($files['name']) ? count($files['name']) : 0;
    for ($i = 0; $i < $count; $i++) {
        if (($files['error'][$i] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) continue;
        $tmp  = $files['tmp_name'][$i];
        $name = $files['name'][$i];
        $type = mime_content_type($tmp) ?: ($files['type'][$i] ?? 'application/octet-stream');
        $bytes = file_get_contents($tmp);
        if ($bytes === false) continue;

        // Bewaar het origineel voor herkomst (in de bundel onder _media/).
        $safeName = date('Ymd-His') . '-' . substr(bin2hex(random_bytes(3)), 0, 6) . '-'
            . kgSlug(pathinfo($name, PATHINFO_FILENAME)) . '.' . strtolower(pathinfo($name, PATHINFO_EXTENSION) ?: 'bin');
        @file_put_contents($mediaDir . '/' . $safeName, $bytes);
        $relMedia = '_media/' . $safeName;
        $savedFiles[] = $relMedia;

        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        if (in_array($type, $IMAGE_TYPES, true)) {
            $imageSources[] = $relMedia;
            $mediaType = $type;
            if (strlen($bytes) > $MAX_IMAGE_BYTES) {
                $shrunk = kgShrinkImage($bytes, $type, $MAX_IMAGE_BYTES);
                if ($shrunk) { $bytes = $shrunk; $mediaType = 'image/jpeg'; }
            }
            $content[] = [
                'type'   => 'image',
                'source' => ['type' => 'base64', 'media_type' => $mediaType, 'data' => base64_encode($bytes)],
            ];
            $attachmentSummary[] = "Foto: $name";
        } elseif ($type === 'application/pdf' || $ext === 'pdf') {
            $content[] = [
                'type'   => 'document',
                'source' => ['type' => 'base64', 'media_type' => 'application/pdf', 'data' => base64_encode($bytes)],
            ];
            $attachmentSummary[] = "PDF: $name";
        } elseif ($ext === 'docx') {
            $text = kgExtractDocx($tmp);
            if ($text !== '') {
                $content[] = ['type' => 'text', 'text' => "Document ($name):\n\n" . $text];
                $attachmentSummary[] = "Word-document: $name";
            }
        } elseif (in_array($ext, ['txt', 'md', 'markdown', 'csv', 'json', 'log', 'rtf'], true) || strpos($type, 'text/') === 0) {
            $text = mb_substr($bytes, 0, 100000);
            $content[] = ['type' => 'text', 'text' => "Bestand ($name):\n\n" . $text];
            $attachmentSummary[] = "Bestand: $name";
        } else {
            $attachmentSummary[] = "Bijlage (niet ingelezen): $name";
        }
    }
}

if ($note !== '') {
    $content[] = ['type' => 'text', 'text' => "Notitie van de gebruiker:\n\n" . $note];
}

// Bron-URL's: ophalen, tekst extraheren en als bron meegeven aan Claude.
// URL's mogen los in het urls-veld staan of tussen de notitie-tekst.
$urlCandidates = [];
foreach (preg_split('/[\s,]+/', $urlsRaw . ' ' . $note) as $tok) {
    $tok = trim($tok);
    if (preg_match('~^https?://~i', $tok)) $urlCandidates[] = rtrim($tok, '.,);');
}
$urlCandidates = array_slice(array_values(array_unique($urlCandidates)), 0, 5);
foreach ($urlCandidates as $url) {
    $page = kgFetchUrlText($url);
    if ($page !== null) {
        $sourceUrls[] = $url;
        $content[] = ['type' => 'text', 'text' => "Bron-URL ($url):\n\n" . $page];
        $attachmentSummary[] = "Link: $url";
    }
}

if (empty($content)) {
    kgJson(['error' => 'Niets om te verwerken: voeg tekst, een foto, een document of een link toe.'], 400);
}

// Bestaande concepten meegeven zodat Claude nieuwe kennis aan de graaf knoopt.
$existingConcepts = kgConcepts($projectId);
$existingDomains = [];
foreach ($existingConcepts as $c) $existingDomains[$c['domain']] = true;
$domainsHint = $existingDomains ? implode(', ', array_keys($existingDomains)) : '(nog geen)';

$conceptList = '';
foreach (array_slice($existingConcepts, 0, 200) as $c) {
    $conceptList .= "- /{$c['path']} — {$c['title']}" . (!empty($c['domain']) ? " [{$c['domain']}]" : "") . "\n";
}

$instruction = "Context van deze vastlegging: " . ($context !== '' ? $context : '(geen extra context opgegeven)') . "\n"
    . "Project: {$project['name']}" . (!empty($project['description']) ? " — {$project['description']}" : "") . "\n"
    . "Bestaande domeinen in dit project: {$domainsHint}\n";
if ($conceptList !== '') {
    $instruction .= "\nBESTAANDE CONCEPTEN in dit project (leg waar inhoudelijk relevant verbindingen):\n" . $conceptList
        . "Verbind nieuwe concepten met deze bestaande waar er een echte relatie is: gebruik hun EXACTE pad "
        . "(zoals hierboven) in het veld \"related\" én verwijs er waar passend naar in de body met "
        . "[tekst](/domein/slug.md). Verzin geen paden die niet in de lijst staan.\n";
}
if ($sourceUrls) {
    $instruction .= "Bron-URL(s) bij dit materiaal: " . implode(', ', $sourceUrls) . "\n"
        . "Zet de meest relevante bron-URL per concept in het veld \"resource\".\n";
}
if ($research) {
    $instruction .= "\nONLINE ONDERZOEK staat aan: gebruik de webzoek-tool om dit materiaal te verrijken — "
        . "zoek bv. eerder werk, publicaties of achtergrond van genoemde sprekers/organisaties, en feitelijke "
        . "context bij begrippen. Voeg waar waardevol losse concepten toe (bv. een spreker met diens eerdere werk, "
        . "of een organisatie) en verbind ze. Zet gevonden bron-URL's in \"resource\". Verzin niets; gebruik alleen "
        . "wat je echt vindt. Geef daarna ALLEEN het JSON-object terug.\n";
}
$instruction .= "\nZet het bovenstaande materiaal om in OKF-concepten. Geef ALLEEN het JSON-object terug.";
$content[] = ['type' => 'text', 'text' => $instruction];

// --- Claude aanroepen ------------------------------------------------------
$tools = $research ? [['type' => 'web_search_20250305', 'name' => 'web_search', 'max_uses' => 6]] : [];
$result = kgCallClaude(kgOkfSystemPrompt(), $content, KG_MAX_TOKENS, $tools);
if ($result['error']) {
    kgJson(['error' => $result['error']], 502);
}

$parsed = kgExtractJson($result['response'] ?? '');
if (!is_array($parsed) || empty($parsed['concepts']) || !is_array($parsed['concepts'])) {
    kgJson(['error' => 'Kon het antwoord niet als OKF-concepten lezen.', 'raw' => $result['response']], 502);
}

// --- Concepten wegschrijven (geserialiseerd t.o.v. parallelle captures) ----
$lock = kgLock();
$created = [];
foreach ($parsed['concepts'] as $c) {
    if (!is_array($c)) continue;
    if ($imageSources) $c['sources'] = $imageSources;     // foto's tonen op de conceptpagina
    if ($sourceUrls && empty($c['resource'])) $c['resource'] = $sourceUrls[0];
    $created[] = kgWriteConcept($projectId, $c);
}
if ($created) {
    kgWriteRootIndex($projectId);
    kgTouchProjectCount($projectId);
}
kgUnlock($lock);

if (empty($created)) {
    kgJson(['error' => 'Geen geldige concepten in het antwoord.'], 502);
}

kgJson([
    'ok'          => true,
    'created'     => $created,
    'attachments' => $attachmentSummary,
    'tokens'      => $result['tokens'],
]);

// ===========================================================================
// Helpers
// ===========================================================================

/** Haal een URL op en lever leesbare tekst (geen HTML/scripts). Null bij fout. */
function kgFetchUrlText(string $url): ?string {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 4,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_USERAGENT      => 'KnowledgeGathering/1.0 (+kennisapp)',
        CURLOPT_HTTPHEADER     => ['Accept: text/html,application/xhtml+xml,text/plain'],
    ]);
    $html = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $ctype = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    curl_close($ch);
    if ($html === false || $code >= 400 || $html === '') return null;

    // PDF-URL: laat de tekst-extractie zitten, geef alleen de URL als markering.
    if (stripos($ctype, 'pdf') !== false) return "(PDF-bron, niet ingelezen)";

    // Scripts/styles eruit, dan tags strippen.
    $html = preg_replace('~<(script|style|noscript|svg)\b[^>]*>.*?</\1>~is', ' ', $html);
    $html = preg_replace('~<(head)\b[^>]*>.*?</\1>~is', ' ', $html);
    $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = trim(preg_replace('/[ \t]*\n[ \t]*(\n[ \t]*)+/', "\n\n", preg_replace('/[ \t]+/', ' ', $text)));
    if ($text === '') return null;
    return mb_substr($text, 0, 60000);
}

function kgOkfSystemPrompt(): string {
    return <<<'PROMPT'
Je bent een kenniscurator die ruw materiaal (foto's van sheets, posters of
whiteboards, getypte notities, geüploade documenten, webpagina's) omzet in een
Open Knowledge Format (OKF v0.1) kennisbank in het Nederlands. Het materiaal kan
overal vandaan komen: een lezing, boek, artikel, gesprek, onderzoek of eigen werk.

OKF v0.1 kort:
- Eén concept = één markdown-bestand met YAML-frontmatter + leesbare body.
- Het bestandspad `okf/<domein>/<slug>.md` is de identiteit van het concept.
- Mapstructuur = hiërarchie; markdown-links tussen concepten = de kennisgraaf.

Jouw taak: destilleer uit het materiaal de echte, herbruikbare kennis en leg die
vast als één of meer concepten. Splits losse begrippen, methodes, tools, cijfers
of inzichten in aparte concepten als dat de kennis beter doorzoekbaar maakt.
Verzin geen feiten; blijf trouw aan het materiaal. Lees tekst op foto's letterlijk.

Kies per concept een passend `domein` (korte kleine-letter-slug, bv. "ai-onderwijs",
"sprekers", "tools", "beleid"). Hergebruik bestaande domeinen waar mogelijk.
Kies een `type` uit: Begrip, Techniek, Werkwijze, Tool, Inzicht, Citaat, Persoon,
Organisatie, Bron, Checklist, Naslag, Standaard, Maat, Formaat, Valkuil.

Antwoord UITSLUITEND met een geldig JSON-object, geen markdown eromheen:
{
  "concepts": [
    {
      "domain": "korte-domein-slug",
      "slug": "korte-concept-slug",
      "type": "Begrip",
      "title": "Menselijke titel",
      "description": "Eén zin die het concept samenvat.",
      "tags": ["trefwoord1", "trefwoord2"],
      "level": "basis | verdieping | expert",
      "related": ["/ander-domein/ander-concept.md"],
      "aliases": ["synoniem"],
      "body": "Markdown-body. Begin met '# Kern' (2-4 zinnen). Daarna verdiepende secties met ## koppen. Gebruik waar zinvol links naar verwante concepten als [tekst](/domein/slug.md). Sluit af met '## Zie ook' indien relevant."
    }
  ]
}

Regels:
- `body` is markdown als platte string (gebruik \n voor nieuwe regels).
- Maak liever meerdere scherpe concepten dan één vage.
- Als het materiaal mager is, maak dan minstens één goed concept.
- Maak MAXIMAAL 6 concepten per vastlegging; kies de belangrijkste.
- Houd elke `body` bondig: richt op 120-250 woorden, geen lange uittreksels.
- Nederlands, vakinhoudelijk correct, vlot leesbaar.
PROMPT;
}

// kgExtractJson() en kgSalvageConcepts() staan in lib.php (gedeeld).

/** Tekst uit een .docx halen (ZipArchive, geen externe libs). */
function kgExtractDocx(string $path): string {
    if (!class_exists('ZipArchive')) return '';
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) return '';
    $xml = $zip->getFromName('word/document.xml');
    $zip->close();
    if ($xml === false) return '';
    $xml = preg_replace('/<w:p[ >]/', "\n<w:p ", $xml);
    $text = strip_tags($xml);
    $text = html_entity_decode($text, ENT_QUOTES | ENT_XML1, 'UTF-8');
    return trim(preg_replace("/\n{3,}/", "\n\n", $text));
}

/** Verklein een te grote afbeelding zodat ze binnen de API-limiet past. */
function kgShrinkImage(string $bytes, string $type, int $maxBytes): ?string {
    if (!function_exists('imagecreatefromstring')) return null;
    $img = @imagecreatefromstring($bytes);
    if (!$img) return null;
    $w = imagesx($img); $h = imagesy($img);
    $scale = min(1.0, sqrt($maxBytes / max(1, strlen($bytes))) * 0.9);
    $nw = max(1, (int)($w * $scale)); $nh = max(1, (int)($h * $scale));
    $dst = imagecreatetruecolor($nw, $nh);
    imagecopyresampled($dst, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);
    ob_start();
    imagejpeg($dst, null, 80);
    $out = ob_get_clean();
    imagedestroy($img); imagedestroy($dst);
    return $out ?: null;
}
