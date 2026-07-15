<?php
/**
 * KnowledgeGathering — OKF-graafviewer voor één project.
 * Vereist login; haalt de graafdata client-side op via api/graph.php.
 */
require_once __DIR__ . '/config.php';
kgStartSession();
if (!kgIsLoggedIn()) { header('Location: ./'); exit; }

// Project bepalen. Valt terug op het (meest recente) project als de parameter
// ontbreekt of onbekend is — zo werkt de graaf ook zonder expliciete keuze.
require_once __DIR__ . '/lib.php';
$projectId = $_GET['project'] ?? '';
if ($projectId === '' || !kgFindProject($projectId)) {
    $all = kgProjects();
    usort($all, fn($a, $b) => strcmp(($b['updated'] ?? $b['created'] ?? ''), ($a['updated'] ?? $a['created'] ?? '')));
    $projectId = $all[0]['id'] ?? '';
}
?>
<!DOCTYPE html>
<html lang="nl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1">
<title>OKF-kennisgraaf</title>
<link rel="stylesheet" href="okf-graph.css?v=3">
</head>
<body>
<div id="app" data-project="<?php echo htmlspecialchars($projectId, ENT_QUOTES); ?>">
  <header>
    <a class="back" href="./?project=<?php echo urlencode($projectId); ?>" title="Terug naar het project">←</a>
    <div class="brand" id="brand">Kennisgraaf · <b>OKF</b></div>
    <div class="tabs">
      <button id="tab-graph" class="on">Conceptgraaf</button>
      <button id="tab-map">Domeinkaart</button>
    </div>
    <div class="spacer"></div>
    <div class="stat" id="headstats"></div>
  </header>

  <aside>
    <div class="search">
      <input id="q" type="search" placeholder="Zoek concept, synoniem of trefwoord…" autocomplete="off">
    </div>
    <div class="toolbar">
      <button id="b-relayout">Herschik</button>
      <button id="b-reset">Reset zoom</button>
      <button id="b-labels" class="on">Labels</button>
      <button id="b-broken">Dode links</button>
    </div>
    <div>
      <div class="sec-h">Domeinen <span id="legcount"></span></div>
      <div class="legend" id="legend"></div>
    </div>
    <div class="hint" id="hint">
      Sleep om te pannen · scroll/knijp om te zoomen · sleep een knoop om te
      verplaatsen · tik een knoop voor de volledige kennis. Knoopgrootte = aantal verbindingen.
    </div>
  </aside>

  <main>
    <canvas id="cv"></canvas>
    <div id="domainmap"></div>
    <div id="tooltip"></div>
    <div id="detail">
      <button class="close" id="d-close">&times;</button>
      <div class="dh">
        <div class="badges" id="d-badges"></div>
        <h2 id="d-title"></h2>
        <div class="desc" id="d-desc"></div>
      </div>
      <div class="body">
        <div class="md" id="d-md"></div>
        <div class="conns" id="d-conns"></div>
      </div>
    </div>
    <div class="loading" id="loading">Kennisgraaf laden…</div>
  </main>
</div>

<script src="okf-graph.js?v=4"></script>
</body>
</html>
