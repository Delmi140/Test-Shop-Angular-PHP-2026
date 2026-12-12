
<?php

// Réponse JSON
header('Content-Type: application/json; charset=utf-8');

// Autoriser uniquement notre application Angular
header('Access-Control-Allow-Origin: http://localhost:4200');
header('Access-Control-Allow-Credentials: true');
header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

// Gestion des requêtes OPTIONS
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// Paramètres de session
session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'domain' => 'localhost',
    'secure' => false,
    'httponly' => true,
    'samesite' => 'Lax'
]);

session_start();

// Connexion à la base de données
require_once __DIR__ . '/../../config/database.php';

try {

    // Vérifier qu'un utilisateur est connecté
    if (empty($_SESSION['user_id'])) {
        http_response_code(401);

        echo json_encode([
            'success' => false,
            'message' => 'Authentification requise.'
        ]);

        exit;
    }

    // Vérifier le rôle et le statut directement dans MySQL
    $stmt = $pdo->prepare("
        SELECT
            id,
            role,
            is_active
        FROM users
        WHERE id = :user_id
        LIMIT 1
    ");

    $stmt->execute([
        ':user_id' => $_SESSION['user_id']
    ]);

    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    // Vérifier que le compte existe et est actif
    if (!$user || (int) $user['is_active'] !== 1) {

        $_SESSION = [];
        session_destroy();

        http_response_code(401);

        echo json_encode([
            'success' => false,
            'message' => 'Session invalide ou compte désactivé.'
        ]);

        exit;
    }

    // Vérifier les droits administrateur
    if ($user['role'] !== 'admin') {

        http_response_code(403);

        echo json_encode([
            'success' => false,
            'message' => 'Accès interdit. Droits administrateur requis.'
        ]);

        exit;
    }

    // Actualiser le rôle dans la session
    $_SESSION['role'] = $user['role'];

    // L'utilisateur est autorisé
    return true;

} catch (Throwable $e) {

    error_log('Vérification administrateur : ' . $e->getMessage());

    http_response_code(500);

    echo json_encode([
        'success' => false,
        'message' => 'Erreur lors de la vérification des droits administrateur.'
    ]);

    exit;
}
