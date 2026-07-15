<?php
/**
 * ingest.php — directe concept-invoer buiten de AI-extractie om.
 *
 * Bedoeld voor een lokale agent/MCP die al kant-en-klare concepten levert:
 * schrijft ze rechtstreeks als OKF-markdown + concepts.json, zonder Anthropic.
 * Auth via bearer-token (INGEST_TOKEN in .env). Zonder INGEST_TOKEN staat dit
 * endpoint uit.
 *
 * POST application/json:
 * {
 *   "project": "mijn-kennisbank",                     // verplicht (slug)
 *   "project_name": "Mijn Kennisbank",                // optioneel: maakt project aan
 *   "project_description": "...",                      // optioneel
 *   "concepts": [ {                                    // of één concept als top-level
 *      "domain": "noise-reduction", "slug": "spectral-subtraction",
 *      "title": "...", "type": "Methode", "level": "Referentie",
 *      "description": "...", "tags": ["a","b"], "sources": ["https://..."],
 *      "related": ["Andere concepttitel"], "body": "# ...\n\nMarkdown."
 *   } ]
 * }
 */

require_once __DIR__ . '/../lib.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function ingestFail(int $code, string $msg): void {
    http_response_code($code);
    echo json_encode(['error' => $msg], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

// Ping/health zonder token (geen geheimen), handig voor de MCP-connectiecheck.
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['ping'])) {
    echo json_encode(['ok' => true, 'endpoint' => 'ingest', 'auth' => 'bearer INGEST_TOKEN']);
    exit;
}

$token = trim((string)getenv('INGEST_TOKEN'));
if ($token === '') ingestFail(500, 'INGEST_TOKEN niet ingesteld op de server');

$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['HTTP_X_INGEST_TOKEN'] ?? '');
if (stripos($auth, 'Bearer ') === 0) $auth = substr($auth, 7);
if (!hash_equals($token, trim((string)$auth))) ingestFail(401, 'Ongeldige of ontbrekende token');

// Lezen met token (zodat de MCP de staat kan opvragen zonder login-sessie).
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $rawProj = trim((string)($_GET['project'] ?? ''));
    if ($rawProj !== '') {
        $proj = kgSlug($rawProj);
        if (!kgFindProject($proj)) ingestFail(404, "Project '$proj' bestaat niet");
        echo json_encode(['project' => $proj, 'concepts' => kgConcepts($proj)],
                         JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }
    $projects = array_map(fn($p) => [
        'id' => $p['id'], 'name' => $p['name'] ?? $p['id'],
        'concepts' => $p['concepts'] ?? count(kgConcepts($p['id'])),
    ], kgProjects());
    echo json_encode(['projects' => $projects], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') ingestFail(405, 'POST vereist');

$raw = file_get_contents('php://input');
$in = json_decode($raw, true);
if (!is_array($in)) ingestFail(400, 'Ongeldige JSON-body');

$projectId = kgSlug(trim((string)($in['project'] ?? '')));
if ($projectId === '') ingestFail(400, 'Veld "project" (slug) is verplicht');

// Project aanmaken indien het nog niet bestaat en een naam is meegegeven.
if (!kgFindProject($projectId)) {
    $pname = trim((string)($in['project_name'] ?? ''));
    if ($pname === '') ingestFail(404, "Project '$projectId' bestaat niet; geef project_name mee om het aan te maken");
    $rec = kgCreateProject($pname, trim((string)($in['project_description'] ?? '')));
    $projectId = $rec['id'];
}

// Eén concept of een lijst.
$concepts = $in['concepts'] ?? null;
if ($concepts === null && isset($in['title'])) $concepts = [$in];
if (!is_array($concepts) || $concepts === []) ingestFail(400, 'Geef "concepts" (lijst) of één concept met "title"');

$created = [];
$errors = [];
foreach ($concepts as $i => $c) {
    if (!is_array($c) || trim((string)($c['title'] ?? '')) === '') {
        $errors[] = ['index' => $i, 'error' => 'concept mist "title"'];
        continue;
    }
    try {
        $created[] = kgWriteConcept($projectId, $c);
    } catch (Throwable $e) {
        $errors[] = ['index' => $i, 'error' => $e->getMessage()];
    }
}

if ($created) {
    kgWriteRootIndex($projectId);
    kgTouchProjectCount($projectId);
}

echo json_encode([
    'ok'       => count($created) > 0,
    'project'  => $projectId,
    'created'  => count($created),
    'ids'      => array_map(fn($r) => $r['id'], $created),
    'errors'   => $errors,
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
