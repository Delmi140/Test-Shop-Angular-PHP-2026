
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

// Configuration du cookie de session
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

$data = json_decode(file_get_contents('php://input'), true);

$email = strtolower(trim($data['email'] ?? ''));
$password = $data['password'] ?? '';

if ($email === '' || $password === '') {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => 'Veuillez renseigner votre e-mail et votre mot de passe.'
    ]);
    exit;
}

try {

    $stmt = $pdo->prepare("
        SELECT
            users.id,
            users.customer_id,
            users.email,
            users.password_hash,
            users.role,
            users.is_active,
            users.email_verified_at,
            customers.first_name,
            customers.last_name
        FROM users
        INNER JOIN customers
            ON customers.id = users.customer_id
        WHERE users.email = :email
        LIMIT 1
    ");

    $stmt->execute([
        ':email' => $email
    ]);

    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    // Vérifier l'adresse e-mail et le mot de passe
    if (
        !$user ||
        !password_verify($password, $user['password_hash'])
    ) {
        http_response_code(401);
        echo json_encode([
            'success' => false,
            'message' => 'Adresse e-mail ou mot de passe incorrect.'
        ]);
        exit;
    }

    // Vérifier si le compte est actif
    if ((int) $user['is_active'] !== 1) {
        http_response_code(403);
        echo json_encode([
            'success' => false,
            'message' => 'Ce compte est désactivé.'
        ]);
        exit;
    }

    // Vérifier si l'adresse e-mail a été confirmée
    if ($user['email_verified_at'] === null) {
        http_response_code(403);
        echo json_encode([
            'success' => false,
            'message' => 'Votre adresse e-mail n\'a pas encore été confirmée. Veuillez consulter votre boîte mail.'
        ]);
        exit;
    }

    // Renouveler l'identifiant de session
    session_regenerate_id(true);

    // Enregistrer l'utilisateur dans la session PHP
    $_SESSION['user_id'] = (int) $user['id'];
    $_SESSION['customer_id'] = (int) $user['customer_id'];
    $_SESSION['role'] = $user['role'];

    echo json_encode([
        'success' => true,
        'message' => 'Connexion réussie.',
        'user' => [
            'id' => $user['id'],
            'customerId' => $user['customer_id'],
            'firstName' => $user['first_name'],
            'lastName' => $user['last_name'],
            'email' => $user['email'],
            'role' => $user['role']
        ]
    ]);

} catch (Throwable $e) {

    error_log('Connexion : ' . $e->getMessage());

    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Une erreur est survenue lors de la connexion.'
    ]);
}
