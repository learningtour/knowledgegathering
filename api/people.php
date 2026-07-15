<?php
/**
 * KnowledgeGathering — genereer een personenlijst uit alle concepten van een project.
 * Claude leest de hele kennisbank en haalt er alle genoemde personen uit (ontdubbeld),
 * met rol/affiliatie, korte beschrijving en de bronconcepten waarin ze voorkomen.
 */
require_once __DIR__ . '/../lib.php';
kgRequireLogin();
kgRequirePost();
kgRequireCsrf();
session_write_close();
@set_time_limit(300);

$projectId = trim((string)($_POST['project'] ?? ''));
$project = kgFindProject($projectId);
if (!$project) kgJson(['error' => 'Onbekend project'], 404);

$research = !empty($_POST['research']) && $_POST['research'] !== 'false' && $_POST['research'] !== '0';

$force = !empty($_POST['force']) && $_POST['force'] !== 'false' && $_POST['force'] !== '0';

$concepts = kgConcepts($projectId);
if (!$concepts) kgJson(['error' => 'Nog geen concepten in dit project.'], 400);

// Bronconcepten = alles behalve de afgeleide personen-concepten (anders voedt
// de personenlijst zichzelf en zou de signatuur blijven veranderen).
$sourceConcepts = array_values(array_filter($concepts, fn($c) => ($c['domain'] ?? '') !== 'personen'));

$okfDir   = kgProjectOkfDir($projectId);
$mediaDir = $okfDir . '/_media';
$cacheFile = kgProjectDir($projectId) . '/people.json';

// Signatuur van het bronmateriaal: verandert alleen bij nieuw materiaal
// (nieuwe/gewijzigde bronconcepten of nieuwe uploads).
$sigParts = [count($sourceConcepts)];
$created = array_column($sourceConcepts, 'created'); sort($created);
$sigParts[] = end($created) ?: '';
$media = [];
if (is_dir($mediaDir)) foreach (glob($mediaDir . '/*') ?: [] as $f) $media[] = basename($f) . ':' . filesize($f);
sort($media);
$sigParts[] = md5(implode('|', $media));
$signature = md5(implode('~', $sigParts));

// Cache teruggeven als er niets is veranderd (geen onnodige scan/LLM-call).
$cache = kgLoadJson($cacheFile, null);
if (!$force && is_array($cache) && ($cache['signature'] ?? '') === $signature) {
    // Bij een research-verzoek alleen cache gebruiken als die óók links bevat.
    if (!$research || !empty($cache['researched'])) {
        // Zorg dat de personen ook als OKF-concepten bestaan (zonder opnieuw te scannen).
        $hasPersonen = false;
        foreach ($concepts as $c) if (($c['domain'] ?? '') === 'personen') { $hasPersonen = true; break; }
        if (!$hasPersonen && !empty($cache['people'])) kgUpsertPeopleConcepts($projectId, $cache['people']);
        kgJson([
            'ok'         => true,
            'people'     => $cache['people'] ?? [],
            'count'      => count($cache['people'] ?? []),
            'cached'     => true,
            'researched' => !empty($cache['researched']),
            'generated'  => $cache['generated'] ?? null,
        ]);
    }
}

// Corpus opbouwen: pad + titel + bondige body-excerpt per bronconcept.
$corpus = '';
foreach ($sourceConcepts as $c) {
    $title = $c['title'] ?? $c['slug'];
    $path  = $c['path'] ?? '';
    $body  = '';
    $full  = $okfDir . '/' . $path;
    if ($path !== '' && is_file($full)) {
        $raw = (string)file_get_contents($full);
        $raw = preg_replace('~^---\n.*?\n---\n?~s', '', $raw);     // frontmatter eraf
        $raw = preg_replace('~^##\s*Bron[\s\S]*$~m', '', $raw);     // bron/foto-sectie eraf
        $body = trim($raw);
    }
    $corpus .= "### /{$path} — {$title}\n" . mb_substr($body, 0, 700) . "\n\n";
    if (mb_strlen($corpus) > 120000) { $corpus .= "[...ingekort...]\n"; break; }
}

// Originele bronbestanden meelezen (bv. het programma-PDF) — daar staan vaak
// veel méér personen dan in de samengevatte concepten.
$docBlocks = [];
$docNames = [];
$mediaDir = $okfDir . '/_media';
if (is_dir($mediaDir)) {
    $files = glob($mediaDir . '/*');
    usort($files, fn($a, $b) => filemtime($b) <=> filemtime($a)); // nieuwste eerst
    $pdfCount = 0; $budget = 0;
    foreach ($files as $f) {
        $ext = strtolower(pathinfo($f, PATHINFO_EXTENSION));
        $name = preg_replace('/^\d{8}-\d{6}-[0-9a-f]+-/', '', basename($f));
        if ($ext === 'pdf' && $pdfCount < 4 && filesize($f) < 25 * 1024 * 1024) {
            $bytes = file_get_contents($f);
            if ($bytes !== false) {
                $docBlocks[] = ['type' => 'document', 'source' => ['type' => 'base64', 'media_type' => 'application/pdf', 'data' => base64_encode($bytes)]];
                $docNames[] = $name;
                $pdfCount++;
            }
        } elseif (in_array($ext, ['txt', 'md', 'markdown', 'csv'], true) && $budget < 200000) {
            $txt = (string)file_get_contents($f);
            $docBlocks[] = ['type' => 'text', 'text' => "Bronbestand ($name):\n\n" . mb_substr($txt, 0, 80000)];
            $budget += strlen($txt);
        }
    }
}

$system = <<<'PROMPT'
Je bent een zorgvuldige analist. Je krijgt een kennisbank (OKF-concepten). Haal
ALLE personen eruit die erin genoemd worden: sprekers,
auteurs, onderzoekers, organisatoren, genoemde experts.

Regels:
- Dedupliceer: dezelfde persoon in verschillende schrijfwijzen of met/zonder titel
  is ÉÉN persoon (kies de meest volledige naam).
- Baseer je uitsluitend op de aangeleverde tekst; verzin geen personen of feiten.
- Vermeld per persoon de bronconcepten (de /pad-verwijzingen) waarin die voorkomt.
- Als er een PROGRAMMA of ander brondocument is bijgevoegd (bv. een PDF): haal
  daar ÁLLE genoemde personen uit (sprekers, dagvoorzitters, panelleden, auteurs),
  ook als ze niet in de losse notities staan. Wees volledig.
- Sorteer van meest naar minst genoemd.

Antwoord UITSLUITEND met geldig JSON, geen tekst eromheen:
{
  "people": [
    {
      "name": "Volledige naam",
      "role": "Rol/functie/affiliatie indien bekend, anders \"\"",
      "description": "Eén à twee zinnen: wat deze persoon deed/zei volgens de bronnen.",
      "sources": ["/domein/slug.md", "..."]
    }
  ]
}
PROMPT;

if ($research) {
    $system .= "\n\nONLINE RESEARCH staat aan: je hebt een webzoek-tool. Zoek gericht naar het "
        . "professionele profiel van de personen — bij voorkeur LinkedIn, anders een universiteits-/"
        . "bedrijfspagina of persoonlijke website. Begin bij de sprekers/keynotes; je hoeft niet per se "
        . "iedereen af te gaan. Voeg per persoon een veld \"links\" toe met gevonden URL's, formaat:\n"
        . "  \"links\": [{\"label\": \"LinkedIn\", \"url\": \"https://...\"}]\n"
        . "ZEER BELANGRIJK: neem ALLEEN URL's op die je daadwerkelijk in de zoekresultaten hebt gezien. "
        . "Construeer of gok NOOIT een LinkedIn- of website-URL (geen linkedin.com/in/voornaam-achternaam raden). "
        . "Niets betrouwbaars gevonden? Laat \"links\" weg.";
}

$user = "Kennisbank van project \"{$project['name']}\":\n\n" . $corpus;
if ($docNames) {
    $user .= "\nBijgevoegde brondocumenten (lees deze volledig uit voor personen): "
        . implode(', ', $docNames) . "\n";
}
$user .= "\nGeef de volledige personenlijst als JSON.";

$content = array_merge([['type' => 'text', 'text' => $user]], $docBlocks);
$tools = $research ? [['type' => 'web_search_20250305', 'name' => 'web_search', 'max_uses' => 15]] : [];
$result = kgCallClaude($system, $content, 16000, $tools);
if ($result['error']) kgJson(['error' => $result['error']], 502);

$parsed = kgExtractJson($result['response'] ?? '', 'people');
if (!is_array($parsed) || !isset($parsed['people']) || !is_array($parsed['people'])) {
    kgJson(['error' => 'Kon de personenlijst niet lezen.', 'raw' => $result['response']], 502);
}

// Valideer de bron-paden tegen bestaande concepten.
$valid = [];
foreach ($concepts as $c) $valid[$c['path']] = $c['title'] ?? $c['slug'];

$people = [];
foreach ($parsed['people'] as $p) {
    if (!is_array($p) || empty($p['name'])) continue;
    $sources = [];
    foreach ((array)($p['sources'] ?? []) as $s) {
        $s = ltrim((string)$s, '/');
        if (isset($valid[$s])) $sources[] = ['path' => $s, 'title' => $valid[$s]];
    }
    $links = [];
    foreach ((array)($p['links'] ?? []) as $lk) {
        if (!is_array($lk)) continue;
        $url = trim((string)($lk['url'] ?? ''));
        if (!preg_match('~^https?://~i', $url)) continue;       // alleen echte URL's
        $label = trim((string)($lk['label'] ?? ''));
        if ($label === '') $label = (stripos($url, 'linkedin.') !== false) ? 'LinkedIn' : 'Link';
        $links[] = ['label' => $label, 'url' => $url];
    }
    $people[] = [
        'name'        => trim($p['name']),
        'role'        => trim((string)($p['role'] ?? '')),
        'description' => trim((string)($p['description'] ?? '')),
        'sources'     => $sources,
        'links'       => $links,
    ];
}

// Elke persoon als eigen OKF-concept wegschrijven (node in de graaf, gelinkt
// aan bronnen + profiel-links). Upsert, dus herhaald genereren geeft geen duplicaten.
kgUpsertPeopleConcepts($projectId, $people);

// Resultaat cachen met de signatuur, zodat een volgende klik niet opnieuw scant
// tenzij er nieuw materiaal is. Een research-run (met links) markeren we apart.
$researched = $research || (!empty($cache['researched']) && ($cache['signature'] ?? '') === $signature);
kgSaveJson($cacheFile, [
    'signature'  => $signature,
    'researched' => $researched,
    'generated'  => date('c'),
    'people'     => $people,
]);

kgJson(['ok' => true, 'people' => $people, 'count' => count($people), 'cached' => false, 'researched' => $researched, 'generated' => date('c')]);
