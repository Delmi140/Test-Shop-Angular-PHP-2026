
<?php

require_once __DIR__ . '/require-admin.php';

try {

    // Récupérer tous les messages de contact
    $stmt = $pdo->prepare("
        SELECT
            id,
            first_name,
            last_name,
            phone,
            email,
            order_number,
            subject,
            message,
            status,
            created_at,
            updated_at
        FROM contact_messages
        ORDER BY created_at DESC
    ");

    $stmt->execute();

    $messages = $stmt->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode([
        'success' => true,
        'message' => 'Liste des messages récupérée.',
        'total' => count($messages),
        'messages' => $messages
    ]);

} catch (Throwable $e) {

    error_log('Récupération des messages admin : ' . $e->getMessage());

    http_response_code(500);

    echo json_encode([
        'success' => false,
        'message' => 'Impossible de récupérer les messages.'
    ]);
}
