<?php
require_once __DIR__ . '/../lib.php';
kgRequireLogin();

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'GET') {
    // Optioneel detail van één project (met domeinoverzicht).
    $id = $_GET['id'] ?? '';
    if ($id !== '') {
        $project = kgFindProject($id);
        if (!$project) kgJson(['error' => 'Project niet gevonden'], 404);
        $project['concepts'] = count(kgConcepts($id));
        kgJson(['project' => $project]);
    }
    // Lijst, nieuwste eerst.
    $projects = kgProjects();
    foreach ($projects as &$p) $p['concepts'] = count(kgConcepts($p['id']));
    usort($projects, fn($a, $b) => strcmp($b['created'] ?? '', $a['created'] ?? ''));
    kgJson(['projects' => $projects]);
}

if ($method === 'POST') {
    kgRequireCsrf();
    $body = kgReadJsonBody();
    $name = trim((string)($body['name'] ?? ''));
    $description = trim((string)($body['description'] ?? ''));
    if ($name === '') kgJson(['error' => 'Naam is verplicht'], 400);
    $lock = kgLock();
    $project = kgCreateProject($name, $description);
    kgUnlock($lock);
    kgJson(['ok' => true, 'project' => $project]);
}

kgJson(['error' => 'Methode niet toegestaan'], 405);
