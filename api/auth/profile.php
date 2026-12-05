
<?php

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: http://localhost:4200');
header('Access-Control-Allow-Credentials: true');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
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

try {

    // Vérifier que le client est connecté
    if (empty($_SESSION['user_id'])) {
        http_response_code(401);
        echo json_encode([
            'success' => false,
            'message' => 'Vous devez être connecté.'
        ]);
        exit;
    }

    // Récupérer les informations du client connecté
    $stmt = $pdo->prepare("
        SELECT
            users.id,
            users.customer_id,
            users.email,
            customers.first_name,
            customers.last_name,
            customers.phone,
            customers.address,
            customers.city,
            customers.postal_code,
            customers.country
        FROM users
        INNER JOIN customers
            ON customers.id = users.customer_id
        WHERE users.id = :user_id
          AND users.is_active = 1
        LIMIT 1
    ");

    $stmt->execute([
        ':user_id' => $_SESSION['user_id']
    ]);

    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$user) {
        http_response_code(404);
        echo json_encode([
            'success' => false,
            'message' => 'Profil introuvable.'
        ]);
        exit;
    }

    echo json_encode([
        'success' => true,
        'message' => 'Profil récupéré avec succès.',
        'user' => [
            'id' => $user['id'],
            'customerId' => $user['customer_id'],
            'firstName' => $user['first_name'],
            'lastName' => $user['last_name'],
            'email' => $user['email'],
            'phone' => $user['phone'],
            'address' => $user['address'],
            'city' => $user['city'],
            'postalCode' => $user['postal_code'],
            'country' => $user['country']
        ]
    ]);

} catch (Throwable $e) {

    error_log('Profil client : ' . $e->getMessage());

    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Impossible de récupérer votre profil.'
    ]);
}
