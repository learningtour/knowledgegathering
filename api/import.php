<?php
/**
 * KnowledgeGathering — import-endpoint.
 * Schrijft kant-en-klare OKF-concepten (geen Claude-tussenstap) naar een project.
 * Bedoeld voor het programmatisch synchroniseren van vooraf opgestelde concepten.
 *
 * POST application/json:
 *   {
 *     "project":  "mijn-kennisbank",
 *     "concepts": [ { domain, slug, type, title, description, tags[],
 *                     level, related[], aliases[], resource, sources[], body }, ... ],
 *     "reindex":  true            // optioneel; default true
 *   }
 *
 * Idempotent: een concept waarvan domain/slug al bestaat wordt OVERGESLAGEN
 * (geen duplicaat). Zo is herhaald aanroepen veilig.
 *
 * Auth: zelfde als de rest van de API (login-sessie + X-CSRF-Token-header).
 */
require_once __DIR__ . '/../lib.php';
kgRequireLogin();
kgRequirePost();
kgRequireCsrf();
session_write_close();

@set_time_limit(120);

$body = kgReadJsonBody();
$projectId = trim((string)($body['project'] ?? ''));
$concepts  = $body['concepts'] ?? null;
$reindex   = !array_key_exists('reindex', $body) || !empty($body['reindex']);

if ($projectId === '' || !kgFindProject($projectId)) {
    kgJson(['error' => 'Onbekend project'], 404);
}
if (!is_array($concepts) || $concepts === []) {
    kgJson(['error' => 'Geen concepten meegegeven'], 400);
}
if (count($concepts) > 100) {
    kgJson(['error' => 'Maximaal 100 concepten per aanroep'], 400);
}

// Bestaande domein/slug-sleutels ophalen om duplicaten te weren.
$existing = [];
foreach (kgConcepts($projectId) as $c) {
    $existing[$c['domain'] . '/' . $c['slug']] = true;
}

$lock = kgLock();
$created = [];
$skipped = [];
$failed  = [];

foreach ($concepts as $i => $c) {
    if (!is_array($c) || empty($c['title']) || empty($c['domain'])) {
        $failed[] = ['index' => $i, 'reason' => 'mist title/domain'];
        continue;
    }
    $domain = kgSlug($c['domain']);
    $slug   = kgSlug($c['slug'] ?? $c['title']);
    $key    = $domain . '/' . $slug;
    if (isset($existing[$key])) {
        $skipped[] = $key;
        continue;
    }
    $rec = kgWriteConcept($projectId, $c);
    $existing[$rec['id']] = true;        // voorkom dubbel binnen dezelfde batch
    $created[] = $rec['id'];
}

if ($reindex && $created) {
    kgWriteRootIndex($projectId);
    kgTouchProjectCount($projectId);
}
kgUnlock($lock);

kgJson([
    'ok'      => true,
    'project' => $projectId,
    'created' => $created,
    'skipped' => $skipped,
    'failed'  => $failed,
    'total'   => count(kgConcepts($projectId)),
]);
