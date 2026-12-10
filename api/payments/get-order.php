
<?php

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: http://localhost:4200');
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

require_once __DIR__ . '/../../config/database.php';

try {

    // Récupérer l'identifiant de session Stripe
    $sessionId = $_GET['session_id'] ?? '';

    if (
        !is_string($sessionId) ||
        !preg_match('/^cs_(test|live)_[a-zA-Z0-9]+$/', $sessionId)
    ) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'message' => 'Identifiant de session invalide.'
        ]);
        exit;
    }

    // Retrouver la commande, son paiement et ses montants
    $stmt = $pdo->prepare("
        SELECT
            o.id,
            o.order_number,
            o.order_status,
            o.payment_status,
            o.currency,
            o.shipping_amount,
            o.discount_amount,
            COALESCE(
                (
                    SELECT SUM(oi.subtotal)
                    FROM order_items oi
                    WHERE oi.order_id = o.id
                ),
                0
            ) AS subtotal_amount,
            p.amount,
            p.payment_status AS transaction_status
        FROM orders o
        INNER JOIN payments p ON p.order_id = o.id
        WHERE p.stripe_session_id = :session_id
        LIMIT 1
    ");

    $stmt->execute([
        ':session_id' => $sessionId
    ]);

    $order = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$order) {
        http_response_code(404);
        echo json_encode([
            'success' => false,
            'message' => 'Commande introuvable.'
        ]);
        exit;
    }

    // Récupérer les produits de la commande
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

    $itemsStmt->execute([
        ':order_id' => $order['id']
    ]);

    $items = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

    // Préparer les informations des produits
    $products = [];

    foreach ($items as $item) {
        $products[] = [
            'productId' => $item['product_id'],
            'title' => $item['product_title'],
            'image' => $item['product_image'],
            'unitPrice' => $item['unit_price'],
            'quantity' => (int) $item['quantity'],
            'subtotal' => $item['subtotal']
        ];
    }

    // Retourner les informations de la commande
    echo json_encode([
        'success' => true,
        'orderNumber' => $order['order_number'],
        'orderStatus' => $order['order_status'],
        'paymentStatus' => $order['payment_status'],
        'transactionStatus' => $order['transaction_status'],

        'subtotalAmount' => $order['subtotal_amount'],
        'discountAmount' => $order['discount_amount'],
        'shippingAmount' => $order['shipping_amount'],

        'amountPaid' => $order['amount'],
        'currency' => $order['currency'],
        'products' => $products
    ]);

} catch (Throwable $e) {

    error_log('Récupération commande : ' . $e->getMessage());

    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Impossible de récupérer la commande.'
    ]);
}
