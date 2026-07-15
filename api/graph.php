<?php
/**
 * KnowledgeGathering — graafdata voor de OKF-visualisatie van één project.
 * Bouwt nodes (concepten) + links (markdown-kruisverwijzingen + related) +
 * domeinen + statistieken, in hetzelfde formaat als de OKF-graafviewer.
 */
require_once __DIR__ . '/../lib.php';
kgRequireLogin();
session_write_close();

$projectId = $_GET['project'] ?? '';
$project = kgFindProject($projectId);
if (!$project) kgJson(['error' => 'Onbekend project'], 404);

$okfDir = kgProjectOkfDir($projectId);
$concepts = kgConcepts($projectId);

// --- Nodes opbouwen --------------------------------------------------------
$nodes = [];
$byId = [];
foreach ($concepts as $c) {
    $path = $c['path'] ?? '';
    if ($path === '') continue;
    $id = $c['domain'] . '/' . $c['slug'];
    $full = $okfDir . '/' . $path;
    $body = '';
    $aliases = $c['tags'] ?? [];
    $related = [];
    $front = [];
    if (is_file($full)) {
        [$front, $body] = kgParseMarkdown(file_get_contents($full));
        if (!empty($front['aliases'])) $aliases = $front['aliases'];
        if (!empty($front['related'])) $related = $front['related'];
    }
    $node = [
        'id'          => $id,
        'slug'        => $c['slug'],
        'path'        => $path,
        'domain'      => $c['domain'],
        'type'        => $c['type'] ?? 'Begrip',
        'title'       => $c['title'] ?? $c['slug'],
        'description' => $c['description'] ?? '',
        'level'       => $c['level'] ?? '',
        'tags'        => $c['tags'] ?? [],
        'aliases'     => array_values((array)$aliases),
        'body'        => $body,
        'isIndex'     => false,
        'degree'      => 0,
        'words'       => str_word_count(strip_tags($body)),
        '_related'    => $related,
    ];
    $nodes[$id] = $node;
    $byId[$id] = true;
}

// --- Links opbouwen (markdown-links in body + related-frontmatter) ----------
$links = [];
$seenLink = [];
foreach ($nodes as $id => &$n) {
    $targets = [];
    // markdown-links [..](/domein/slug.md) of (domein/slug.md)
    if (preg_match_all('~\]\(([^)]+\.md)[^)]*\)~', $n['body'], $mm)) {
        foreach ($mm[1] as $href) $targets[] = $href;
    }
    foreach ($n['_related'] as $r) $targets[] = $r;

    foreach ($targets as $href) {
        $tid = kgResolveRefId($href);
        if ($tid === $id) continue;
        $key = $id . '>' . $tid;
        if (isset($seenLink[$key])) continue;
        $seenLink[$key] = true;
        $broken = !isset($byId[$tid]);
        $links[] = ['source' => $id, 'target' => $tid, 'broken' => $broken];
        if (!$broken) {
            $nodes[$id]['degree']++;
            $nodes[$tid]['degree']++;
        }
    }
}
unset($n);

// _related niet meesturen
$nodeList = array_values(array_map(function ($n) {
    unset($n['_related']);
    return $n;
}, $nodes));

// --- Domeinen + kleuren -----------------------------------------------------
$domainCounts = [];
foreach ($nodeList as $n) $domainCounts[$n['domain']] = ($domainCounts[$n['domain']] ?? 0) + 1;
ksort($domainCounts);
$domainSlugs = array_keys($domainCounts);
$domains = [];
$count = max(1, count($domainSlugs));
foreach ($domainSlugs as $i => $slug) {
    $domains[] = [
        'slug'  => $slug,
        'label' => ucfirst(str_replace('-', ' ', $slug)),
        'count' => $domainCounts[$slug],
        'hue'   => (int)round($i * 360 / $count),
    ];
}

$validLinks = array_filter($links, fn($l) => !$l['broken']);

// --- Domein-naar-domein verbindingen (voor de domeinkaart) ------------------
$domAgg = [];
foreach ($validLinks as $l) {
    $sd = $nodes[$l['source']]['domain'] ?? null;
    $td = $nodes[$l['target']]['domain'] ?? null;
    if (!$sd || !$td || $sd === $td) continue;
    $a = $sd < $td ? $sd : $td;
    $b = $sd < $td ? $td : $sd;
    $domAgg[$a . '~' . $b] = ($domAgg[$a . '~' . $b] ?? 0) + 1;
}
$domainLinks = [];
foreach ($domAgg as $key => $w) {
    [$a, $b] = explode('~', $key);
    $domainLinks[] = ['source' => $a, 'target' => $b, 'weight' => $w];
}

kgJson([
    'project' => ['id' => $projectId, 'name' => $project['name'], 'description' => $project['description'] ?? ''],
    'nodes'   => $nodeList,
    'links'   => array_values($links),
    'domains' => $domains,
    'domainLinks' => $domainLinks,
    'stats'   => [
        'concepts' => count($nodeList),
        'links'    => count($validLinks),
        'domains'  => count($domains),
        'words'    => array_sum(array_column($nodeList, 'words')),
    ],
]);

// ===========================================================================
// Helpers
// ===========================================================================

/** Splits een OKF-markdownbestand in [frontmatter-array, body]. */
function kgParseMarkdown(string $md): array {
    $front = [];
    $body = $md;
    if (preg_match('~^---\n(.*?)\n---\n?(.*)$~s', $md, $m)) {
        $body = $m[2];
        $lines = explode("\n", $m[1]);
        $curKey = null;
        foreach ($lines as $line) {
            if (preg_match('~^(\w+):\s*(.*)$~', $line, $mm)) {
                $key = $mm[1]; $val = trim($mm[2]);
                if ($val === '') { $front[$key] = []; $curKey = $key; continue; }
                $curKey = null;
                if ($val[0] === '[') {
                    $val = trim($val, "[]");
                    $front[$key] = array_values(array_filter(array_map(fn($x) => trim($x, " \"'"), explode(',', $val))));
                } else {
                    $front[$key] = trim($val, "\"'");
                }
            } elseif (preg_match('~^\s*-\s*(.+)$~', $line, $mm) && $curKey !== null) {
                $front[$curKey][] = trim($mm[1], " \"'");
            }
        }
    }
    return [$front, trim($body)];
}

/** Zet een markdown-link/related-pad om naar een node-id "domein/slug". */
function kgResolveRefId(string $href): string {
    $t = explode('#', $href)[0];
    if (preg_match('~^https?:~i', $t)) return '';
    $t = preg_replace('~\.md$~', '', $t);
    $parts = array_values(array_filter(explode('/', $t), fn($p) => $p !== '' && $p !== '..' && $p !== '.'));
    if (count($parts) >= 2) return implode('/', array_slice($parts, -2));
    return $parts ? $parts[0] : '';
}
