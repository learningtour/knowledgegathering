<?php
/**
 * KnowledgeGathering — project- en OKF-logica.
 * Schrijft verzamelde kennis weg als OKF-bundel (markdown + YAML-frontmatter).
 */

require_once __DIR__ . '/config.php';

// ---------------------------------------------------------------------------
// JSON-extractie uit modelantwoorden (gedeeld)
// ---------------------------------------------------------------------------

/** Robuuste JSON-extractie uit een modelantwoord. */
function kgExtractJson(string $text, string $salvageKey = 'concepts') {
    $data = json_decode($text, true);
    if (is_array($data)) return $data;
    if (preg_match('/```(?:json)?\s*\n?([\s\S]*?)\n?```/', $text, $m)) {
        $data = json_decode($m[1], true);
        if (is_array($data)) return $data;
    }
    $start = strpos($text, '{');
    $end   = strrpos($text, '}');
    if ($start !== false && $end !== false && $end > $start) {
        $data = json_decode(substr($text, $start, $end - $start + 1), true);
        if (is_array($data)) return $data;
    }
    // Laatste redmiddel: antwoord afgekapt (max_tokens) — red de complete
    // objecten die wél heel zijn uit de array onder $salvageKey.
    $salvaged = kgSalvageArray($text, $salvageKey);
    if ($salvaged) return [$salvageKey => $salvaged, '_truncated' => true];
    return null;
}

/** Loop de array onder "$key" af en geef elk volledig {…}-object terug. */
function kgSalvageArray(string $text, string $key): ?array {
    $pos = strpos($text, '"' . $key . '"');
    if ($pos === false) return null;
    $i = strpos($text, '[', $pos);
    if ($i === false) return null;
    $i++;
    $len = strlen($text);
    $objects = [];
    while ($i < $len) {
        while ($i < $len && (ctype_space($text[$i]) || $text[$i] === ',')) $i++;
        if ($i >= $len || $text[$i] !== '{') break;
        $depth = 0; $inStr = false; $esc = false; $startObj = $i;
        for (; $i < $len; $i++) {
            $ch = $text[$i];
            if ($inStr) {
                if ($esc) $esc = false;
                elseif ($ch === '\\') $esc = true;
                elseif ($ch === '"') $inStr = false;
            } else {
                if ($ch === '"') $inStr = true;
                elseif ($ch === '{') $depth++;
                elseif ($ch === '}') { $depth--; if ($depth === 0) { $i++; break; } }
            }
        }
        if ($depth !== 0) break;
        $obj = json_decode(substr($text, $startObj, $i - $startObj), true);
        if (is_array($obj)) $objects[] = $obj;
    }
    return $objects ?: null;
}

// ---------------------------------------------------------------------------
// Projecten
// ---------------------------------------------------------------------------

function kgProjects(): array {
    return kgReconcileProjects(kgLoadJson(KG_PROJECTS_INDEX, []));
}

/**
 * Zelfherstel: vul de index aan met projectmappen die wél op schijf staan maar
 * (nog) niet in projects.json. Zo gaat een project nooit "verloren" als de
 * index ontbreekt of incompleet is — de mappen op schijf zijn de waarheid.
 */
function kgReconcileProjects(array $index): array {
    if (!is_dir(KG_PROJECTS_DIR)) return $index;

    // Echte projectmappen op schijf (met een okf/-map).
    $dirs = [];
    foreach (scandir(KG_PROJECTS_DIR) ?: [] as $dir) {
        if ($dir === '.' || $dir === '..') continue;
        if (is_dir(KG_PROJECTS_DIR . '/' . $dir) && is_dir(kgProjectOkfDir($dir))) $dirs[$dir] = true;
    }

    $changed = false;

    // 1) Verwijder index-entries waarvan de map niet (meer) bestaat (geen spookprojecten).
    $kept = [];
    foreach ($index as $p) {
        if (!empty($p['id']) && isset($dirs[$p['id']])) $kept[] = $p;
        else $changed = true;
    }
    $index = $kept;

    // 2) Voeg mappen toe die nog niet in de index staan (zelfherstel).
    $known = [];
    foreach ($index as $p) $known[$p['id']] = true;
    foreach (array_keys($dirs) as $dir) {
        if (!isset($known[$dir])) { $index[] = kgRebuildProjectRecord($dir); $changed = true; }
    }

    if ($changed) kgSaveJson(KG_PROJECTS_INDEX, $index);
    return $index;
}

/** Reconstrueer een projectrecord uit de map op schijf (naam uit okf/index.md). */
function kgRebuildProjectRecord(string $id): array {
    $name = $id;
    $description = '';
    $indexMd = kgProjectOkfDir($id) . '/index.md';
    if (is_file($indexMd)) {
        $md = (string)file_get_contents($indexMd);
        if (preg_match('~^title:\s*(.+?)\s*(?:—|-{1,2})\s*OKF-bundel~mui', $md, $m)) {
            $name = trim($m[1], " \t\"'");
        }
        if (preg_match('~^description:\s*(.+)$~mui', $md, $m)) {
            $description = trim($m[1], " \t\"'");
        }
    }
    $concepts = kgConcepts($id);
    $created = array_values(array_filter(array_column($concepts, 'created')));
    sort($created);
    return [
        'id'          => $id,
        'name'        => $name !== '' ? $name : $id,
        'description' => $description,
        'created'     => $created[0] ?? date('c'),
        'concepts'    => count($concepts),
        'updated'     => $created ? end($created) : date('c'),
    ];
}

function kgFindProject(string $id): ?array {
    foreach (kgProjects() as $p) {
        if (($p['id'] ?? '') === $id) return $p;
    }
    return null;
}

function kgProjectDir(string $id): string {
    return KG_PROJECTS_DIR . '/' . $id;
}

function kgProjectOkfDir(string $id): string {
    return kgProjectDir($id) . '/okf';
}

function kgCreateProject(string $name, string $description = ''): array {
    $projects = kgProjects();
    $base = kgSlug($name);
    $id = $base;
    $n = 2;
    while (kgFindProject($id) !== null) { $id = $base . '-' . $n; $n++; }

    $project = [
        'id'          => $id,
        'name'        => $name,
        'description' => $description,
        'created'     => date('c'),
        'concepts'    => 0,
    ];
    $projects[] = $project;
    kgSaveJson(KG_PROJECTS_INDEX, $projects);

    // OKF-bundel initialiseren met root-index.
    @mkdir(kgProjectOkfDir($id), 0775, true);
    @mkdir(kgProjectDir($id) . '/uploads', 0775, true);
    kgWriteRootIndex($id);
    kgWriteConceptsIndex($id, []);
    return $project;
}

function kgTouchProjectCount(string $id): void {
    $projects = kgProjects();
    foreach ($projects as &$p) {
        if ($p['id'] === $id) {
            $p['concepts'] = count(kgConcepts($id));
            $p['updated'] = date('c');
        }
    }
    kgSaveJson(KG_PROJECTS_INDEX, $projects);
}

// ---------------------------------------------------------------------------
// Concepten-index (snel voor de UI) — naast de .md-bestanden
// ---------------------------------------------------------------------------

function kgConceptsIndexPath(string $id): string {
    return kgProjectDir($id) . '/concepts.json';
}

function kgConcepts(string $id): array {
    return kgLoadJson(kgConceptsIndexPath($id), []);
}

function kgWriteConceptsIndex(string $id, array $concepts): void {
    kgSaveJson(kgConceptsIndexPath($id), $concepts);
}

// ---------------------------------------------------------------------------
// OKF-concept wegschrijven
// ---------------------------------------------------------------------------

/**
 * Schrijf één concept als OKF-markdown en werk de index bij.
 * @return array Het opgeslagen concept-record (met pad).
 */
function kgWriteConcept(string $projectId, array $c): array {
    $domain = kgSlug($c['domain'] ?? 'algemeen');
    $slug   = kgSlug($c['slug'] ?? ($c['title'] ?? 'concept'));
    $type   = trim($c['type'] ?? 'Begrip');
    $title  = trim($c['title'] ?? ucfirst(str_replace('-', ' ', $slug)));
    $desc   = trim($c['description'] ?? '');
    $tags   = array_values(array_filter(array_map('trim', $c['tags'] ?? [])));
    $level  = trim($c['level'] ?? '');
    $related = array_values(array_filter(array_map('trim', $c['related'] ?? [])));
    $aliases = array_values(array_filter(array_map('trim', $c['aliases'] ?? [])));
    $resource = trim($c['resource'] ?? '');
    $sources = array_values(array_filter(array_map('trim', $c['sources'] ?? [])));
    $body   = trim($c['body'] ?? '');

    $okfDir = kgProjectOkfDir($projectId);
    $domainDir = $okfDir . '/' . $domain;
    @mkdir($domainDir, 0775, true);

    // Unieke slug binnen het domein.
    $relPath = "$domain/$slug.md";
    $full = "$domainDir/$slug.md";
    $n = 2;
    while (is_file($full)) {
        $slug2 = "$slug-$n";
        $relPath = "$domain/$slug2.md";
        $full = "$domainDir/$slug2.md";
        $n++;
    }

    // YAML-frontmatter opbouwen.
    $fm  = "---\n";
    $fm .= 'type: ' . kgYamlScalar($type) . "\n";
    $fm .= 'title: ' . kgYamlScalar($title) . "\n";
    if ($desc !== '')  $fm .= 'description: ' . kgYamlScalar($desc) . "\n";
    $fm .= 'domain: ' . kgYamlScalar($domain) . "\n";
    if ($tags)    $fm .= 'tags: [' . implode(', ', array_map('kgYamlScalar', $tags)) . "]\n";
    if ($level !== '') $fm .= 'level: ' . kgYamlScalar($level) . "\n";
    $fm .= 'timestamp: ' . date('c') . "\n";
    if ($related) {
        $fm .= "related:\n";
        foreach ($related as $r) $fm .= '  - ' . kgYamlScalar($r) . "\n";
    }
    if ($aliases) $fm .= 'aliases: [' . implode(', ', array_map('kgYamlScalar', $aliases)) . "]\n";
    if ($resource !== '') $fm .= 'resource: ' . kgYamlScalar($resource) . "\n";
    if ($sources) {
        $fm .= "sources:\n";
        foreach ($sources as $s) $fm .= '  - ' . kgYamlScalar($s) . "\n";
    }
    $fm .= "---\n\n";

    // Bronafbeelding(en) onderaan de body opnemen, zodat de foto in de OKF
    // zelf zichtbaar is (bv. op GitHub) én in onze viewer.
    $bodyOut = $body;
    if ($sources) {
        $bodyOut .= "\n\n## Bron\n";
        foreach ($sources as $s) $bodyOut .= "\n![Bronfoto](/$s)\n";
    }
    if ($resource !== '') {
        $bodyOut .= "\n\n> Bron: [" . $resource . "](" . $resource . ")\n";
    }

    file_put_contents($full, $fm . $bodyOut . "\n");

    $record = [
        'id'          => $domain . '/' . pathinfo($relPath, PATHINFO_FILENAME),
        'path'        => $relPath,
        'domain'      => $domain,
        'slug'        => pathinfo($relPath, PATHINFO_FILENAME),
        'type'        => $type,
        'title'       => $title,
        'description' => $desc,
        'tags'        => $tags,
        'level'       => $level,
        'resource'    => $resource,
        'sources'     => $sources,
        'created'     => date('c'),
    ];

    $concepts = kgConcepts($projectId);
    $concepts[] = $record;
    kgWriteConceptsIndex($projectId, $concepts);
    return $record;
}

/** Genormaliseerde naam-tokens (titels weg, diakrieten weg) voor persoon-matching. */
function kgNameTokens(string $name): array {
    $n = ' ' . strtolower($name) . ' ';
    $n = str_replace(['.', ','], ' ', $n);
    foreach ([' dr ', ' prof ', ' drs ', ' ir ', ' mr ', ' mevr ', ' dhr ', ' phd ', ' msc ', ' bsc ', ' ms(c) '] as $t) {
        $n = str_replace($t, ' ', $n);
    }
    $toks = array_values(array_filter(explode('-', kgSlug($n)), fn($t) => strlen($t) > 1));
    return $toks;
}

/** Zelfde persoon? Eén naam-tokenset is een deelverzameling van de ander, met gedeelde achternaam. */
function kgSamePerson(string $a, string $b): bool {
    $ta = kgNameTokens($a); $tb = kgNameTokens($b);
    if (!$ta || !$tb) return false;
    $sa = array_flip($ta); $sb = array_flip($tb);
    $subset = true; foreach ($ta as $t) if (!isset($sb[$t])) { $subset = false; break; }
    if (!$subset) { $subset = true; foreach ($tb as $t) if (!isset($sa[$t])) { $subset = false; break; } }
    if (!$subset) return false;
    // gedeelde achternaam (laatste token van de kortste naam)
    $shortLast = (count($ta) <= count($tb) ? end($ta) : end($tb));
    return in_array($shortLast, $ta, true) && in_array($shortLast, $tb, true);
}

/**
 * Schrijf/actualiseer personen als eigen OKF-concepten (domein "personen"),
 * geknoopt aan hun bronconcepten en met profiel-links. SLIM ONTDUBBELD:
 * - inkomende lijst wordt op naam samengevoegd (varianten/titels);
 * - bestaande losse persoon-concepten (uit het vastleggen) die dezelfde persoon
 *   zijn, worden opgevouwen in het canonieke personen-concept: hun tekst blijft
 *   behouden, verwijzingen worden omgebogen, en de duplicaat-node verdwijnt.
 * @param array $people Lijst {name, role, description, sources:[{path,title}], links:[{label,url}]}
 */
function kgUpsertPeopleConcepts(string $projectId, array $people): void {
    $okfDir = kgProjectOkfDir($projectId);
    @mkdir($okfDir . '/personen', 0775, true);

    $lock = kgLock();
    $concepts = kgConcepts($projectId);

    // --- 1) Inkomende personen samenvoegen op genormaliseerde naam ---
    $merged = [];          // normSlug => person
    foreach ($people as $p) {
        $name = trim($p['name'] ?? '');
        if ($name === '') continue;
        $key = implode('-', kgNameTokens($name)) ?: kgSlug($name);
        if (!isset($merged[$key])) {
            $merged[$key] = ['name' => $name, 'role' => '', 'description' => '', 'sources' => [], 'links' => []];
        }
        $m = &$merged[$key];
        if (mb_strlen($name) > mb_strlen($m['name'])) $m['name'] = $name;   // langste/volste naam
        if (trim((string)($p['role'] ?? '')) !== '' && $m['role'] === '') $m['role'] = trim($p['role']);
        if (mb_strlen((string)($p['description'] ?? '')) > mb_strlen($m['description'])) $m['description'] = trim($p['description']);
        foreach ((array)($p['sources'] ?? []) as $s) if (!empty($s['path'])) $m['sources'][$s['path']] = $s['title'] ?? $s['path'];
        foreach ((array)($p['links'] ?? []) as $l) if (!empty($l['url'])) $m['links'][$l['url']] = trim((string)($l['label'] ?? '')) ?: 'Link';
        unset($m);
    }

    // --- 2) Bestaande persoon-concepten (type Persoon) per pad indexeren ---
    $byPath = [];
    $personConcepts = []; // path => title  (alle type=Persoon)
    foreach ($concepts as $i => $c) {
        $byPath[$c['path']] = $i;
        if (($c['type'] ?? '') === 'Persoon') $personConcepts[$c['path']] = $c['title'] ?? '';
    }

    $remap = [];      // oud pad => nieuw canoniek pad (voor het ombuigen van links)
    $deletePaths = []; // op te ruimen duplicaat-paden

    foreach ($merged as $key => $p) {
        $name = $p['name'];
        $slug = kgSlug($name);
        $canonPath = "personen/$slug.md";
        $role = $p['role'];
        $descr = $p['description'];
        $desc = $role !== '' ? $role : mb_substr($descr, 0, 140);

        // Welke bron-concepten zijn eigenlijk dít persoon (duplicaat-pagina's)?
        $dupBodies = [];
        $mentionPaths = [];
        foreach ($p['sources'] as $path => $title) {
            if ($path === $canonPath) continue;
            if (isset($personConcepts[$path]) && kgSamePerson($name, (string)$personConcepts[$path])) {
                // duplicaat van deze persoon → opvouwen
                $full = $okfDir . '/' . $path;
                if (is_file($full)) {
                    $raw = preg_replace('~^---\n.*?\n---\n?~s', '', (string)file_get_contents($full));
                    $raw = trim(preg_replace('~^#\s*Kern\s*~i', '', trim($raw)));
                    if ($raw !== '') $dupBodies[] = $raw;
                }
                $deletePaths[$path] = true;
                $remap[$path] = $canonPath;
            } else {
                $mentionPaths[$path] = $title;   // echte vermelding (sessie/onderwerp)
            }
        }

        // Frontmatter
        $related = array_map(fn($x) => '/' . $x, array_keys($mentionPaths));
        $resource = ''; foreach ($p['links'] as $u => $lab) { $resource = $u; break; }
        $fm  = "---\ntype: Persoon\n";
        $fm .= 'title: ' . kgYamlScalar($name) . "\n";
        if ($desc !== '') $fm .= 'description: ' . kgYamlScalar($desc) . "\n";
        $fm .= "domain: personen\n";
        $fm .= 'timestamp: ' . date('c') . "\n";
        if ($related) { $fm .= "related:\n"; foreach ($related as $r) $fm .= '  - ' . kgYamlScalar($r) . "\n"; }
        if ($resource !== '') $fm .= 'resource: ' . kgYamlScalar($resource) . "\n";
        $fm .= "---\n\n";

        // Body
        $body = "# Kern\n" . trim(($role !== '' ? $role . '. ' : '') . $descr) . "\n";
        if ($p['links']) {
            $body .= "\n## Links\n";
            foreach ($p['links'] as $u => $lab) $body .= "- [$lab]($u)\n";
        }
        if ($mentionPaths) {
            $body .= "\n## Genoemd in\n";
            foreach ($mentionPaths as $path => $title) $body .= '- [' . $title . '](/' . $path . ")\n";
        }
        if ($dupBodies) {
            $body .= "\n## Uit eerdere notities\n" . implode("\n\n", $dupBodies) . "\n";
        }

        file_put_contents($okfDir . '/' . $canonPath, $fm . $body);

        $rec = [
            'id' => "personen/$slug", 'path' => $canonPath, 'domain' => 'personen', 'slug' => $slug,
            'type' => 'Persoon', 'title' => $name, 'description' => $desc, 'tags' => [], 'level' => '',
            'resource' => $resource, 'sources' => [], 'created' => date('c'),
        ];
        if (isset($byPath[$canonPath])) $concepts[$byPath[$canonPath]] = $rec;
        else { $concepts[] = $rec; $byPath[$canonPath] = count($concepts) - 1; }
    }

    // --- 3) Duplicaat-concepten verwijderen + verwijzingen ombuigen ---
    if ($deletePaths) {
        // index herbouwen zonder de verwijderde paden
        $kept = [];
        foreach ($concepts as $c) {
            if (isset($deletePaths[$c['path']])) {
                @unlink($okfDir . '/' . $c['path']);
                continue;
            }
            $kept[] = $c;
        }
        $concepts = $kept;

        // links in alle overgebleven .md-bestanden omleiden naar het canonieke pad
        foreach ($concepts as $c) {
            $full = $okfDir . '/' . $c['path'];
            if (!is_file($full)) continue;
            $txt = (string)file_get_contents($full);
            $orig = $txt;
            foreach ($remap as $old => $new) {
                $txt = str_replace('/' . $old, '/' . $new, $txt);
            }
            if ($txt !== $orig) file_put_contents($full, $txt);
        }
    }

    kgWriteConceptsIndex($projectId, $concepts);
    kgWriteRootIndex($projectId);
    kgTouchProjectCount($projectId);
    kgUnlock($lock);
}

function kgYamlScalar(string $s): string {
    // Quote als er speciale YAML-tekens in zitten.
    if ($s === '' || preg_match('/[:#\[\]\{\}",&\*\?\|<>=!%@`]/', $s) || preg_match('/^[\s\-]/', $s)) {
        return '"' . str_replace('"', '\"', $s) . '"';
    }
    return $s;
}

/**
 * (Her)schrijf de root index.md van een project met een overzicht van domeinen.
 */
function kgWriteRootIndex(string $projectId): void {
    $project = kgFindProject($projectId);
    if (!$project) return;
    $concepts = kgConcepts($projectId);

    $byDomain = [];
    foreach ($concepts as $c) {
        $byDomain[$c['domain']][] = $c;
    }
    ksort($byDomain);

    $md  = "---\n";
    $md .= "type: Kennisbank\n";
    $md .= 'title: ' . kgYamlScalar($project['name']) . " — OKF-bundel\n";
    if (!empty($project['description'])) $md .= 'description: ' . kgYamlScalar($project['description']) . "\n";
    $md .= "domain: root\n";
    $md .= 'timestamp: ' . date('c') . "\n";
    $md .= "---\n\n";
    $md .= '# ' . $project['name'] . " (OKF)\n\n";
    $md .= "Kennis verzameld met KnowledgeGathering, opgeslagen in **Open Knowledge Format**: "
         . "een map met markdown-concepten die samen een doorzoekbare kennisgraaf vormen.\n\n";
    if (!empty($project['description'])) $md .= $project['description'] . "\n\n";
    $md .= '**' . count($concepts) . '** concepten in **' . count($byDomain) . "** domeinen.\n\n";
    $md .= "## Domeinen\n\n";
    foreach ($byDomain as $domain => $list) {
        $md .= "### " . ucfirst(str_replace('-', ' ', $domain)) . "\n";
        foreach ($list as $c) {
            $md .= '- [' . $c['title'] . '](/' . $c['path'] . ')';
            if (!empty($c['description'])) $md .= ' — ' . $c['description'];
            $md .= "\n";
        }
        $md .= "\n";
    }
    file_put_contents(kgProjectOkfDir($projectId) . '/index.md', $md);
}
