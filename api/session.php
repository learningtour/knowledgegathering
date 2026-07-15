<?php
require_once __DIR__ . '/../config.php';
kgStartSession();
kgJson([
    'loggedIn' => kgIsLoggedIn(),
    'csrf'     => kgIsLoggedIn() ? kgCsrfToken() : null,
    'hasKey'   => kgApiKey() !== '',
]);
