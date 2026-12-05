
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

// Configuration identique à orders/create.php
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

if (!is_array($data)) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => 'Données JSON invalides.'
    ]);
    exit;
}

$requiredFields = [
    'firstName',
    'lastName',
    'email',
    'address',
    'city',
    'postalCode'
];

foreach ($requiredFields as $field) {
    if (
        !isset($data[$field]) ||
        !is_string($data[$field]) ||
        trim($data[$field]) === ''
    ) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'message' => "Le champ $field est obligatoire."
        ]);
        exit;
    }
}

$email = strtolower(trim($data['email']));

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => 'Adresse e-mail invalide.'
    ]);
    exit;
}

try {

    $customerId = null;
    $isLoggedIn = !empty($_SESSION['user_id']);

    // 1. Client connecté : retrouver son client grâce à sa session
    if ($isLoggedIn) {

        $userStmt = $pdo->prepare("
            SELECT customer_id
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

        $customerId = $user['customer_id'];

    } else {

        // 2. Client invité : rechercher son adresse e-mail
        $searchStmt = $pdo->prepare("
            SELECT id
            FROM customers
            WHERE email = :email
            LIMIT 1
        ");

        $searchStmt->execute([
            ':email' => $email
        ]);

        $existingCustomer = $searchStmt->fetch(PDO::FETCH_ASSOC);

        if ($existingCustomer) {
            $customerId = $existingCustomer['id'];
        }
    }

    // 3. Préparer les coordonnées
    $customerData = [
        ':first_name' => trim($data['firstName']),
        ':last_name' => trim($data['lastName']),
        ':phone' => trim($data['phone'] ?? '') ?: null,
        ':address' => trim($data['address']),
        ':city' => trim($data['city']),
        ':postal_code' => trim($data['postalCode']),
        ':country' => trim($data['country'] ?? 'France') ?: 'France',
        ':delivery_instructions' => trim($data['deliveryInstructions'] ?? '') ?: null
    ];

    if ($customerId !== null) {

        // 4. Client existant : mettre à jour sa fiche
        $updateStmt = $pdo->prepare("
            UPDATE customers
            SET
                first_name = :first_name,
                last_name = :last_name,
                phone = :phone,
                address = :address,
                city = :city,
                postal_code = :postal_code,
                country = :country,
                delivery_instructions = :delivery_instructions
            WHERE id = :id
        ");

        $customerData[':id'] = $customerId;

        $updateStmt->execute($customerData);

        $message = 'Les coordonnées du client ont été mises à jour.';

    } else {

        // 5. Nouveau client invité : créer sa fiche
        $insertStmt = $pdo->prepare("
            INSERT INTO customers (
                first_name,
                last_name,
                email,
                phone,
                address,
                city,
                postal_code,
                country,
                delivery_instructions
            ) VALUES (
                :first_name,
                :last_name,
                :email,
                :phone,
                :address,
                :city,
                :postal_code,
                :country,
                :delivery_instructions
            )
        ");

        $insertData = $customerData;
        $insertData[':email'] = $email;

        $insertStmt->execute($insertData);

        $customerId = $pdo->lastInsertId();

        $message = 'Nouveau client enregistré avec succès.';
    }

    http_response_code(200);

    echo json_encode([
        'success' => true,
        'message' => $message,
        'customerId' => (string) $customerId
    ]);

} catch (Throwable $e) {

    error_log('Enregistrement client : ' . $e->getMessage());

    http_response_code(500);

    echo json_encode([
        'success' => false,
        'message' => 'Erreur lors de l’enregistrement du client.'
    ]);
}
