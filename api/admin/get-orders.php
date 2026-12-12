
<?php

require_once __DIR__ . '/require-admin.php';

try {

    // Récupérer les commandes et les informations des clients
    $stmt = $pdo->prepare("
        SELECT
            orders.id,
            orders.order_number,
            orders.total_amount,
            orders.shipping_amount,
            orders.discount_amount,
            orders.currency,
            orders.order_status,
            orders.payment_status,
            orders.created_at,

            customers.first_name,
            customers.last_name,
            customers.email,
            customers.phone,
            customers.address,
            customers.city,
            customers.postal_code,
            customers.country

        FROM orders

        INNER JOIN customers
            ON customers.id = orders.customer_id

        ORDER BY orders.created_at DESC
    ");

    $stmt->execute();

    $orders = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Récupérer les produits de chaque commande
    $itemsStmt = $pdo->prepare("
        SELECT
            id,
            product_id,
            product_title,
            product_image,
            unit_price,
            quantity,
            subtotal
        FROM order_items
        WHERE order_id = :order_id
        ORDER BY id ASC
    ");

    foreach ($orders as &$order) {

        $itemsStmt->execute([
            ':order_id' => $order['id']
        ]);

        $order['items'] = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);
    }

    unset($order);

    echo json_encode([
        'success' => true,
        'message' => 'Liste des commandes récupérée.',
        'total' => count($orders),
        'orders' => $orders
    ]);

} catch (Throwable $e) {

    error_log('Récupération des commandes admin : ' . $e->getMessage());

    http_response_code(500);

    echo json_encode([
        'success' => false,
        'message' => 'Impossible de récupérer les commandes.'
    ]);
}
