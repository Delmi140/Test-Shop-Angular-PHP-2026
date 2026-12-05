
<?php

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: http://localhost:4200');
header('Access-Control-Allow-Credentials: true');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode([
        'success' => false,
        'message' => 'Méthode non autorisée.'
    ]);
    exit;
}

session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'domain' => 'localhost',
    'secure' => false,
    'httponly' => true,
    'samesite' => 'Lax'
]);

session_start();

require_once __DIR__ . '/../../config/database.php';

// Vérifier la session
if (empty($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode([
        'success' => false,
        'message' => 'Vous devez être connecté.'
    ]);
    exit;
}

// Récupérer les données
$data = json_decode(file_get_contents('php://input'), true);

if (!is_array($data)) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => 'Données invalides.'
    ]);
    exit;
}

$currentPassword = $data['currentPassword'] ?? '';
$newPassword = $data['newPassword'] ?? '';
$confirmPassword = $data['confirmPassword'] ?? '';

// Vérifier les champs
if (
    $currentPassword === '' ||
    $newPassword === '' ||
    $confirmPassword === ''
) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => 'Tous les champs sont obligatoires.'
    ]);
    exit;
}

// Vérifier la longueur du nouveau mot de passe
if (strlen($newPassword) < 12) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => 'Le nouveau mot de passe doit contenir au moins 12 caractères.'
    ]);
    exit;
}

// Vérifier la confirmation
if ($newPassword !== $confirmPassword) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => 'Les deux nouveaux mots de passe ne correspondent pas.'
    ]);
    exit;
}

try {

    // Récupérer le mot de passe actuel
    $stmt = $pdo->prepare("
        SELECT id, password_hash
        FROM users
        WHERE id = :user_id
          AND is_active = 1
        LIMIT 1
    ");

    $stmt->execute([
        ':user_id' => $_SESSION['user_id']
    ]);

    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$user) {
        http_response_code(401);
        echo json_encode([
            'success' => false,
            'message' => 'Compte introuvable.'
        ]);
        exit;
    }

    // Vérifier l'ancien mot de passe
    if (!password_verify($currentPassword, $user['password_hash'])) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'message' => 'Votre mot de passe actuel est incorrect.'
        ]);
        exit;
    }

    // Empêcher de réutiliser le même mot de passe
    if (password_verify($newPassword, $user['password_hash'])) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'message' => 'Le nouveau mot de passe doit être différent de l’ancien.'
        ]);
        exit;
    }

    // Hacher le nouveau mot de passe
    $newPasswordHash = password_hash(
        $newPassword,
        PASSWORD_DEFAULT
    );

    // Mettre à jour le mot de passe
    $update = $pdo->prepare("
        UPDATE users
        SET password_hash = :password_hash
        WHERE id = :user_id
    ");

    $update->execute([
        ':password_hash' => $newPasswordHash,
        ':user_id' => $user['id']
    ]);

    echo json_encode([
        'success' => true,
        'message' => 'Votre mot de passe a été modifié avec succès.'
    ]);

} catch (Throwable $e) {

    error_log('Changement mot de passe : ' . $e->getMessage());

    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Une erreur est survenue lors du changement de mot de passe.'
    ]);
}
