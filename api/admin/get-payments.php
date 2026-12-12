
<?php

require_once __DIR__ . '/require-admin.php';

try {

    // Récupérer les paiements et leurs commandes associées
    $stmt = $pdo->prepare("
        SELECT
            payments.id,
            payments.order_id,
            payments.payment_provider,
            payments.stripe_session_id,
            payments.stripe_payment_intent_id,
            payments.amount,
            payments.currency,
            payments.payment_status,
            payments.paid_at,
            payments.created_at,
            payments.updated_at,
            orders.order_number,
            customers.first_name,
            customers.last_name,
            customers.email
        FROM payments
        INNER JOIN orders
            ON orders.id = payments.order_id
        INNER JOIN customers
            ON customers.id = orders.customer_id
        ORDER BY payments.created_at DESC
    ");

    $stmt->execute();

    $payments = $stmt->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode([
        'success' => true,
        'message' => 'Liste des paiements récupérée.',
        'total' => count($payments),
        'payments' => $payments
    ]);

} catch (Throwable $e) {

    error_log('Récupération des paiements admin : ' . $e->getMessage());

    http_response_code(500);

    echo json_encode([
        'success' => false,
        'message' => 'Impossible de récupérer les paiements.'
    ]);
}
