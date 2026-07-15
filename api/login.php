<?php
require_once __DIR__ . '/../config.php';
kgStartSession();
kgRequirePost();

$body = kgReadJsonBody();
$password = (string)($body['password'] ?? '');

// Korte rate-limit tegen brute force.
$_SESSION['kg_attempts'] = ($_SESSION['kg_attempts'] ?? 0) + 1;
if ($_SESSION['kg_attempts'] > 10) {
    kgJson(['error' => 'Te veel pogingen. Wacht even.'], 429);
}

if (KG_PASSWORD === '') {
    kgJson(['error' => 'APP_PASSWORD is niet ingesteld op de server — zet dit in .env (zie README).'], 500);
}

if (!hash_equals(KG_PASSWORD, $password)) {
    kgJson(['error' => 'Onjuist wachtwoord'], 401);
}

$_SESSION['kg_attempts'] = 0;
$_SESSION['kg_auth'] = true;
$_SESSION['kg_login_ts'] = time();
session_regenerate_id(true);
$_SESSION['kg_auth'] = true;
$_SESSION['kg_login_ts'] = time();

kgJson(['ok' => true, 'csrf' => kgCsrfToken()]);
