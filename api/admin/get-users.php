
<?php

require_once __DIR__ . '/require-admin.php';

try {

    $stmt = $pdo->prepare("
        SELECT
            users.id,
            users.email,
            users.role,
            users.is_active,
            users.email_verified_at,
            users.created_at,
            customers.first_name,
            customers.last_name,
            customers.phone
        FROM users
        INNER JOIN customers
            ON customers.id = users.customer_id
        ORDER BY users.created_at DESC
    ");

    $stmt->execute();

    $users = $stmt->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode([
        'success' => true,
        'message' => 'Liste des utilisateurs récupérée.',
        'total' => count($users),
        'users' => $users
    ]);

} catch (Throwable $e) {

    error_log('Récupération des utilisateurs admin : ' . $e->getMessage());

    http_response_code(500);

    echo json_encode([
        'success' => false,
        'message' => 'Impossible de récupérer les utilisateurs.'
    ]);
}
