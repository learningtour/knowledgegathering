<?php
/**
 * KnowledgeGathering — serveert media (bronfoto's) uit de OKF-bundel.
 * data/ is via .htaccess afgeschermd, dus media loopt geauthenticeerd hierlangs.
 */
require_once __DIR__ . '/../lib.php';
kgRequireLogin();
session_write_close();

$projectId = $_GET['project'] ?? '';
$path = $_GET['path'] ?? '';
if ($projectId === '' || !kgFindProject($projectId)) { http_response_code(404); exit; }

// Pad-traversal blokkeren; alleen binnen de okf-map van dit project.
if ($path === '' || strpos($path, '..') !== false || $path[0] === '/') { http_response_code(400); exit; }
$full = kgProjectOkfDir($projectId) . '/' . $path;
$real = realpath($full);
$base = realpath(kgProjectOkfDir($projectId));
if ($real === false || $base === false || strpos($real, $base) !== 0 || !is_file($real)) {
    http_response_code(404); exit;
}

$mime = mime_content_type($real) ?: 'application/octet-stream';
header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($real));
header('Cache-Control: private, max-age=86400');
readfile($real);
exit;
