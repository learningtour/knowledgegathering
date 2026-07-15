<!DOCTYPE html>
<html lang="nl">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <meta name="theme-color" content="#0f172a">
  <title>KnowledgeGathering</title>
  <link rel="stylesheet" href="styles.css?v=13">
  <link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100'><text y='.9em' font-size='90'>🧠</text></svg>">
</head>
<body>

<!-- Login -->
<section id="loginView" class="view login-view hidden">
  <form id="loginForm" class="login-card">
    <div class="login-logo">🧠</div>
    <h1>KnowledgeGathering</h1>
    <p class="muted">Verzamel kennis en bewaar die als OKF.</p>
    <input type="password" id="passwordInput" placeholder="Wachtwoord" autocomplete="current-password" required>
    <button type="submit" class="btn btn-primary">Inloggen</button>
    <div id="loginError" class="form-error"></div>
  </form>
</section>

<!-- App -->
<section id="appView" class="view hidden">
  <header class="topbar">
    <button class="topbar-title" id="homeBtn" title="Naar projectoverzicht">🧠 KnowledgeGathering</button>
    <div class="topbar-actions">
      <select id="projectSelect" class="project-select"></select>
      <button id="logoutBtn" class="btn btn-ghost" title="Uitloggen">⎋</button>
    </div>
  </header>

  <main class="container">

    <!-- Geen project: maak er een -->
    <div id="noProject" class="card hidden">
      <h2>Nog geen project</h2>
      <p class="muted">Maak een project aan om kennis te verzamelen.</p>
      <button class="btn btn-primary" data-action="new-project">+ Nieuw project</button>
    </div>

    <!-- Projectoverzicht (home) -->
    <div id="projectsHome" class="hidden">
      <div class="card-head home-head">
        <h2>Projecten</h2>
        <button class="btn btn-primary" data-action="new-project">+ Nieuw project</button>
      </div>
      <div id="projectGrid" class="project-grid"></div>
    </div>

    <!-- Terug naar overzicht -->
    <button id="backBtn" class="back-link hidden" data-action="go-home">← Alle projecten</button>

    <!-- Capture -->
    <div id="captureCard" class="card hidden">
      <h2 id="projectHeading"></h2>
      <p id="projectDesc" class="muted"></p>

      <label class="field-label" for="contextInput">Context <span class="muted">(bron, sessie, plek — optioneel)</span></label>
      <input type="text" id="contextInput" placeholder="bv. lezing van [naam], hoofdstuk 3 van [boek]">

      <label class="field-label" for="noteInput">Notitie / kennis</label>
      <textarea id="noteInput" rows="5" placeholder="Typ wat je hebt geleerd, of laat leeg en voeg een foto/document/link toe…"></textarea>

      <label class="field-label" for="urlsInput">Links / URL's <span class="muted">(optioneel, één per regel)</span></label>
      <textarea id="urlsInput" rows="2" placeholder="https://… — wordt opgehaald en als bron meegenomen"></textarea>

      <label class="toggle" for="researchInput">
        <input type="checkbox" id="researchInput">
        <span>🔎 Online onderzoek <span class="muted">— Claude zoekt context op (bv. eerder werk van sprekers). Iets trager.</span></span>
      </label>

      <div id="fileList" class="file-list"></div>

      <div class="capture-actions">
        <label class="btn btn-soft">
          📷 Foto's
          <input type="file" id="photoInput" accept="image/*" multiple hidden>
        </label>
        <label class="btn btn-soft">
          📎 Document
          <input type="file" id="docInput" accept="image/*,.pdf,.txt,.md,.csv,.docx,.json" multiple hidden>
        </label>
        <button id="captureBtn" class="btn btn-primary">Vastleggen →</button>
      </div>
      <div id="captureStatus" class="capture-status"></div>
    </div>

    <!-- Concepten -->
    <div id="conceptsCard" class="card hidden">
      <div class="card-head">
        <h2>Verzamelde kennis <span id="conceptCount" class="badge"></span></h2>
        <div class="card-head-actions">
          <button id="peopleBtn" class="btn btn-ghost">👥 Personen</button>
          <a id="graphLink" class="btn btn-graph" href="#">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
              <circle cx="5" cy="6" r="2.3"/><circle cx="19" cy="7" r="2.3"/><circle cx="12" cy="18" r="2.3"/>
              <line x1="6.9" y1="7" x2="10.4" y2="16.3"/><line x1="17.1" y1="8.3" x2="13.4" y2="16.5"/><line x1="7.1" y1="6.4" x2="16.7" y2="6.8"/>
            </svg>
            Graph
          </a>
          <a id="exportLink" class="btn btn-ghost" href="#">⤓ Export</a>
        </div>
      </div>
      <input type="search" id="conceptSearch" class="search" placeholder="Zoeken…">
      <div id="conceptList" class="concept-list"></div>
    </div>

  </main>
</section>

<!-- Modal: concept bekijken -->
<div id="modal" class="modal hidden">
  <div class="modal-card">
    <button class="modal-close" data-action="close-modal">✕</button>
    <div id="modalBody" class="modal-body"></div>
  </div>
</div>

<!-- Modal: nieuw project -->
<div id="projectModal" class="modal hidden">
  <div class="modal-card">
    <button class="modal-close" data-action="close-project-modal">✕</button>
    <h2>Nieuw project</h2>
    <form id="projectForm">
      <label class="field-label" for="projectName">Naam project</label>
      <input type="text" id="projectName" placeholder="bv. AI in het onderwijs" required>
      <label class="field-label" for="projectDescription">Omschrijving <span class="muted">(optioneel)</span></label>
      <textarea id="projectDescription" rows="2" placeholder="Waar gaat het over?"></textarea>
      <button type="submit" class="btn btn-primary">Aanmaken</button>
    </form>
  </div>
</div>

<!-- Zwevende achtergrond-verwerkingsindicator (zichtbaar vanaf elk scherm) -->
<div id="queue" class="queue-float"></div>

<div id="toast" class="toast hidden"></div>

<script src="app.js?v=14"></script>
</body>
</html>
