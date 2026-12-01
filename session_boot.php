<?php
ini_set('session.gc_maxlifetime', '86400');

$params = session_get_cookie_params();
$secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

if (PHP_VERSION_ID >= 70300) {
    session_set_cookie_params([
        'lifetime' => 86400,
        'path' => $params['path'] ?: '/',
        'domain' => $params['domain'] ?: '',
        'secure' => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
} else {
    session_set_cookie_params(86400, $params['path'] ?: '/', $params['domain'] ?: '', $secure, true);
}

session_start();

// Renova a atividade da sessão sem encerrar o login durante o uso.
$_SESSION['ultima_atividade'] = time();
