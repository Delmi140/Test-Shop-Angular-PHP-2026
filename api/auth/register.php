
<?php

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: http://localhost:4200');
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

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../config/mail.php';

$data = json_decode(file_get_contents('php://input'), true);

if (!is_array($data)) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => 'Données invalides.'
    ]);
    exit;
}

// Récupérer et nettoyer les informations
$firstName = trim($data['firstName'] ?? '');
$lastName = trim($data['lastName'] ?? '');
$email = strtolower(trim($data['email'] ?? ''));
$phone = trim($data['phone'] ?? '');
$password = $data['password'] ?? '';

// Vérifier les champs obligatoires
if (
    $firstName === '' ||
    $lastName === '' ||
    $email === '' ||
    $password === ''
) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => 'Tous les champs obligatoires doivent être remplis.'
    ]);
    exit;
}

// Vérifier l'adresse e-mail
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => 'Adresse e-mail invalide.'
    ]);
    exit;
}

// Vérifier le mot de passe
if (strlen($password) < 12) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => 'Le mot de passe doit contenir au moins 12 caractères.'
    ]);
    exit;
}

try {

    $pdo->beginTransaction();

    // Vérifier si cet e-mail possède déjà un compte
    $checkUser = $pdo->prepare("
        SELECT id FROM users WHERE email = :email
    ");

    $checkUser->execute([
        ':email' => $email
    ]);

    if ($checkUser->fetch()) {
        throw new RuntimeException(
            'Un compte existe déjà avec cette adresse e-mail.'
        );
    }

    // Chercher une fiche client existante
    $checkCustomer = $pdo->prepare("
        SELECT id FROM customers WHERE email = :email
    ");

    $checkCustomer->execute([
        ':email' => $email
    ]);

    $customer = $checkCustomer->fetch(PDO::FETCH_ASSOC);

    if ($customer) {

        $customerId = $customer['id'];

    } else {

        // Créer la fiche client
        $createCustomer = $pdo->prepare("
            INSERT INTO customers (
                first_name,
                last_name,
                email,
                phone,
                address,
                city,
                postal_code,
                country
            ) VALUES (
                :first_name,
                :last_name,
                :email,
                :phone,
                '',
                '',
                '',
                'France'
            )
        ");

        $createCustomer->execute([
            ':first_name' => $firstName,
            ':last_name' => $lastName,
            ':email' => $email,
            ':phone' => $phone !== '' ? $phone : null
        ]);

        $customerId = $pdo->lastInsertId();
    }

    // Hacher le mot de passe
    $passwordHash = password_hash(
        $password,
        PASSWORD_DEFAULT
    );

    // Générer un jeton de confirmation sécurisé
    $verificationToken = bin2hex(random_bytes(32));

    // Ne stocker que son empreinte dans la base de données
    $verificationTokenHash = hash(
        'sha256',
        $verificationToken
    );

    // Définir une expiration de 24 heures
    $verificationExpiresAt = date(
        'Y-m-d H:i:s',
        time() + (24 * 60 * 60)
    );

    // Créer le compte utilisateur non vérifié
    $createUser = $pdo->prepare("
        INSERT INTO users (
            customer_id,
            email,
            password_hash,
            email_verification_token_hash,
            email_verification_expires_at
        ) VALUES (
            :customer_id,
            :email,
            :password_hash,
            :token_hash,
            :expires_at
        )
    ");

    $createUser->execute([
        ':customer_id' => $customerId,
        ':email' => $email,
        ':password_hash' => $passwordHash,
        ':token_hash' => $verificationTokenHash,
        ':expires_at' => $verificationExpiresAt
    ]);

    $userId = $pdo->lastInsertId();

    // Construire le lien de confirmation
    $verificationUrl = 'http://localhost:4200/confirmation-email?token='
        . urlencode($verificationToken);

    // Préparer les informations pour l'e-mail
    $safeFirstName = htmlspecialchars(
        $firstName,
        ENT_QUOTES,
        'UTF-8'
    );

    $safeVerificationUrl = htmlspecialchars(
        $verificationUrl,
        ENT_QUOTES,
        'UTF-8'
    );

    // Préparer et envoyer l'e-mail
    $mail = createMailer();

    $mail->addAddress($email, $firstName . ' ' . $lastName);

    $mail->Subject = 'Confirmez votre adresse e-mail - My Good Shop';

    // HEREDOC : permet d'écrire le HTML sans problème d'apostrophes
    $mail->Body = <<<HTML
    <div style="font-family: Arial, sans-serif; max-width: 600px; margin: auto;">
        <h1>Bienvenue sur My Good Shop !</h1>

        <p>Bonjour {$safeFirstName},</p>

        <p>
            Merci pour votre inscription.
            Pour activer votre compte, veuillez confirmer votre adresse e-mail.
        </p>

        <p style="margin: 30px 0;">
            <a
                href="{$safeVerificationUrl}"
                style="
                    background-color: #222;
                    color: white;
                    padding: 14px 24px;
                    text-decoration: none;
                    border-radius: 4px;
                    display: inline-block;
                "
            >
                Confirmer mon adresse e-mail
            </a>
        </p>

        <p>
            Ce lien est valable pendant 24 heures et ne peut être utilisé qu'une seule fois.
        </p>

        <p>
            Si vous n'êtes pas à l'origine de cette inscription,
            vous pouvez ignorer cet e-mail.
        </p>

        <p>L'équipe My Good Shop</p>
    </div>
    HTML;

    $mail->AltBody =
        "Bonjour $firstName,\n\n"
        . "Merci pour votre inscription sur My Good Shop.\n"
        . "Pour confirmer votre adresse e-mail, ouvrez ce lien :\n"
        . $verificationUrl
        . "\n\nCe lien expire dans 24 heures.";

    $mail->send();

    // Valider la transaction après la création du compte et l'envoi du mail
    $pdo->commit();

    http_response_code(201);

    echo json_encode([
        'success' => true,
        'message' => 'Votre compte a été créé. Un e-mail de confirmation vous a été envoyé.',
        'userId' => $userId
    ]);

} catch (RuntimeException $e) {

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

    error_log('Inscription : ' . $e->getMessage());

    http_response_code(500);

    echo json_encode([
        'success' => false,
        'message' => 'Une erreur est survenue lors de la création du compte ou de l’envoi de l’e-mail.'
    ]);
}
