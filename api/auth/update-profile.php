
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

// Vérifier la session
if (empty($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode([
        'success' => false,
        'message' => 'Vous devez être connecté.'
    ]);
    exit;
}

// Récupérer les données
$data = json_decode(file_get_contents('php://input'), true);

if (!is_array($data)) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => 'Données invalides.'
    ]);
    exit;
}

// Nettoyer les données
$firstName = trim($data['firstName'] ?? '');
$lastName = trim($data['lastName'] ?? '');
$email = strtolower(trim($data['email'] ?? ''));
$phone = trim($data['phone'] ?? '');
$address = trim($data['address'] ?? '');
$city = trim($data['city'] ?? '');
$postalCode = trim($data['postalCode'] ?? '');
$country = trim($data['country'] ?? 'France');

// Vérifier les champs obligatoires
if (
    $firstName === '' ||
    $lastName === '' ||
    $email === '' ||
    !filter_var($email, FILTER_VALIDATE_EMAIL)
) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => 'Veuillez renseigner un prénom, un nom et une adresse e-mail valide.'
    ]);
    exit;
}

try {

    $pdo->beginTransaction();

    // Récupérer le client associé à la session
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
        throw new RuntimeException('Compte introuvable ou désactivé.');
    }

    // Vérifier que l'adresse e-mail n'appartient pas à un autre compte
    $emailStmt = $pdo->prepare("
        SELECT id
        FROM users
        WHERE email = :email
          AND id <> :user_id
        LIMIT 1
    ");

    $emailStmt->execute([
        ':email' => $email,
        ':user_id' => $user['id']
    ]);

    if ($emailStmt->fetch()) {
        throw new DomainException(
            'Cette adresse e-mail est déjà utilisée par un autre compte.'
        );
    }

    // Mettre à jour la fiche client
    $customerStmt = $pdo->prepare("
        UPDATE customers
        SET
            first_name = :first_name,
            last_name = :last_name,
            email = :email,
            phone = :phone,
            address = :address,
            city = :city,
            postal_code = :postal_code,
            country = :country
        WHERE id = :customer_id
    ");

    $customerStmt->execute([
        ':first_name' => $firstName,
        ':last_name' => $lastName,
        ':email' => $email,
        ':phone' => $phone !== '' ? $phone : null,
        ':address' => $address,
        ':city' => $city,
        ':postal_code' => $postalCode,
        ':country' => $country,
        ':customer_id' => $user['customer_id']
    ]);

    // Mettre à jour l'adresse e-mail du compte
    $updateUser = $pdo->prepare("
        UPDATE users
        SET email = :email
        WHERE id = :user_id
    ");

    $updateUser->execute([
        ':email' => $email,
        ':user_id' => $user['id']
    ]);

    $pdo->commit();

    echo json_encode([
        'success' => true,
        'message' => 'Vos informations ont été mises à jour.',
    ]);

} catch (DomainException $e) {

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    http_response_code(409);
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage()
    ]);

} catch (Throwable $e) {

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log('Modification du profil : ' . $e->getMessage());

    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Une erreur est survenue lors de la modification du profil.'
    ]);
}
