<?php
ini_set('session.gc_maxlifetime', '86400');
ini_set('session.cookie_lifetime', '86400');

$tipoSessao = '';

if (isset($_POST['tipo_login'])) {
    $tipoSessao = $_POST['tipo_login'] === 'admin' ? 'admin' : ($_POST['tipo_login'] === 'aluno' ? 'aluno' : '');
}

$tipoSolicitado = strtolower((string) ($_GET['tipo'] ?? ''));
if (in_array($tipoSolicitado, ['aluno', 'admin'], true)) {
    $tipoSessao = $tipoSolicitado;
}

if ($tipoSessao === '') {
    $arquivoAtual = basename($_SERVER['SCRIPT_NAME'] ?? '');

    if (in_array($arquivoAtual, ['admin.php', 'login_admin.php', 'validar_qr.php'], true)) {
        $tipoSessao = 'admin';
    } elseif (in_array($arquivoAtual, ['aluno.php', 'login_aluno.php', 'confirmar.php', 'sinopse.php'], true)) {
        $tipoSessao = 'aluno';
    } elseif ($arquivoAtual === 'logout.php') {
        $referer = $_SERVER['HTTP_REFERER'] ?? '';
        $tipoSessao = strpos($referer, 'admin.php') !== false ? 'admin' : 'aluno';
    }
}

session_name($tipoSessao !== '' ? 'MICONTE_' . strtoupper($tipoSessao) : 'MICONTE_DEFAULT');

$params = session_get_cookie_params();
$secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && stripos((string) $_SERVER['HTTP_X_FORWARDED_PROTO'], 'https') !== false);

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

// Renova o cookie enquanto houver uma sessão autenticada.
if (isset($_SESSION['usuario_id']) && session_status() === PHP_SESSION_ACTIVE) {
    setcookie(session_name(), session_id(), [
        'expires' => time() + 86400,
        'path' => $params['path'] ?: '/',
        'domain' => $params['domain'] ?: '',
        'secure' => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
