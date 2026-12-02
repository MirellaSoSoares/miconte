<?php
require_once 'session_boot.php';
include 'miconn.php';

if (!isset($_SESSION['usuario_id']) || ($_SESSION['tipo'] ?? '') !== 'admin') {
    header('Location: index.php');
    exit;
}

$adminNome = $_SESSION['usuario_nome'] ?? 'Administrador';
$mensagem = '';
$tipoMensagem = '';

$reservas = [];
$livros = [];
$alunos = [];
$totalLivros = 0;
$livrosDisponiveis = 0;
$totalReservas = 0;
$totalAlunos = 0;
$config = [
    'prazo_emprestimo' => 7,
    'dias_bloqueio' => 3,
];

try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'salvar_config') {
        $prazo = (int)($_POST['prazo_emprestimo'] ?? 7);
        $diasBloqueio = (int)($_POST['dias_bloqueio'] ?? 3);

        $prazo = max(1, min(30, $prazo));
        $diasBloqueio = max(1, min(30, $diasBloqueio));

        try {
            $db->query('SELECT 1 FROM configuracoes LIMIT 1');
        } catch (Exception $e) {
            $db->exec(
                "CREATE TABLE IF NOT EXISTS configuracoes (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    prazo_emprestimo INT NOT NULL DEFAULT 7,
                    dias_bloqueio INT NOT NULL DEFAULT 3,
                    atualizado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
                )"
            );
        }

        $verifica = $db->query('SELECT id FROM configuracoes LIMIT 1')->fetch(PDO::FETCH_ASSOC);

        if ($verifica) {
            $stmt = $db->prepare(
                'UPDATE configuracoes SET prazo_emprestimo = ?, dias_bloqueio = ?, atualizado_em = NOW() WHERE id = ?'
            );
            $stmt->execute([$prazo, $diasBloqueio, $verifica['id']]);
        } else {
            $stmt = $db->prepare(
                'INSERT INTO configuracoes (prazo_emprestimo, dias_bloqueio) VALUES (?, ?)'
            );
            $stmt->execute([$prazo, $diasBloqueio]);
        }

        $config['prazo_emprestimo'] = $prazo;
        $config['dias_bloqueio'] = $diasBloqueio;

        $mensagem = 'Configurações salvas com sucesso.';
        $tipoMensagem = 'sucesso';
    }

    try {
        $stmt = $db->query('SELECT prazo_emprestimo, dias_bloqueio FROM configuracoes ORDER BY id DESC LIMIT 1');
        $configDb = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($configDb) {
            $config['prazo_emprestimo'] = (int)$configDb['prazo_emprestimo'];
            $config['dias_bloqueio'] = (int)$configDb['dias_bloqueio'];
        }
    } catch (Exception $e) {
        $config = [
            'prazo_emprestimo' => 7,
            'dias_bloqueio' => 3,
        ];
    }

    try {
        if (!$db->query("SHOW COLUMNS FROM livros LIKE 'capa'")->fetch(PDO::FETCH_ASSOC)) {
            $db->exec("ALTER TABLE livros ADD COLUMN capa VARCHAR(255) NULL AFTER autor");
        }
        if (!$db->query("SHOW COLUMNS FROM livros LIKE 'sinopse'")->fetch(PDO::FETCH_ASSOC)) {
            $db->exec("ALTER TABLE livros ADD COLUMN sinopse TEXT NULL AFTER capa");
        }
        if (!$db->query("SHOW COLUMNS FROM livros LIKE 'generos'")->fetch(PDO::FETCH_ASSOC)) {
            $db->exec("ALTER TABLE livros ADD COLUMN generos VARCHAR(100) NULL AFTER sinopse");
        }
        if (!$db->query("SHOW COLUMNS FROM livros LIKE 'status'")->fetch(PDO::FETCH_ASSOC)) {
            $db->exec("ALTER TABLE livros ADD COLUMN status VARCHAR(20) NOT NULL DEFAULT 'disponivel' AFTER quantidade");
        }
    } catch (Exception $e) {
        // As colunas são verificadas novamente pelas consultas seguintes.
    }

    $totalLivros = (int)$db->query('SELECT COUNT(*) FROM livros')->fetchColumn();
    $livrosDisponiveis = (int)$db->query("SELECT COALESCE(SUM(CASE WHEN status = 'disponivel' THEN quantidade ELSE 0 END), 0) FROM livros")->fetchColumn();
    $totalReservas = (int)$db->query("SELECT COUNT(*) FROM reservas r JOIN usuarios u ON u.id = r.aluno_id WHERE u.tipo = 'aluno'")->fetchColumn();
    $totalAlunos = (int)$db->query("SELECT COUNT(*) FROM usuarios WHERE tipo = 'aluno'")->fetchColumn();

    $reservas = $db->query("
        SELECT r.id, r.aluno_email, u.nome, l.titulo, r.data, r.hora, r.criado_em
        FROM reservas r
        JOIN usuarios u ON r.aluno_id = u.id
        JOIN livros l ON r.livro_id = l.id
        WHERE u.tipo = 'aluno'
        ORDER BY r.data ASC, r.hora ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    $livros = $db->query("\n        SELECT id, titulo, autor, generos, quantidade, status\n        FROM livros\n        ORDER BY titulo ASC\n    ")->fetchAll(PDO::FETCH_ASSOC);

    $alunos = $db->query("
        SELECT id, nome, email
        FROM usuarios
        WHERE tipo = 'aluno'
        ORDER BY nome ASC
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $mensagem = 'Ocorreu um erro ao processar a operação.';
    $tipoMensagem = 'erro';
}

try {
    // Remover automaticamente reservas antigas vinculadas a contas administrativas.
    $db->exec("UPDATE livros l JOIN reservas r ON r.livro_id = l.id JOIN usuarios u ON u.id = r.aluno_id SET l.quantidade = LEAST(l.quantidade + 1, 20) WHERE u.tipo = 'admin'");
    $db->exec("DELETE r FROM reservas r JOIN usuarios u ON u.id = r.aluno_id WHERE u.tipo = 'admin'");
} catch (Exception $e) {
    // Ignorar erros ao remover reservas antigas.
}

if (isset($_GET['acao']) && $_GET['acao'] === 'obter_livro') {
    header('Content-Type: application/json; charset=utf-8');

    $id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
    if (!$id) {
        http_response_code(400);
        echo json_encode(['success' => false, 'mensagem' => 'ID inválido']);
        exit;
    }

    try {
        $stmt = $db->prepare('SELECT id, titulo, autor, capa, generos, quantidade, status FROM livros WHERE id = :id');
        $stmt->execute([':id' => $id]);
        $livro = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$livro) {
            http_response_code(404);
            echo json_encode(['success' => false, 'mensagem' => 'Livro não encontrado']);
            exit;
        }

        echo json_encode($livro, JSON_UNESCAPED_UNICODE);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'mensagem' => 'Erro ao carregar o livro']);
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['acao'] ?? '', ['adicionar_livro', 'editar_livro', 'excluir_livro'], true)) {
    header('Content-Type: application/json; charset=utf-8');

    $acao = $_POST['acao'];

    if ($acao === 'excluir_livro') {
        $id = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT);
        if (!$id) {
            http_response_code(400);
            echo json_encode(['success' => false, 'mensagem' => 'ID inválido']);
            exit;
        }

        try {
            $stmt = $db->prepare('DELETE FROM livros WHERE id = ?');
            $stmt->execute([$id]);

            echo json_encode(['success' => true, 'id' => $id], JSON_UNESCAPED_UNICODE);
        } catch (Exception $e) {
            http_response_code(409);
            echo json_encode(['success' => false, 'mensagem' => 'Não foi possível excluir: o livro possui registros vinculados.']);
        }
        exit;
    }

    $titulo = trim((string)($_POST['titulo'] ?? ''));
    $autor = trim((string)($_POST['autor'] ?? ''));
    $quantidade = filter_input(INPUT_POST, 'quantidade', FILTER_VALIDATE_INT);

    if (($acao === 'adicionar_livro' && ($titulo === '' || $autor === '')) || $quantidade === false || $quantidade < 0 || $quantidade > 20) {
        http_response_code(400);
        echo json_encode(['success' => false, 'mensagem' => 'A quantidade deve estar entre 0 e 20.']);
        exit;
    }

    $status = (string)($_POST['status'] ?? 'disponivel');
    if (!in_array($status, ['disponivel', 'indisponivel'], true)) {
        $status = 'disponivel';
    }

    $generosPermitidos = ['Terror', 'Romance', 'Fantasia', 'Ficção científica', 'Ação e aventura'];
    $genero = trim((string)($_POST['genero'] ?? ''));
    if (!in_array($genero, $generosPermitidos, true)) {
        $genero = 'Romance';
    }

    try {
        if ($acao === 'adicionar_livro') {
            if ($quantidade === 0) {
                $status = 'indisponivel';
            }

            $sinopse = trim((string)($_POST['sinopse'] ?? ''));

            $capaNome = null;
            if (isset($_FILES['capa']) && ($_FILES['capa']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                if (($_FILES['capa']['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
                    http_response_code(400);
                    echo json_encode(['success' => false, 'mensagem' => 'Erro ao enviar a imagem da capa.']);
                    exit;
                }

                $extensao = strtolower(pathinfo($_FILES['capa']['name'], PATHINFO_EXTENSION));
                if (!in_array($extensao, ['png', 'jpg', 'jpeg'], true)) {
                    http_response_code(400);
                    echo json_encode(['success' => false, 'mensagem' => 'A capa deve ser PNG, JPG ou JPEG.']);
                    exit;
                }

                $pasta = __DIR__ . '/imagens/capas';
                if (!is_dir($pasta) && !mkdir($pasta, 0775, true)) {
                    throw new Exception('Não foi possível criar a pasta de capas.');
                }

                $capaNome = 'capas/' . uniqid('capa_', true) . '.' . $extensao;
                if (!move_uploaded_file($_FILES['capa']['tmp_name'], __DIR__ . '/imagens/' . $capaNome)) {
                    http_response_code(500);
                    echo json_encode(['success' => false, 'mensagem' => 'Não foi possível salvar a imagem da capa.']);
                    exit;
                }
            }

            $stmt = $db->prepare('INSERT INTO livros (titulo, autor, capa, sinopse, generos, quantidade, status) VALUES (?, ?, ?, ?, ?, ?, ?)');
            $stmt->execute([$titulo, $autor, $capaNome, $sinopse, $genero, $quantidade, $status]);

            echo json_encode([
                'success' => true,
                'id' => (int)$db->lastInsertId(),
                'status' => $status,
                'genero' => $genero
            ], JSON_UNESCAPED_UNICODE);
        } else {
            $id = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT);
            if (!$id) {
                http_response_code(400);
                echo json_encode(['success' => false, 'mensagem' => 'ID inválido']);
                exit;
            }

            $capaNova = null;
            $capaAtualizada = false;

            if (isset($_FILES['capa']) && ($_FILES['capa']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                if (($_FILES['capa']['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
                    http_response_code(400);
                    echo json_encode(['success' => false, 'mensagem' => 'Erro ao enviar a imagem da capa.']);
                    exit;
                }

                $extensao = strtolower(pathinfo($_FILES['capa']['name'], PATHINFO_EXTENSION));
                if (!in_array($extensao, ['png', 'jpg', 'jpeg'], true)) {
                    http_response_code(400);
                    echo json_encode(['success' => false, 'mensagem' => 'A capa deve ser PNG, JPG ou JPEG.']);
                    exit;
                }

                $pasta = __DIR__ . '/imagens/capas';
                if (!is_dir($pasta) && !mkdir($pasta, 0775, true)) {
                    throw new Exception('Não foi possível criar a pasta de capas.');
                }

                $capaNova = 'capas/' . uniqid('capa_', true) . '.' . $extensao;
                if (!move_uploaded_file($_FILES['capa']['tmp_name'], __DIR__ . '/imagens/' . $capaNova)) {
                    http_response_code(500);
                    echo json_encode(['success' => false, 'mensagem' => 'Não foi possível salvar a imagem da capa.']);
                    exit;
                }

                $capaAtualizada = true;
            }

            if ($capaAtualizada) {
                $stmtCapa = $db->prepare('SELECT capa FROM livros WHERE id = ?');
                $stmtCapa->execute([$id]);
                $capaAntiga = $stmtCapa->fetchColumn();

                $stmt = $db->prepare('UPDATE livros SET quantidade = ?, status = ?, generos = ?, capa = ? WHERE id = ?');
                $stmt->execute([$quantidade, $status, $genero, $capaNova, $id]);

                if (!empty($capaAntiga) && $capaAntiga !== $capaNova) {
                    $arquivoAntigo = __DIR__ . '/imagens/' . str_replace('/', DIRECTORY_SEPARATOR, $capaAntiga);
                    if (is_file($arquivoAntigo) && strpos(str_replace('\\', '/', $capaAntiga), 'capas/') === 0) {
                        @unlink($arquivoAntigo);
                    }
                }
            } else {
                $stmt = $db->prepare('UPDATE livros SET quantidade = ?, status = ?, generos = ? WHERE id = ?');
                $stmt->execute([$quantidade, $status, $genero, $id]);

                $stmtCapa = $db->prepare('SELECT capa FROM livros WHERE id = ?');
                $stmtCapa->execute([$id]);
                $capaNova = $stmtCapa->fetchColumn();
            }

            echo json_encode([
                'success' => true,
                'id' => $id,
                'status' => $status,
                'genero' => $genero,
                'capa' => $capaNova ?: null
            ], JSON_UNESCAPED_UNICODE);
        }
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'mensagem' => 'Erro ao processar o livro']);
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'excluir_reserva') {
    header('Content-Type: application/json; charset=utf-8');

    $id = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT);
    if (!$id) {
        http_response_code(400);
        echo json_encode(['success' => false, 'mensagem' => 'Reserva inválida']);
        exit;
    }

    try {
        $db->beginTransaction();

        $stmt = $db->prepare("
            SELECT r.id, r.livro_id
            FROM reservas r
            JOIN usuarios u ON u.id = r.aluno_id
            WHERE r.id = ? AND u.tipo = 'aluno'
            FOR UPDATE
        ");
        $stmt->execute([$id]);
        $reserva = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$reserva) {
            $db->rollBack();
            http_response_code(404);
            echo json_encode(['success' => false, 'mensagem' => 'Reserva não encontrada']);
            exit;
        }

        $livroId = (int)$reserva['livro_id'];

        $delete = $db->prepare('DELETE FROM reservas WHERE id = ?');
        $delete->execute([$id]);

        $update = $db->prepare("UPDATE livros SET quantidade = LEAST(quantidade + 1, 20), status = 'disponivel' WHERE id = ?");
        $update->execute([$livroId]);

        $stmtLivro = $db->prepare('SELECT quantidade, status FROM livros WHERE id = ?');
        $stmtLivro->execute([$livroId]);
        $livroAtualizado = $stmtLivro->fetch(PDO::FETCH_ASSOC);

        $db->commit();
        echo json_encode([
            'success' => true,
            'id' => $id,
            'livro_id' => $livroId,
            'quantidade' => (int)($livroAtualizado['quantidade'] ?? 0),
            'status' => $livroAtualizado['status'] ?? 'disponivel'
        ], JSON_UNESCAPED_UNICODE);
    } catch (Exception $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        http_response_code(500);
        echo json_encode(['success' => false, 'mensagem' => 'Não foi possível excluir a reserva']);
    }
    exit;
}
?>

<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>MiConte+ | Admin</title>
    <style>
        :root {
            --vinho: #722f37;
            --vinho-escuro: #4f2028;
            --vinho-claro: #8d4d56;
            --bege: #f5f5dc;
            --bege-claro: #fffaf3;
            --bege-card: #e9e0d0;
            --areia: #918a70;
            --salmao: #f3cbc0;
            --dourado: #f3d55f;
            --texto: #2d2d2d;
            --texto-suave: #5e564d;
            --branco: #ffffff;
            --cinza: #f3f3f3;
            --verde: #2d7d46;
            --vermelho: #b33a3a;
            --amarelo: #cf9a2a;
            --sombra: 0 12px 28px rgba(36,22,18,0.12);
        }

        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
        }

        html {
            scroll-behavior: smooth;
        }

        body {
            margin: 0;
            font-family: Arial, sans-serif;
            background: linear-gradient(180deg, #f4edd6 0%, #ece0c0 100%);
            color: var(--texto);
            position: relative;
            overflow-x: hidden;
        }

        body::before {
            content: "";
            position: fixed;
            inset: 0;
            background:
                radial-gradient(circle at 20% 20%, rgba(255,255,255,0.22), transparent 20%),
                radial-gradient(circle at 80% 30%, rgba(122,113,92,0.08), transparent 18%),
                linear-gradient(90deg, rgba(255,255,255,0.08), rgba(0,0,0,0.02)),
                repeating-linear-gradient(0deg, rgba(120,105,82,0.02) 0, rgba(120,105,82,0.02) 1px, transparent 1px, transparent 6px);
            pointer-events: none;
            opacity: 0.95;
            z-index: 0;
        }

        a {
            text-decoration: none;
            color: inherit;
        }

        .admin-layout {
            display: flex;
            min-height: 100vh;
            width: 100%;
            position: relative;
            z-index: 1;
        }

        .sidebar {
            position: sticky;
            top: 0;
            width: 250px;
            height: 100vh;
            min-height: 100vh;
            background: linear-gradient(180deg, var(--vinho) 0%, #5d2a31 100%);
            color: var(--branco);
            padding: 0 12px 18px;
            border-right: 1px solid rgba(255,255,255,0.18);
            box-shadow: 12px 0 24px rgba(114,47,55,0.15);
            overflow-y: auto;
        }

        .logo-box {
            min-height: 150px;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            margin-bottom: 12px;
            padding: 14px 10px 16px;
            border-bottom: 1px solid rgba(255,255,255,0.18);
            background: rgba(255,255,255,0.02);
        }

        .logo-box img {
            width: 110px;
            height: auto;
            margin-bottom: 8px;
            filter: drop-shadow(0 8px 18px rgba(0,0,0,0.18));
        }

        .logo-box h2 {
            font-size: clamp(1.2rem, 1.6vw, 1.7rem);
            line-height: 1.1;
            font-weight: 800;
            letter-spacing: -0.06em;
            text-align: center;
        }

        .nav {
            display: flex;
            flex-direction: column;
            gap: 9px;
            padding-top: 8px;
        }

        .nav a {
            display: flex;
            align-items: center;
            min-height: 48px;
            padding: 12px 14px;
            border-radius: 16px;
            border: 1px solid rgba(255,255,255,0.04);
            background: rgba(255,255,255,0.05);
            color: var(--branco);
            font-size: 0.98rem;
            font-weight: 700;
            transition: all 0.25s ease;
            box-shadow: inset 0 1px 0 rgba(255,255,255,0.05);
        }

        .nav a:hover,
        .nav a.active {
            background: linear-gradient(135deg, rgba(255,255,255,0.11), rgba(243,203,192,0.08));
            border-color: rgba(243,203,192,0.55);
            box-shadow: inset 0 0 0 1px rgba(255,255,255,0.08), 0 9px 16px rgba(0,0,0,0.08);
            transform: translateX(2px);
        }

        .logout-box {
            margin-top: 20px;
            padding-top: 12px;
            border-top: 1px solid rgba(255,255,255,0.18);
        }

        .logout-box a {
            display: block;
            background: rgba(255,255,255,0.08);
            border: 1px solid rgba(255,255,255,0.06);
            border-radius: 16px;
            padding: 12px 14px;
            text-align: center;
            font-weight: 700;
        }

        .content {
            flex: 1;
            min-width: 0;
            padding: 18px 18px 32px;
            position: relative;
        }

        .content::before {
            content: "";
            position: absolute;
            inset: 0;
            background:
                linear-gradient(180deg, rgba(255,255,255,0.08), rgba(255,255,255,0.02)),
                repeating-linear-gradient(0deg, rgba(120,105,82,0.02) 0, rgba(120,105,82,0.02) 1px, transparent 1px, transparent 6px);
            pointer-events: none;
        }

        .topbar {
            position: relative;
            z-index: 1;
            display: flex;
            justify-content: space-between;
            align-items: center;
            max-width: 1180px;
            margin: 0 auto 18px;
            padding: 14px 16px;
            background: rgba(255,255,255,0.68);
            border: 1px solid rgba(114,47,55,0.08);
            border-radius: 16px;
            box-shadow: 0 10px 24px rgba(114,47,55,0.12);
        }

        .topbar h1 {
            font-size: clamp(1.25rem, 2vw, 1.7rem);
            color: var(--vinho-escuro);
            letter-spacing: -0.04em;
        }

        .user-badge {
            background: var(--vinho);
            color: var(--branco);
            padding: 10px 14px;
            border-radius: 999px;
            font-weight: 700;
        }

        .alerta {
            margin-bottom: 18px;
            padding: 12px 14px;
            border-radius: 10px;
            font-weight: 700;
        }

        .alerta.sucesso {
            background: rgba(45, 125, 70, 0.12);
            border: 1px solid rgba(45, 125, 70, 0.25);
            color: var(--verde);
        }

        .alerta.erro {
            background: rgba(179, 58, 58, 0.12);
            border: 1px solid rgba(179, 58, 58, 0.22);
            color: var(--vermelho);
        }

        .dashboard-grid {
            position: relative;
            z-index: 1;
            max-width: 1180px;
            margin: 0 auto 18px;
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
            gap: 12px;
        }

        .card {
            min-height: 150px;
            background: rgba(255,255,255,0.78);
            border: 1px solid rgba(114,47,55,0.08);
            border-radius: 16px;
            padding: 18px;
            box-shadow: 0 10px 24px rgba(114,47,55,0.10);
            transition: transform 0.2s ease, box-shadow 0.2s ease;
        }

        .card:hover {
            transform: translateY(-2px);
            box-shadow: 0 14px 26px rgba(114,47,55,0.14);
        }

        .card .valor {
            font-size: clamp(1.7rem, 3vw, 2.3rem);
        }

        .panel {
            position: relative;
            z-index: 1;
            max-width: 1180px;
            margin: 18px auto 0;
            background: rgba(255,255,255,0.78);
            border: 1px solid rgba(114,47,55,0.08);
            border-radius: 16px;
            box-shadow: 0 10px 24px rgba(114,47,55,0.10);
            padding: 22px;
        }

        .panel h3 {
            margin-bottom: 16px;
            color: var(--vinho-escuro);
            font-size: clamp(1.2rem, 1.9vw, 1.7rem);
            font-weight: 800;
            letter-spacing: -0.04em;
        }

        table {
            background: rgba(255,255,255,0.45);
        }

        th {
            background: rgba(114,47,55,0.06);
        }

        tr:hover td {
            background: rgba(244,237,214,0.45);
        }

        .btn.primary {
            background: linear-gradient(135deg, var(--vinho) 0%, var(--vinho-claro) 100%);
            box-shadow: 0 8px 16px rgba(114,47,55,0.12);
        }

        .user-badge {
            background: var(--vinho);
            color: var(--branco);
            padding: 10px 14px;
            border-radius: 999px;
            font-weight: 700;
        }

        .alerta {
            margin-bottom: 18px;
            padding: 12px 14px;
            border-radius: 10px;
            font-weight: 700;
        }

        .alerta.sucesso {
            background: rgba(45, 125, 70, 0.12);
            border: 1px solid rgba(45, 125, 70, 0.25);
            color: var(--verde);
        }

        .alerta.erro {
            background: rgba(179, 58, 58, 0.12);
            border: 1px solid rgba(179, 58, 58, 0.22);
            color: var(--vermelho);
        }

        .dashboard-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 18px;
            margin-bottom: 28px;
        }

        .card {
            background: rgba(255,255,255,0.8);
            border: 1px solid rgba(114, 47, 55, 0.08);
            border-radius: 16px;
            padding: 22px 18px;
            box-shadow: var(--sombra);
        }

        .card .label {
            color: var(--texto-suave);
            font-size: 0.82rem;
            margin-bottom: 10px;
            text-transform: uppercase;
            letter-spacing: 0.06em;
        }

        .card .valor {
            font-size: 2rem;
            font-weight: 800;
            color: var(--vinho-escuro);
        }

        .card .sub {
            margin-top: 8px;
            color: var(--texto-suave);
            font-size: 0.9rem;
        }

        .panel {
            background: rgba(255,255,255,0.8);
            border: 1px solid rgba(114, 47, 55, 0.08);
            border-radius: 16px;
            box-shadow: var(--sombra);
            padding: 22px;
            margin-top: 24px;
        }

        .panel h3 {
            margin-bottom: 18px;
            color: var(--vinho-escuro);
            font-size: 1.25rem;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            overflow: hidden;
            border-radius: 12px;
        }

        th, td {
            text-align: left;
            padding: 12px 10px;
            border-bottom: 1px solid rgba(114, 47, 55, 0.08);
            vertical-align: middle;
        }

        th {
            background: rgba(114, 47, 55, 0.04);
            color: var(--vinho-escuro);
            font-size: 0.85rem;
            text-transform: uppercase;
            letter-spacing: 0.05em;
        }

        td {
            font-size: 0.95rem;
        }

        .badge {
            display: inline-block;
            padding: 6px 10px;
            border-radius: 999px;
            font-size: 0.75rem;
            font-weight: 700;
        }

        .badge.ativo {
            background: rgba(45, 125, 70, 0.12);
            color: var(--verde);
        }

        .badge.inativo {
            background: rgba(179, 58, 58, 0.12);
            color: var(--vermelho);
        }

        .btn {
            padding: 9px 13px;
            border: none;
            border-radius: 10px;
            cursor: pointer;
            font-weight: 700;
            transition: 0.2s ease;
        }

        .btn.primary {
            background: var(--vinho);
            color: var(--branco);
        }

        .btn.secondary {
            background: rgba(114, 47, 55, 0.08);
            color: var(--vinho-escuro);
        }

        .btn.warning {
            background: rgba(207, 154, 42, 0.18);
            color: #7d5705;
        }

        .btn:hover {
            filter: brightness(0.98);
        }

        .form-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
            gap: 18px;
        }

        .campo {
            display: flex;
            flex-direction: column;
            gap: 8px;
        }

        .campo label {
            font-weight: 700;
            color: var(--vinho-escuro);
            font-size: 0.9rem;
        }

        .campo input,
        .campo textarea {
            padding: 11px 12px;
            border: 1px solid rgba(114, 47, 55, 0.15);
            border-radius: 10px;
            font-size: 0.96rem;
            background: #fff;
        }

        .campo textarea {
            min-height: 90px;
            resize: vertical;
        }

        .actions {
            margin-top: 18px;
            display: flex;
            gap: 12px;
            flex-wrap: wrap;
        }

        .seguranca-list {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
            gap: 16px;
        }

        .seguranca-item {
            border: 1px solid rgba(114, 47, 55, 0.08);
            border-radius: 12px;
            padding: 18px;
            background: rgba(114, 47, 55, 0.02);
        }

        .seguranca-item h4 {
            margin-bottom: 8px;
            color: var(--vinho-escuro);
        }

        .seguranca-item p {
            color: var(--texto-suave);
            font-size: 0.9rem;
            line-height: 1.5;
        }

        .search {
            width: 100%;
            padding: 11px 12px;
            border: 1px solid rgba(114, 47, 55, 0.15);
            border-radius: 10px;
            margin-bottom: 16px;
            background: #fff;
        }

        .table-container {
            width: 100%;
            overflow-x: auto;
        }

        .qr-grid {
            display: grid;
            grid-template-columns: minmax(220px, 1fr) auto;
            gap: 12px;
            align-items: end;
        }

        .qr-result {
            margin-top: 16px;
            padding: 14px;
            border-radius: 10px;
            background: rgba(114, 47, 55, 0.04);
        }

        .campo-select {
            width: 100%;
            min-width: 150px;
            padding: 9px 10px;
            border: 1px solid rgba(114,47,55,0.15);
            border-radius: 10px;
            background: #fff;
            color: var(--texto);
        }

        .panel-heading {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            margin-bottom: 16px;
        }

        .panel-heading h3 {
            margin-bottom: 0;
        }

        .icon-action {
            width: 42px;
            height: 42px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            border: 0;
            border-radius: 50%;
            cursor: pointer;
            color: var(--vinho-escuro);
            background: rgba(114,47,55,0.08);
            font-size: 1.15rem;
            font-weight: 800;
            transition: 0.2s ease;
        }

        .icon-action.add {
            background: #ffd84d;
            color: #5d4a00;
            box-shadow: 0 7px 16px rgba(207,154,42,0.22);
            font-size: 1.55rem;
        }

        .icon-action.delete {
            background: rgba(179,58,58,0.12);
            color: var(--vermelho);
        }

        .icon-action:hover {
            transform: translateY(-2px);
            filter: brightness(0.98);
        }

        .modal {
            display: none;
            position: fixed;
            inset: 0;
            z-index: 1000;
            background: rgba(45, 29, 24, 0.55);
            padding: 28px 16px;
            overflow-y: auto;
        }

        .modal-conteudo {
            width: min(520px, 100%);
            margin: 8vh auto 0;
            background: #fffaf3;
            border: 1px solid rgba(114,47,55,0.12);
            border-radius: 16px;
            padding: 22px;
            box-shadow: 0 18px 50px rgba(45,29,24,0.28);
        }

        .modal-conteudo h3 {
            margin-bottom: 18px;
            color: var(--vinho-escuro);
        }

        .fechar {
            float: right;
            cursor: pointer;
            color: var(--vinho);
            font-size: 1.8rem;
            line-height: 1;
        }

        .campo select {
            padding: 11px 12px;
            border: 1px solid rgba(114,47,55,0.15);
            border-radius: 10px;
            background: #fff;
        }

        @media (max-width: 900px) {
            .admin-layout {
                flex-direction: column;
            }

            .sidebar {
                width: 100%;
                height: auto;
                min-height: auto;
                position: relative;
                overflow: visible;
            }

            .logo-box {
                min-height: 120px;
            }

            .logo-box img {
                width: 90px;
            }

            .nav {
                display: grid;
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }

            .content {
                width: 100%;
                max-width: 100%;
                padding: 16px 12px 32px;
            }

            .topbar {
                flex-direction: column;
                align-items: flex-start;
                gap: 10px;
            }

            .dashboard-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }

            .form-grid,
            .qr-grid,
            .seguranca-list {
                grid-template-columns: 1fr;
            }

            .modal-conteudo {
                max-height: calc(100vh - 32px);
                overflow-y: auto;
            }

            .table-container {
                -webkit-overflow-scrolling: touch;
            }

            table {
                min-width: 620px;
            }
        }

        @media (max-width: 540px) {
            .nav,
            .dashboard-grid {
                grid-template-columns: 1fr;
            }

            .panel {
                padding: 16px 12px;
            }

            .table-container {
                margin-right: -4px;
            }
        }
    </style>
</head>
<body>
    <div class="admin-layout">
        <aside class="sidebar">
            <div class="logo-box">
                <img src="imagens/logo_miconte.png" alt="MiConte+">
                <h2>Painel Admin</h2>
            </div>

            <nav class="nav">
                <a href="#dashboard" class="active">Dashboard</a>
                <a href="#reservas">Reservas</a>
                <a href="#livros">Livros</a>
                <a href="#alunos">Alunos</a>
                <a href="#validar-qr">Validar QR</a>
                <a href="#configurações">Configurações</a>
            </nav>

            <div class="logout-box">
                <a href="logout.php?tipo=admin">Sair</a>
            </div>
        </aside>

        <main class="content">
            <div class="topbar">
                <h1>Bem-vindo, <?php echo htmlspecialchars($adminNome); ?></h1>
                <div class="user-badge">Administrador</div>
            </div>

            <?php if ($mensagem !== ''): ?>
                <div class="alerta <?php echo $tipoMensagem === 'sucesso' ? 'sucesso' : 'erro'; ?>">
                    <?php echo htmlspecialchars($mensagem); ?>
                </div>
            <?php endif; ?>

            <section id="dashboard">
                <div class="dashboard-grid">
                    <div class="card">
                        <div class="label">Prazo de empréstimo</div>
                        <div class="valor"><?php echo (int)$config['prazo_emprestimo']; ?> dias</div>
                        <div class="sub">Configuração atual do sistema.</div>
                    </div>

                    <div class="card">
                        <div class="label">Livros cadastrados</div>
                        <div class="valor"><?php echo (int)$totalLivros; ?></div>
                        <div class="sub">Exemplares disponíveis: <?php echo (int)$livrosDisponiveis; ?></div>
                    </div>

                    <div class="card">
                        <div class="label">Reservas realizadas</div>
                        <div class="valor"><?php echo (int)$totalReservas; ?></div>
                        <div class="sub">Reservas registradas no sistema.</div>
                    </div>

                    <div class="card">
                        <div class="label">Alunos cadastrados</div>
                        <div class="valor"><?php echo (int)$totalAlunos; ?></div>
                        <div class="sub">Contas do tipo aluno.</div>
                    </div>
                </div>
            </section>

            <section id="reservas" class="panel">
                <h3>Reservas</h3>

                <div class="table-container">
                    <table>
                        <thead>
                            <tr>
                                <th>Aluno</th>
                                <th>E-mail</th>
                                <th>Livro</th>
                                <th>Data</th>
                                <th>Hora</th>
                                <th>Ações</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (!empty($reservas)): ?>
                                <?php foreach ($reservas as $reserva): ?>
                                    <tr>
                                        <td><?php echo htmlspecialchars($reserva['nome']); ?></td>
                                        <td><?php echo htmlspecialchars($reserva['aluno_email']); ?></td>
                                        <td><?php echo htmlspecialchars($reserva['titulo']); ?></td>
                                        <td><?php echo date('d/m/Y', strtotime($reserva['data'])); ?></td>
                                        <td><?php echo htmlspecialchars($reserva['hora']); ?></td>
                                        <td>
                                            <button type="button" class="icon-action delete" onclick="excluirReserva(<?php echo (int)$reserva['id']; ?>)" title="Excluir reserva" aria-label="Excluir reserva">🗑</button>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="6" style="text-align:center; color:#666;">Nenhuma reserva encontrada.</td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </section>

            <section id="livros" class="panel">
                <div class="panel-heading">
                    <h3>Livros</h3>
                    <button type="button" class="icon-action add" onclick="abrirModalAdicionarLivro()" title="Adicionar novo livro" aria-label="Adicionar novo livro">+</button>
                </div>

                <div class="table-container">
                    <table>
                        <thead>
                            <tr>
                                <th>Título</th>
                                <th>Autor</th>
                                <th>Gênero</th>
                                <th>Quantidade</th>
                                <th>Status</th>
                                <th>Ações</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (!empty($livros)): ?>
                                <?php foreach ($livros as $livro): ?>
                                    <?php
                                        $statusLivro = $livro['status'] ?? 'disponivel';
                                        $disponivel = $statusLivro === 'disponivel' && (int)$livro['quantidade'] > 0;
                                        $generoLivro = $livro['generos'] ?: 'Romance';
                                    ?>
                                    <tr data-id="<?php echo (int)$livro['id']; ?>">
                                        <td><?php echo htmlspecialchars($livro['titulo']); ?></td>
                                        <td><?php echo htmlspecialchars($livro['autor']); ?></td>
                                        <td><?php echo htmlspecialchars($generoLivro); ?></td>
                                        <td><?php echo (int)$livro['quantidade']; ?></td>
                                        <td>
                                            <span class="badge <?php echo $disponivel ? 'ativo' : 'inativo'; ?>">
                                                <?php echo $disponivel ? 'Disponível' : 'Indisponível'; ?>
                                            </span>
                                        </td>
                                        <td>
                                            <div style="display:flex; gap:8px;">
                                                <button type="button" class="icon-action" onclick="abrirModalEditarLivro(<?php echo (int)$livro['id']; ?>)" title="Editar livro" aria-label="Editar <?php echo htmlspecialchars($livro['titulo']); ?>">✎</button>
                                                <button type="button" class="icon-action delete" onclick="excluirLivro(<?php echo (int)$livro['id']; ?>)" title="Excluir livro" aria-label="Excluir <?php echo htmlspecialchars($livro['titulo']); ?>">🗑</button>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="6" style="text-align:center; color:#666;">Nenhum livro encontrado.</td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </section>

            <section id="alunos" class="panel">
                <h3>Alunos</h3>

                <div class="table-container">
                    <table>
                        <thead>
                            <tr>
                                <th>Nome</th>
                                <th>E-mail</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (!empty($alunos)): ?>
                                <?php foreach ($alunos as $aluno): ?>
                                    <tr>
                                        <td><?php echo htmlspecialchars($aluno['nome']); ?></td>
                                        <td><?php echo htmlspecialchars($aluno['email']); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="4" style="text-align:center; color:#666;">Nenhum aluno encontrado.</td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </section>

            <section id="validar-qr" class="panel">
                <h3>Validar QR Code</h3>

                <div class="campo">
                    <label for="codigo_qr">Código QR</label>
                    <div style="display:flex; align-items:center; gap:10px;">
                        <input type="text" id="codigo_qr" placeholder="Escaneie ou digite o código QR" style="flex:1; min-width:0;">
                        <button type="button" id="abrirCameraQr" title="Escanear pelo QR Code" aria-label="Abrir câmera para escanear QR Code" style="width:48px; height:48px; flex-shrink:0; border:2px solid #f3d55f; border-radius:8px; background:#fff; color:#722f37; cursor:pointer; font-size:1.35rem;">📷</button>
                    </div>
                </div>

                <div class="actions" style="margin-top: 18px;">
                    <button class="btn primary" onclick="validarQRCode()">
                        Validar QR Code
                    </button>
                </div>

                <div class="qr-result" id="resultado_validacao" style="display:none; margin-top:16px;">
                    <strong>Resultado da validação:</strong>
                    <div id="dados_qr"></div>
                </div>
            </section>

            <section id="configuracoes" class="panel">
                <h3>Configurações gerais</h3>

                <form method="POST">
                    <input type="hidden" name="acao" value="salvar_config">

                    <div class="form-grid">
                        <div class="campo">
                            <label for="prazo_emprestimo">Prazo de empréstimo (dias)</label>
                            <input type="number" id="prazo_emprestimo" name="prazo_emprestimo" min="1" max="30" value="<?php echo (int)$config['prazo_emprestimo']; ?>">
                        </div>

                        <div class="campo">
                            <label for="dias_bloqueio">Dias de bloqueio</label>
                            <input type="number" id="dias_bloqueio" name="dias_bloqueio" min="1" max="30" value="<?php echo (int)$config['dias_bloqueio']; ?>">
                        </div>
                    </div>

                    <div class="actions">
                        <button type="submit" class="btn primary">Salvar mudanças</button>
                    </div>
                </form>

                <div class="campo" style="margin-top:20px;">
                    <label>Como funciona o bloqueio</label>
                    <div class="seguranca-item">
                        <p>Quando o prazo de empréstimo termina e o aluno ainda não devolveu o livro, o aluno fica bloqueado pelo período configurado em "Dias de bloqueio". Durante esse período, ele não poderá realizar novas reservas.</p>
                    </div>
                </div>
            </section>
        </main>
    </div>

    <!-- Modais -->
    <div id="modalAdicionarLivro" class="modal">
        <div class="modal-conteudo">
            <span class="fechar" onclick="fecharModal('modalAdicionarLivro')">&times;</span>
            <h3>Adicionar Novo Livro</h3>

            <form id="formAdicionarLivro" enctype="multipart/form-data">
                <input type="hidden" name="acao" value="adicionar_livro">
                <div class="campo">
                    <label for="novo_titulo">Título</label>
                    <input type="text" id="novo_titulo" name="titulo" required>
                </div>

                <div class="campo">
                    <label for="novo_autor">Autor</label>
                    <input type="text" id="novo_autor" name="autor" required>
                </div>

                <div class="campo">
                    <label for="nova_quantidade">Quantidade</label>
                    <input type="number" id="nova_quantidade" name="quantidade" min="0" max="20" required>
                </div>

                <div class="campo">
                    <label for="nova_sinopse">Sinopse</label>
                    <textarea id="nova_sinopse" name="sinopse" rows="3"></textarea>
                </div>

                <div class="campo">
                    <label for="novo_genero">Gênero</label>
                    <select id="novo_genero" name="genero">
                        <option value="Romance">Romance</option>
                        <option value="Terror">Terror</option>
                        <option value="Fantasia">Fantasia</option>
                        <option value="Ficção científica">Ficção científica</option>
                        <option value="Ação e aventura">Ação e aventura</option>
                    </select>
                </div>

                <div class="campo">
                    <label for="nova_capa">Capa (PNG, JPG, JPEG)</label>
                    <input type="file" id="nova_capa" name="capa" accept="image/png, image/jpeg">
                </div>

                <div class="actions" style="margin-top: 18px;">
                    <button type="submit" class="btn primary">
                        Adicionar livro
                    </button>
                </div>
            </form>
        </div>
    </div>

    <div id="modalEditarLivro" class="modal">
        <div class="modal-conteudo">
            <span class="fechar" onclick="fecharModal('modalEditarLivro')">&times;</span>
            <h3>Editar Livro</h3>

            <form id="formEditarLivro" enctype="multipart/form-data">
                <input type="hidden" name="acao" value="editar_livro">
                <input type="hidden" id="editar_livro_id" name="id">

                <div class="campo">
                    <label for="editar_quantidade">Quantidade</label>
                    <input type="number" id="editar_quantidade" name="quantidade" min="0" max="20" required>
                </div>

                <div class="campo">
                    <label for="editar_status">Status</label>
                    <select id="editar_status" name="status">
                        <option value="disponivel">Disponível</option>
                        <option value="indisponivel">Indisponível</option>
                    </select>
                </div>

                <div class="campo">
                    <label for="editar_genero">Gênero</label>
                    <select id="editar_genero" name="genero">
                        <option value="Romance">Romance</option>
                        <option value="Terror">Terror</option>
                        <option value="Fantasia">Fantasia</option>
                        <option value="Ficção científica">Ficção científica</option>
                        <option value="Ação e aventura">Ação e aventura</option>
                    </select>
                </div>

                <div class="campo">
                    <label for="editar_capa">Nova capa (PNG, JPG, JPEG)</label>
                    <input type="file" id="editar_capa" name="capa" accept="image/png, image/jpeg">
                    <small id="editar_capa_atual" style="color:#666;"></small>
                </div>

                <div class="actions" style="margin-top: 18px;">
                    <button type="submit" class="btn primary">Salvar alterações</button>
                </div>
            </form>
        </div>
    </div>

    <script>
        async function abrirModalEditarLivro(livroId) {
            const modal = document.getElementById('modalEditarLivro');

            try {
                const response = await fetch('admin.php?acao=obter_livro&id=' + encodeURIComponent(livroId), {
                    cache: 'no-store'
                });

                const data = await response.json();

                if (!response.ok) {
                    throw new Error(data.mensagem || 'Não foi possível carregar o livro.');
                }

                document.getElementById('editar_livro_id').value = data.id;
                document.getElementById('editar_quantidade').value = data.quantidade;
                document.getElementById('editar_status').value = data.status || 'disponivel';

                const genero = document.getElementById('editar_genero');
                genero.value = data.generos || 'Romance';

                document.getElementById('editar_capa').value = '';
                document.getElementById('editar_capa_atual').textContent = data.capa
                    ? 'Capa atual: ' + data.capa
                    : 'Este livro ainda não possui capa.';

                modal.style.display = 'block';
            } catch (error) {
                console.error('Erro:', error);
                modal.style.display = 'none';
                alert(error.message || 'Não foi possível abrir a edição do livro.');
            }
        }

        function abrirModalAdicionarLivro() {
            // Limpar o formulário
            document.getElementById('formAdicionarLivro').reset();

            // Abrir o modal
            document.getElementById('modalAdicionarLivro').style.display = 'block';
        }

        async function validarQRCode() {
            const payload = document.getElementById('codigo_qr').value.trim();
            const caixa = document.getElementById('resultado_validacao');
            const dados = document.getElementById('dados_qr');

            if (!payload) {
                caixa.style.display = 'block';
                dados.textContent = 'Informe o conteúdo do QR Code.';
                return;
            }

            try {
                const form = new FormData();
                form.append('qr', payload);

                const resposta = await fetch('validar_qr.php', {
                    method: 'POST',
                    body: form
                });
                const resultado = await resposta.json();

                caixa.style.display = 'block';
                if (!resposta.ok || resultado.status !== 'ok') {
                    dados.textContent = resultado.mensagem || 'Não foi possível validar o QR Code.';
                    return;
                }

                const reserva = resultado.reserva;
                dados.innerHTML =
                    '<br>Reserva: ' + reserva.id +
                    '<br>Aluno: ' + reserva.nome_aluno +
                    '<br>Livro: ' + reserva.titulo_livro +
                    '<br>Data: ' + reserva.data +
                    '<br>Hora: ' + reserva.hora;
            } catch (error) {
                caixa.style.display = 'block';
                dados.textContent = 'Erro ao comunicar com o servidor.';
            }
        }

        document.querySelectorAll('.nav a').forEach(function (link) {
            link.addEventListener('click', function () {
                document.querySelectorAll('.nav a').forEach(function (item) {
                    item.classList.remove('active');
                });
                link.classList.add('active');
            });
        });

        function fecharModal(modalId) {
            document.getElementById(modalId).style.display = 'none';
        }

        // Enviar formulário de edição de livro
        document.getElementById('formEditarLivro').addEventListener('submit', function(e) {
            e.preventDefault();

            var formData = new FormData(this);

            fetch('admin.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    // Atualizar a linha da tabela correspondente
                    var linha = document.querySelector('tr[data-id="' + data.id + '"]');
                    if (linha) {
                        linha.querySelector('td:nth-child(3)').textContent = formData.get('genero');
                        linha.querySelector('td:nth-child(4)').textContent = formData.get('quantidade');

                        var status = formData.get('status');
                        var disponivel = status === 'disponivel' && Number(formData.get('quantidade')) > 0;
                        var badge = linha.querySelector('td:nth-child(5) .badge');
                        badge.textContent = disponivel ? 'Disponível' : 'Indisponível';
                        badge.className = 'badge ' + (disponivel ? 'ativo' : 'inativo');
                    }

                    alert('Livro atualizado com sucesso.');
                    fecharModal('modalEditarLivro');
                } else {
                    alert('Erro ao atualizar livro. Tente novamente.');
                }
            })
            .catch(error => {
                console.error('Erro:', error);
                alert('Erro ao atualizar livro. Tente novamente.');
            });
        });

        // Enviar formulário de adição de livro
        document.getElementById('formAdicionarLivro').addEventListener('submit', function(e) {
            e.preventDefault();

            var formData = new FormData(this);

            fetch('admin.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    // Adicionar a nova linha na tabela
                    var tabela = document.querySelector('#livros table tbody');
                    var novaLinha = tabela.insertRow();
                    novaLinha.setAttribute('data-id', data.id);
                    var quantidade = Number(formData.get('quantidade'));
                    var statusDisponivel = quantidade > 0;
                    novaLinha.innerHTML = `
                        <td>${escapeHtml(formData.get('titulo'))}</td>
                        <td>${escapeHtml(formData.get('autor'))}</td>
                        <td>${escapeHtml(formData.get('genero'))}</td>
                        <td>${quantidade}</td>
                        <td>
                            <span class="badge ${statusDisponivel ? 'ativo' : 'inativo'}">
                                ${statusDisponivel ? 'Disponível' : 'Indisponível'}
                            </span>
                        </td>
                        <td>
                            <div style="display:flex; gap:8px;">
                                <button type="button" class="icon-action" onclick="abrirModalEditarLivro(${data.id})" title="Editar livro" aria-label="Editar livro">✎</button>
                                <button type="button" class="icon-action delete" onclick="excluirLivro(${data.id})" title="Excluir livro" aria-label="Excluir livro">🗑</button>
                            </div>
                        </td>
                    `;

                    alert('Livro adicionado com sucesso.');
                    fecharModal('modalAdicionarLivro');
                } else {
                    alert('Erro ao adicionar livro. Tente novamente.');
                }
            })
            .catch(error => {
                console.error('Erro:', error);
                alert('Erro ao adicionar livro. Tente novamente.');
            });
        });

        function excluirLivro(livroId) {
            if (!confirm('Tem certeza que deseja excluir este livro?')) {
                return;
            }

            var formData = new FormData();
            formData.append('acao', 'excluir_livro');
            formData.append('id', livroId);

            fetch('admin.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    var linha = document.querySelector('tr[data-id="' + data.id + '"]');
                    if (linha) {
                        linha.remove();
                    }
                    alert('Livro excluído com sucesso.');
                } else {
                    alert(data.mensagem || 'Erro ao excluir o livro.');
                }
            })
            .catch(error => {
                console.error('Erro:', error);
                alert('Erro ao excluir o livro. Tente novamente.');
            });
        }

        function excluirReserva(reservaId) {
            if (!confirm('Deseja excluir esta reserva? O exemplar será devolvido ao estoque.')) {
                return;
            }

            var formData = new FormData();
            formData.append('acao', 'excluir_reserva');
            formData.append('id', reservaId);

            fetch('admin.php', {
                method: 'POST',
                body: formData
            })
            .then(function (response) {
                return response.json().then(function (data) {
                    if (!response.ok) {
                        throw new Error(data.mensagem || 'Erro ao excluir reserva');
                    }
                    return data;
                });
            })
            .then(function (data) {
                if (data.success) {
                    var botao = document.querySelector('[onclick="excluirReserva(' + data.id + ')" ]');
                    if (botao) {
                        botao.closest('tr').remove();
                    }

                    var linhaLivro = document.querySelector('#livros tr[data-id="' + data.livro_id + '"]');
                    if (linhaLivro) {
                        var quantidade = Number(data.quantidade);
                        var disponivel = data.status === 'disponivel' && quantidade > 0;

                        linhaLivro.querySelector('td:nth-child(4)').textContent = quantidade;

                        var badgeStatus = linhaLivro.querySelector('td:nth-child(5) .badge');
                        if (badgeStatus) {
                            badgeStatus.textContent = disponivel ? 'Disponível' : 'Indisponível';
                            badgeStatus.classList.toggle('ativo', disponivel);
                            badgeStatus.classList.toggle('inativo', !disponivel);
                        }
                    }

                    alert('Reserva excluída e exemplar devolvido ao estoque.');
                }
            })
            .catch(function (error) {
                alert(error.message);
            });
        }

        function escapeHtml(value) {
            return String(value)
                .replaceAll('&', '&amp;')
                .replaceAll('<', '&lt;')
                .replaceAll('>', '&gt;')
                .replaceAll('"', '&quot;')
                .replaceAll("'", '&#039;');
        }

        document.getElementById('abrirCameraQr').addEventListener('click', async function () {
            if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
                alert('Este navegador não permite acesso à câmera. Digite o código QR manualmente.');
                return;
            }

            try {
                await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } });
                alert('Câmera autorizada. A leitura automática do QR ainda precisa ser conectada ao leitor visual.');
            } catch (error) {
                console.error('Erro ao acessar câmera:', error);
                alert('Não foi possível acessar a câmera. Verifique as permissões do navegador.');
            }
        });
    </script>
</body>
</html>
