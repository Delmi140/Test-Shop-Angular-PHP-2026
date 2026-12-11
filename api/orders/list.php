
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

    // Récupérer le compte et sa fiche client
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

    // Récupérer toutes les commandes de cette fiche client
    // Cela inclut les anciennes commandes passées en invité.
    $ordersStmt = $pdo->prepare("
        SELECT
            id,
            order_number,
            total_amount,
            currency,
            shipping_amount,
            discount_amount,
            (total_amount - shipping_amount + discount_amount) AS subtotal_amount,
            order_status,
            payment_status,
            created_at
        FROM orders
        WHERE customer_id = :customer_id
        ORDER BY created_at DESC
    ");

    $ordersStmt->execute([
        ':customer_id' => $user['customer_id']
    ]);

    $orders = $ordersStmt->fetchAll(PDO::FETCH_ASSOC);

    // Préparer la récupération des produits
    $itemsStmt = $pdo->prepare("
        SELECT
            product_id,
            product_title,
            product_image,
            unit_price,
            quantity,
            subtotal
        FROM order_items
        WHERE order_id = :order_id
    ");

    $result = [];

    foreach ($orders as $order) {

        $itemsStmt->execute([
            ':order_id' => $order['id']
        ]);

        $items = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

        $result[] = [
            'id' => $order['id'],
            'orderNumber' => $order['order_number'],
            'totalAmount' => $order['total_amount'],
            'subtotalAmount' => $order['subtotal_amount'],
            'discountAmount' => $order['discount_amount'],
            'shippingAmount' => $order['shipping_amount'],
            'currency' => $order['currency'],
            'orderStatus' => $order['order_status'],
            'paymentStatus' => $order['payment_status'],
            'createdAt' => $order['created_at'],
            'products' => array_map(function ($item) {
                return [
                    'productId' => $item['product_id'],
                    'title' => $item['product_title'],
                    'image' => $item['product_image'],
                    'unitPrice' => $item['unit_price'],
                    'quantity' => (int) $item['quantity'],
                    'subtotal' => $item['subtotal']
                ];
            }, $items)
        ];
    }

    echo json_encode([
        'success' => true,
        'message' => 'Historique des commandes récupéré avec succès.',
        'orders' => $result
    ]);

} catch (Throwable $e) {

    error_log('Historique des commandes : ' . $e->getMessage());

    http_response_code(500);

    echo json_encode([
        'success' => false,
        'message' => 'Impossible de récupérer vos commandes.'
    ]);
}
