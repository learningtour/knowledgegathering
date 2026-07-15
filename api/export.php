<?php
/**
 * KnowledgeGathering — exporteer de OKF-bundel van een project als zip.
 */
require_once __DIR__ . '/../lib.php';
kgRequireLogin();

$projectId = $_GET['project'] ?? '';
$project = kgFindProject($projectId);
if (!$project) kgJson(['error' => 'Onbekend project'], 404);

$okfDir = kgProjectOkfDir($projectId);
if (!is_dir($okfDir)) kgJson(['error' => 'Geen OKF-bundel'], 404);

$tmp = tempnam(sys_get_temp_dir(), 'okf');
$zip = new ZipArchive();
if ($zip->open($tmp, ZipArchive::OVERWRITE) !== true) {
    kgJson(['error' => 'Kon zip niet maken'], 500);
}

$base = 'okf-' . $projectId;
$it = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($okfDir, FilesystemIterator::SKIP_DOTS)
);
foreach ($it as $file) {
    if (!$file->isFile()) continue;
    $local = $base . '/' . substr($file->getPathname(), strlen($okfDir) + 1);
    $zip->addFile($file->getPathname(), $local);
}
$zip->close();

header('Content-Type: application/zip');
header('Content-Disposition: attachment; filename="' . $base . '.zip"');
header('Content-Length: ' . filesize($tmp));
readfile($tmp);
@unlink($tmp);
exit;
