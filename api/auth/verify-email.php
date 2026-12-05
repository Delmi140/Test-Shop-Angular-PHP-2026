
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

// Récupérer le jeton envoyé dans l'URL
$token = trim($_GET['token'] ?? '');

if ($token === '' || !preg_match('/^[a-f0-9]{64}$/', $token)) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => 'Le lien de confirmation est invalide.'
    ]);
    exit;
}

try {

    // Calculer l'empreinte du jeton
    $tokenHash = hash('sha256', $token);

    // Rechercher le compte correspondant
    $query = $pdo->prepare("
        SELECT id, email_verified_at, email_verification_expires_at
        FROM users
        WHERE email_verification_token_hash = :token_hash
        LIMIT 1
    ");

    $query->execute([
        ':token_hash' => $tokenHash
    ]);

    $user = $query->fetch(PDO::FETCH_ASSOC);

    if (!$user) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'message' => 'Ce lien de confirmation est invalide ou a déjà été utilisé.'
        ]);
        exit;
    }

    // Vérifier si l'adresse est déjà confirmée
    if ($user['email_verified_at'] !== null) {
        http_response_code(200);
        echo json_encode([
            'success' => true,
            'message' => 'Cette adresse e-mail est déjà confirmée.'
        ]);
        exit;
    }

    // Vérifier l'expiration du jeton
    if (
        empty($user['email_verification_expires_at']) ||
        strtotime($user['email_verification_expires_at']) < time()
    ) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'message' => 'Ce lien de confirmation a expiré. Vous devrez demander un nouvel e-mail.'
        ]);
        exit;
    }

    // Confirmer l'adresse e-mail et supprimer le jeton
    $update = $pdo->prepare("
        UPDATE users
        SET
            email_verified_at = NOW(),
            email_verification_token_hash = NULL,
            email_verification_expires_at = NULL
        WHERE id = :user_id
    ");

    $update->execute([
        ':user_id' => $user['id']
    ]);

    echo json_encode([
        'success' => true,
        'message' => 'Votre adresse e-mail a été confirmée avec succès ! Vous pouvez maintenant vous connecter.'
    ]);

} catch (Throwable $e) {

    error_log('Confirmation e-mail : ' . $e->getMessage());

    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Une erreur est survenue lors de la confirmation de votre adresse e-mail.'
    ]);
}
