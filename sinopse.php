<?php
require_once 'session_boot.php';
include 'miconn.php';

// Verifica login
if (!isset($_SESSION['usuario_id']) || $_SESSION['tipo'] != 'aluno') {
    header("Location: index.php");
    exit;
}

$tabAtual = $_POST['tab'] ?? $_GET['tab'] ?? 'home';

// Pega o id enviado pelo botão ou pela URL
$livro = null;
$livroId = $_POST['id'] ?? $_GET['id'] ?? null;
if ($livroId !== null) {
    $id = (int) $livroId;
    $stmt = $db->prepare("SELECT id, titulo, autor, capa, sinopse, quantidade, status, generos FROM livros WHERE id = :id");
    $stmt->bindParam(':id', $id, PDO::PARAM_INT);
    $stmt->execute();
    $livro = $stmt->fetch(PDO::FETCH_ASSOC);
}

$generoLivro = 'Romance';
if (!empty($livro['generos'])) {
    $generoLivro = trim((string) $livro['generos']);
}
?>

<!DOCTYPE html>
<html lang="pt-br">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo $livro ? $livro['titulo'] : 'Sinopse'; ?></title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css">
    <link rel="stylesheet" href="css/aluno.css">
</head>
<body class="sinopse-page">
    <div class="sinopse-shell">
        <?php if ($livro): ?>
            <div class="sinopse-card">
                <a href="aluno.php?tab=<?php echo urlencode($tabAtual); ?>" class="sinopse-voltar" aria-label="Voltar para a página anterior">←</a>

                <div class="sinopse-header">
                    <h1><?php echo htmlspecialchars($livro['titulo']); ?></h1>
                </div>

                <div class="sinopse-content">
                    <div class="sinopse-cover-wrap">
                        <img src="imagens/<?php echo htmlspecialchars($livro['capa']); ?>" alt="Capa do livro <?php echo htmlspecialchars($livro['titulo']); ?>">
                    </div>

                    <div class="sinopse-body">
                        <div class="sinopse-meta">
                            <span class="sinopse-autor"><?php echo htmlspecialchars($livro['autor']); ?></span>
                            <span class="sinopse-genre-tag"><?php echo htmlspecialchars($generoLivro); ?></span>
                        </div>

                        <p><?php echo nl2br(htmlspecialchars($livro['sinopse'])); ?></p>

                        <div class="sinopse-actions">
                            <button type="button" class="btn btn-primary" onclick="abrirCalendario(<?php echo (int) $livro['id']; ?>)">Verificar disponibilidade</button>
                        </div>
                    </div>
                </div>
            </div>
        <?php else: ?>
            <div class="empty-state">Livro não encontrado.</div>
        <?php endif; ?>
    </div>

    <div id="calendarioModal" class="modal">
      <div class="modal-content">
        <span class="close" onclick="fecharCalendario()">&times;</span>
        <h3>Selecione a data e o horário</h3>

        <div id="disponibilidadeMensagem" class="disponibilidade-mensagem" aria-live="polite"></div>
        <div id="disponibilidadeEstoque" class="disponibilidade-estoque" aria-live="polite"></div>

        <input type="date" id="data" name="data" required>

        <select id="hora" name="hora" required>
          <?php
          $inicio = strtotime("09:20");
          $fim = strtotime("16:30");
          for ($hora = $inicio; $hora <= $fim; $hora += 20*60) {
              echo "<option value='".date("H:i",$hora)."'>".date("H:i",$hora)."</option>";
          }
          ?>
        </select>

       <button type="button" class="btn btn-primary" onclick="abrirModalConfirmacao()">Confirmar</button>
      </div>
    </div>

    <div id="modalConfirmacao" class="confirmation-overlay">
        <div class="confirmation-box">
            <h3>Deseja confirmar a reserva?</h3>
            <div class="confirmation-actions">
                <button class="confirm-yes" onclick="confirmarReserva()">Sim</button>
                <button class="confirm-no" onclick="fecharModalConfirmacao()">Não</button>
            </div>
        </div>
    </div>

    <div id="modalSucesso" class="success-overlay">
        <div class="success-box">
            <h3>Reserva concluída!</h3>
            <div class="success-icon">✔</div>
            <p>Seu processo foi finalizado com sucesso.</p>
            <div class="success-actions">
                <button class="confirm-yes" onclick="fecharModalSucesso()">OK</button>
            </div>
        </div>
    </div>

    <div id="alertaModal" class="alert-modal-overlay">
        <div class="alert-modal-box">
            <div class="alert-modal-icon">!</div>
            <h3 id="alertaModalTitulo">Atenção</h3>
            <p id="alertaModalMensagem">Mensagem.</p>
            <div class="alert-modal-actions">
                <button class="confirm-yes" onclick="fecharAlertaModal()">OK</button>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/flatpickr"></script>
    <script>
        window.livroSelecionado = <?php echo (int) ($livro['id'] ?? 0); ?>;
        const quantidadeDisponivel = Number(<?php echo (int) ($livro['quantidade'] ?? 0); ?>);
        const statusDisponivel = <?php echo json_encode(($livro['status'] ?? 'disponivel') === 'disponivel'); ?>;

        let dataPicker = null;

        function inicializarCalendarioSinopse() {
            const inputData = document.getElementById('data');
            if (!inputData) return null;

            if (dataPicker) return dataPicker;

            dataPicker = flatpickr(inputData, {
                dateFormat: 'Y-m-d',
                minDate: 'today',
                disable: [
                    function(date) {
                        return (date.getDay() === 0 || date.getDay() === 6);
                    }
                ],
                locale: 'pt'
            });

            return dataPicker;
        }

        function atualizarStatusDisponibilidade() {
            const mensagem = document.getElementById('disponibilidadeMensagem');
            const estoque = document.getElementById('disponibilidadeEstoque');
            const inputData = document.getElementById('data');
            const inputHora = document.getElementById('hora');
            const confirmarBtn = document.querySelector('#calendarioModal button');

            if (!statusDisponivel || quantidadeDisponivel <= 0) {
                mensagem.textContent = 'Que pena! Este exemplar acabou. Tente outro livro ou volte mais tarde.';
                mensagem.style.display = 'block';
                mensagem.style.color = '#b00020';
                estoque.textContent = 'Quantidade disponível: 0';
                estoque.style.display = 'block';
                estoque.style.color = '#b00020';
                if (inputData) inputData.disabled = true;
                if (inputHora) inputHora.disabled = true;
                if (confirmarBtn) confirmarBtn.disabled = true;
                return;
            }

            mensagem.style.display = 'none';
            estoque.textContent = 'Disponíveis: ' + quantidadeDisponivel + ' exemplar(es)';
            estoque.style.display = 'block';
            estoque.style.color = '#1e7e34';
            if (inputData) inputData.disabled = false;
            if (inputHora) inputHora.disabled = false;
            if (confirmarBtn) confirmarBtn.disabled = false;
        }

        window.onload = function () {
            inicializarCalendarioSinopse();
            atualizarStatusDisponibilidade();
        };

        function mostrarAlertaModal(titulo, mensagem) {
            const tituloEl = document.getElementById('alertaModalTitulo');
            const mensagemEl = document.getElementById('alertaModalMensagem');
            const modal = document.getElementById('alertaModal');

            if (tituloEl) tituloEl.textContent = titulo || 'Atenção';
            if (mensagemEl) mensagemEl.textContent = mensagem || 'Ocorreu um problema.';
            if (modal) modal.style.display = 'flex';
        }

        function fecharAlertaModal() {
            const modal = document.getElementById('alertaModal');
            if (modal) modal.style.display = 'none';
        }

        function abrirCalendario(livroId) {
            window.livroSelecionado = livroId;
            document.getElementById('calendarioModal').style.display = 'block';

            const picker = inicializarCalendarioSinopse();
            setTimeout(() => {
                if (picker && typeof picker.open === 'function') {
                    picker.open();
                }
            }, 60);
            atualizarStatusDisponibilidade();
        }

        function fecharCalendario() {
            document.getElementById('calendarioModal').style.display = 'none';
        }

        function abrirModalConfirmacao() {
            const data = document.getElementById('data').value;
            const hora = document.getElementById('hora').value;

            if (!statusDisponivel || quantidadeDisponivel <= 0) {
                atualizarStatusDisponibilidade();
                return;
            }

            if (!data) {
                mostrarAlertaModal('Data obrigatória', 'Por favor, selecione uma data antes de confirmar!');
                return;
            }

            if (!hora) {
                mostrarAlertaModal('Horário obrigatório', 'Por favor, selecione um horário antes de confirmar!');
                return;
            }

            document.getElementById('modalConfirmacao').style.display = 'block';
        }

        function fecharModalConfirmacao() {
            document.getElementById('modalConfirmacao').style.display = 'none';
        }

        function confirmarReserva() {
            const data = document.getElementById('data').value;
            const hora = document.getElementById('hora').value;
            const livroId = window.livroSelecionado;

            fetch('confirmar.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: 'livro_id=' + livroId + '&data=' + data + '&hora=' + hora
            })
            .then(response => response.text())
            .then(result => {
                fecharCalendario();
                fecharModalConfirmacao();

                if (result.trim() === 'OK') {
                    document.getElementById('modalSucesso').style.display = 'block';
                } else {
                    mostrarAlertaModal('Reserva não concluída', 'Erro ao salvar reserva: ' + result);
                }
            })
            .catch(() => {
                mostrarAlertaModal('Erro de conexão', 'Erro de conexão!');
            });
        }

        function fecharModalSucesso() {
            document.getElementById('modalSucesso').style.display = 'none';
        }
    </script>
</body>
</html>
