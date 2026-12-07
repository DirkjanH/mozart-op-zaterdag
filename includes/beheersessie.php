<?php

function beheerSessieStarten(): void
{
    $sessieDuur = 400 * 24 * 60 * 60;

    ini_set('session.use_strict_mode', '1');
    ini_set('session.gc_maxlifetime', (string) $sessieDuur);

    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_set_cookie_params([
            'lifetime' => $sessieDuur,
            'path' => '/',
            'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
    }

    if (($_SESSION['ingelogd'] ?? false) === true) {
        $cookieParams = session_get_cookie_params();
        $cookie = [
            'expires' => time() + $sessieDuur,
            'path' => $cookieParams['path'],
            'secure' => $cookieParams['secure'],
            'httponly' => $cookieParams['httponly'],
            'samesite' => $cookieParams['samesite'] ?? 'Lax',
        ];
        if ($cookieParams['domain'] !== '') {
            $cookie['domain'] = $cookieParams['domain'];
        }
        setcookie(session_name(), session_id(), $cookie);
    }
}
