<?php
/* 
 * API de Blog - Raven Studio
 * Versão: 2.0
 * Autor: Seu Nome
 * Data: [Data atual]
 */

// ==============================================
// CONFIGURAÇÕES INICIAIS
// ==============================================

// Nível de relatório de erros
ini_set('display_errors', 0);
ini_set('log_errors', 1);
ini_set('error_log', __DIR__ . '/api_errors.log');
error_reporting(E_ALL);

// Limpar buffer de saída
while (ob_get_level()) ob_end_clean();

// ==============================================
// CONFIGURAÇÕES DE CORS E SESSÃO
// ==============================================

// Domínios permitidos
$allowedOrigins = [
    'http://127.0.0.1:5500',
    'http://127.0.0.1:5501',
    'http://localhost'
];

// Configurar cabeçalhos CORS
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if (in_array($origin, $allowedOrigins)) {
    header("Access-Control-Allow-Origin: $origin");
    header("Access-Control-Allow-Credentials: true");
}

header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Content-Type: application/json; charset=UTF-8");
header("X-Content-Type-Options: nosniff");

// Configuração de sessão segura
session_set_cookie_params([
    'lifetime' => 86400, // 1 dia
    'path' => '/',
    'domain' => $_SERVER['HTTP_HOST'],
    'secure' => false,
    'httponly' => true,
    'samesite' => 'Lax'
]);

session_start();

// ==============================================
// FUNÇÕES AUXILIARES
// ==============================================

/**
 * Envia uma resposta JSON padronizada
 */
function sendResponse($success, $message = '', $data = [], $code = 200) {
    // Garantir que não haja saída anterior
    if (ob_get_length()) ob_clean();
    
    http_response_code($code);
    exit(json_encode([
        'success' => $success,
        'message' => $message,
        'data' => $data
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

/**
 * Obtém o usuário atual da sessão
 */
function getCurrentUser($conn) {
    if (!isset($_SESSION['user_id'])) {
        error_log("Nenhum user_id na sessão. Sessão: " . json_encode($_SESSION));
        return null;
    }

    try {
        $stmt = $conn->prepare("SELECT id, first_name, last_name, email, avatar, isAdmin FROM users WHERE id = ?");
        $stmt->execute([$_SESSION['user_id']]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$user) {
            error_log("Usuário não encontrado no banco. ID: " . $_SESSION['user_id']);
            return null;
        }
        
        return $user;
    } catch (PDOException $e) {
        error_log("Erro ao buscar usuário: " . $e->getMessage());
        return null;
    }
}

/**
 * Sanitiza dados de entrada
 */
function sanitizeInput($data) {
    if (is_array($data)) {
        return array_map('sanitizeInput', $data);
    }
    return htmlspecialchars(strip_tags(trim($data)), ENT_QUOTES, 'UTF-8');
}

// ==============================================
// CONEXÃO COM O BANCO DE DADOS
// ==============================================

require_once 'conexao.php';

// Verificar se a conexão foi estabelecida
if (!$conn) {
    sendResponse(false, 'Erro na conexão com o banco de dados', [], 500);
}

// ==============================================
// PROCESSAMENTO DA REQUISIÇÃO
// ==============================================

// Responder imediatamente para requisições OPTIONS
if ($_SERVER['REQUEST_METHOD'] == 'OPTIONS') {
    sendResponse(true, '', [], 200);
}

try {
    // Obter dados da requisição
    $input = [];
    if ($_SERVER['REQUEST_METHOD'] == 'POST' || $_SERVER['REQUEST_METHOD'] == 'PUT') {
        $input = json_decode(file_get_contents('php://input'), true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            sendResponse(false, 'Dados JSON inválidos', [], 400);
        }
    }

    // Obter ação
    $action = $_GET['action'] ?? $input['action'] ?? null;
    if (!$action) {
        sendResponse(false, 'Parâmetro "action" não especificado', [], 400);
    }

    // Obter usuário atual
    $user = getCurrentUser($conn);
    error_log("Ação solicitada: $action - Usuário: " . ($user ? $user['email'] : 'Nenhum'));

    // Processar ações
    switch ($action) {
        // ======================================
        // GERENCIAMENTO DE POSTS
        // ======================================
        
        case 'get_posts':
            if ($_SERVER['REQUEST_METHOD'] != 'GET') {
                sendResponse(false, 'Método não permitido', [], 405);
            }

            $userId = $user ? $user['id'] : 0;
            
            try {
                $stmt = $conn->prepare("SELECT 
                    p.*, 
                    u.first_name, 
                    u.last_name, 
                    u.avatar, 
                    COUNT(l.id) AS likes_count,
                    (SELECT COUNT(*) FROM comments c WHERE c.post_id = p.id) AS comments_count,
                    EXISTS(SELECT 1 FROM likes l WHERE l.post_id = p.id AND l.user_id = ?) AS liked
                    FROM posts p 
                    JOIN users u ON p.user_id = u.id
                    LEFT JOIN likes l ON p.id = l.post_id
                    GROUP BY p.id
                    ORDER BY p.created_at DESC");
                
                $stmt->execute([$userId]);
                $posts = $stmt->fetchAll(PDO::FETCH_ASSOC);

                sendResponse(true, 'Posts recuperados com sucesso', ['posts' => $posts]);
            } catch (PDOException $e) {
                error_log("Erro ao buscar posts: " . $e->getMessage());
                sendResponse(false, 'Erro ao carregar posts', [], 500);
            }
            break;

        case 'create_post':
            if ($_SERVER['REQUEST_METHOD'] != 'POST') {
                sendResponse(false, 'Método não permitido', [], 405);
            }

            if (!$user || !$user['isAdmin']) {
                error_log("Tentativa de criar post sem privilégios. Usuário: " . ($user ? $user['email'] : 'N/A'));
                sendResponse(false, 'Acesso negado: somente administradores podem criar posts', [], 403);
            }

            $content = sanitizeInput($input['content'] ?? '');
            $image = $input['image'] ?? null;

            if (empty($content) && empty($image)) {
                sendResponse(false, 'O post precisa conter texto ou imagem', [], 400);
            }

            try {
                $conn->beginTransaction();
                
                // Inserir post
                $stmt = $conn->prepare("INSERT INTO posts (user_id, content, image) VALUES (?, ?, ?)");
                $stmt->execute([$user['id'], $content, $image]);
                $postId = $conn->lastInsertId();
                
                // Obter o post completo
                $stmt = $conn->prepare("SELECT p.*, u.first_name, u.last_name, u.avatar 
                                      FROM posts p JOIN users u ON p.user_id = u.id 
                                      WHERE p.id = ?");
                $stmt->execute([$postId]);
                $post = $stmt->fetch(PDO::FETCH_ASSOC);
                
                $conn->commit();
                
                sendResponse(true, 'Post criado com sucesso', ['post' => $post], 201);
            } catch (PDOException $e) {
                $conn->rollBack();
                error_log("Erro ao criar post: " . $e->getMessage());
                sendResponse(false, 'Erro ao criar post', [], 500);
            }
            break;

        // ======================================
        // COMENTÁRIOS
        // ======================================
        
        case 'add_comment':
            if ($_SERVER['REQUEST_METHOD'] != 'POST') {
                sendResponse(false, 'Método não permitido', [], 405);
            }

            if (!$user) {
                sendResponse(false, 'Faça login para comentar', [], 401);
            }

            $postId = filter_var($input['post_id'] ?? 0, FILTER_VALIDATE_INT);
            $content = sanitizeInput($input['content'] ?? '');

            if (empty($content)) {
                sendResponse(false, 'Digite um comentário antes de enviar', [], 400);
            }

            try {
                $conn->beginTransaction();
                
                // Verificar se o post existe
                $stmt = $conn->prepare("SELECT id FROM posts WHERE id = ?");
                $stmt->execute([$postId]);
                
                if ($stmt->rowCount() === 0) {
                    sendResponse(false, 'Post não encontrado', [], 404);
                }

                // Inserir comentário
                $stmt = $conn->prepare("INSERT INTO comments (post_id, user_id, content) VALUES (?, ?, ?)");
                $stmt->execute([$postId, $user['id'], $content]);
                $commentId = $conn->lastInsertId();
                
                // Obter o comentário completo
                $stmt = $conn->prepare("SELECT c.*, u.first_name, u.last_name, u.avatar 
                                      FROM comments c JOIN users u ON c.user_id = u.id 
                                      WHERE c.id = ?");
                $stmt->execute([$commentId]);
                $comment = $stmt->fetch(PDO::FETCH_ASSOC);
                
                $conn->commit();
                
                sendResponse(true, 'Comentário adicionado', ['comment' => $comment], 201);
            } catch (PDOException $e) {
                $conn->rollBack();
                error_log("Erro ao adicionar comentário: " . $e->getMessage());
                sendResponse(false, 'Erro ao adicionar comentário', [], 500);
            }
            break;

        case 'get_comments':
            if ($_SERVER['REQUEST_METHOD'] != 'GET') {
                sendResponse(false, 'Método não permitido', [], 405);
            }

            $postId = filter_var($_GET['post_id'] ?? 0, FILTER_VALIDATE_INT);
            
            try {
                $stmt = $conn->prepare("SELECT c.*, u.first_name, u.last_name, u.avatar 
                                      FROM comments c JOIN users u ON c.user_id = u.id 
                                      WHERE c.post_id = ? 
                                      ORDER BY c.created_at DESC");
                $stmt->execute([$postId]);
                $comments = $stmt->fetchAll(PDO::FETCH_ASSOC);

                sendResponse(true, 'Comentários recuperados', ['comments' => $comments]);
            } catch (PDOException $e) {
                error_log("Erro ao buscar comentários: " . $e->getMessage());
                sendResponse(false, 'Erro ao carregar comentários', [], 500);
            }
            break;

        // ======================================
        // CURTIDAS
        // ======================================
        
        case 'toggle_like':
            if ($_SERVER['REQUEST_METHOD'] != 'POST') {
                sendResponse(false, 'Método não permitido', [], 405);
            }

            if (!$user) {
                sendResponse(false, 'Faça login para curtir posts', [], 401);
            }

            $postId = filter_var($input['post_id'] ?? 0, FILTER_VALIDATE_INT);

            try {
                $conn->beginTransaction();
                
                // Verificar se o post existe
                $stmt = $conn->prepare("SELECT id FROM posts WHERE id = ?");
                $stmt->execute([$postId]);
                
                if ($stmt->rowCount() === 0) {
                    sendResponse(false, 'Post não encontrado', [], 404);
                }

                // Verificar se já curtiu
                $stmt = $conn->prepare("SELECT id FROM likes WHERE post_id = ? AND user_id = ?");
                $stmt->execute([$postId, $user['id']]);
                
                if ($stmt->rowCount() > 0) {
                    // Remover like
                    $stmt = $conn->prepare("DELETE FROM likes WHERE post_id = ? AND user_id = ?");
                    $stmt->execute([$postId, $user['id']]);
                    $liked = false;
                } else {
                    // Adicionar like
                    $stmt = $conn->prepare("INSERT INTO likes (post_id, user_id) VALUES (?, ?)");
                    $stmt->execute([$postId, $user['id']]);
                    $liked = true;
                }

                // Obter contagem atualizada
                $stmt = $conn->prepare("SELECT COUNT(*) AS likes_count FROM likes WHERE post_id = ?");
                $stmt->execute([$postId]);
                $likesCount = $stmt->fetch(PDO::FETCH_ASSOC)['likes_count'];
                
                $conn->commit();

                sendResponse(true, $liked ? 'Post curtido' : 'Curtida removida', [
                    'liked' => $liked,
                    'likes_count' => (int)$likesCount
                ]);
            } catch (PDOException $e) {
                $conn->rollBack();
                error_log("Erro ao alternar like: " . $e->getMessage());
                sendResponse(false, 'Erro ao processar curtida', [], 500);
            }
            break;

        default:
            sendResponse(false, 'Ação inválida', [], 400);
    }
} catch (PDOException $e) {
    error_log("Erro no banco de dados: " . $e->getMessage());
    sendResponse(false, 'Erro no servidor', [], 500);
} catch (Exception $e) {
    error_log("Erro geral: " . $e->getMessage());
    sendResponse(false, $e->getMessage(), [], 400);
}