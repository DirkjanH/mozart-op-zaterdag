<?php
// Log technische fouten op de server, maar toon geen gevoelige details in de browser.
ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

// Beperk misbruik van de beheersessie via scripts en externe websites.
require_once __DIR__ . '/beheersessie.php';
beheerSessieStarten();

if (!isset($_SESSION['ingelogd']) || $_SESSION['ingelogd'] !== true) {
    require_once __DIR__ . '/login_redirect.php';
    $aangevraagdePagina = geldigeRedirectNaInloggen($_SERVER['REQUEST_URI'] ?? '');
    $volgendeUrl = '/includes/login.php';
    // De bestemming gaat ook in de login-URL mee, zodat een ander verzoek de sessiewaarde niet kan overschrijven.
    if ($aangevraagdePagina !== null) {
        $_SESSION['redirect_na_inloggen'] = $aangevraagdePagina;
        $volgendeUrl .= '?terug=' . rawurlencode($aangevraagdePagina);
    }
    header('Location: ' . $volgendeUrl);
    exit;
}
