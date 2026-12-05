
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

// Configuration de la session PHP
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

if (
    !is_array($data) ||
    !isset($data['totalAmount']) ||
    !is_numeric($data['totalAmount']) ||
    !is_finite((float) $data['totalAmount']) ||
    (float) $data['totalAmount'] < 0
) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => 'Données de commande invalides.'
    ]);
    exit;
}

try {

    $userId = null;
    $customerId = null;

    // Si le client est connecté, récupérer son compte
    if (!empty($_SESSION['user_id'])) {

        $userStmt = $pdo->prepare("
            SELECT id, customer_id
            FROM users
            WHERE id = :user_id
              AND is_active = 1
            LIMIT 1
        ");

        $userStmt->execute([
            ':user_id' => $_SESSION['user_id']
        ]);

        $user = $userStmt->fetch(PDO::FETCH_ASSOC);

        if (!$user) {
            http_response_code(401);
            echo json_encode([
                'success' => false,
                'message' => 'Votre session est invalide.'
            ]);
            exit;
        }

        $userId = $user['id'];
        $customerId = $user['customer_id'];

    } else {

        // Sinon, traiter la commande comme une commande invitée
        if (empty($data['customerId'])) {
            http_response_code(400);
            echo json_encode([
                'success' => false,
                'message' => 'Identifiant client manquant.'
            ]);
            exit;
        }

        $customerStmt = $pdo->prepare("
            SELECT id
            FROM customers
            WHERE id = :id
        ");

        $customerStmt->execute([
            ':id' => $data['customerId']
        ]);

        $customer = $customerStmt->fetch(PDO::FETCH_ASSOC);

        if (!$customer) {
            http_response_code(404);
            echo json_encode([
                'success' => false,
                'message' => 'Client introuvable.'
            ]);
            exit;
        }

        $customerId = $customer['id'];
    }

    // Générer un numéro de commande
    $orderNumber = 'MGS-' . date('YmdHis') . '-' .
        strtoupper(bin2hex(random_bytes(3)));

    // Créer la commande
    $sql = "
        INSERT INTO orders (
            order_number,
            customer_id,
            user_id,
            total_amount,
            currency,
            order_status,
            payment_status
        ) VALUES (
            :order_number,
            :customer_id,
            :user_id,
            :total_amount,
            'EUR',
            'pending',
            'pending'
        )
    ";

    $stmt = $pdo->prepare($sql);

    $stmt->execute([
        ':order_number' => $orderNumber,
        ':customer_id' => $customerId,
        ':user_id' => $userId,
        ':total_amount' => number_format(
            (float) $data['totalAmount'],
            2,
            '.',
            ''
        )
    ]);

    http_response_code(201);

    echo json_encode([
        'success' => true,
        'message' => 'Commande créée avec succès.',
        'orderId' => $pdo->lastInsertId(),
        'orderNumber' => $orderNumber
    ]);

} catch (Throwable $e) {

    error_log('Création commande : ' . $e->getMessage());

    http_response_code(500);

    echo json_encode([
        'success' => false,
        'message' => 'Erreur lors de la création de la commande.'
    ]);
}
