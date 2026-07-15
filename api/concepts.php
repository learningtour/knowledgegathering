<?php
require_once __DIR__ . '/../lib.php';
kgRequireLogin();
session_write_close(); // alleen-lezen: sessie meteen vrijgeven voor parallelle requests

$projectId = $_GET['project'] ?? '';
if ($projectId === '' || !kgFindProject($projectId)) {
    kgJson(['error' => 'Onbekend project'], 404);
}

// Eén concept: lever de ruwe markdown.
$path = $_GET['path'] ?? '';
if ($path !== '') {
    // Pad-traversal blokkeren.
    if (strpos($path, '..') !== false || $path[0] === '/') kgJson(['error' => 'Ongeldig pad'], 400);
    $full = kgProjectOkfDir($projectId) . '/' . $path;
    if (!is_file($full)) kgJson(['error' => 'Concept niet gevonden'], 404);
    kgJson(['path' => $path, 'markdown' => file_get_contents($full)]);
}

$concepts = kgConcepts($projectId);
usort($concepts, fn($a, $b) => strcmp($b['created'] ?? '', $a['created'] ?? ''));
kgJson(['concepts' => $concepts]);
