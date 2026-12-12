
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

// Vérifier que les champs reçus sont bien des chaînes de caractères
$fields = [
    'first_name',
    'last_name',
    'phone',
    'email',
    'order_number',
    'subject',
    'message'
];

foreach ($fields as $field) {
    if (isset($data[$field]) && !is_string($data[$field])) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'message' => 'Format des données invalide.'
        ]);
        exit;
    }
}

// Récupération et nettoyage des champs
$firstName = trim($data['first_name'] ?? '');
$lastName = trim($data['last_name'] ?? '');
$phone = trim($data['phone'] ?? '');
$email = trim($data['email'] ?? '');
$orderNumber = trim($data['order_number'] ?? '');
$subject = trim($data['subject'] ?? '');
$message = trim($data['message'] ?? '');

// Sujets autorisés
$allowedSubjects = [
    'Problème concernant une commande',
    'Suivi de livraison',
    'Retour ou remboursement',
    'Problème de paiement',
    'Question sur un produit',
    'Autre demande'
];

// Validation
if (
    $firstName === '' ||
    $lastName === '' ||
    $email === '' ||
    $subject === '' ||
    $message === '' ||
    mb_strlen($firstName) > 100 ||
    mb_strlen($lastName) > 100 ||
    mb_strlen($phone) > 30 ||
    mb_strlen($email) > 254 ||
    mb_strlen($orderNumber) > 50 ||
    mb_strlen($message) > 5000 ||
    !filter_var($email, FILTER_VALIDATE_EMAIL) ||
    !in_array($subject, $allowedSubjects, true)
) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => 'Veuillez vérifier les informations du formulaire.'
    ]);
    exit;
}

// Champs facultatifs
$phone = $phone !== '' ? $phone : null;
$orderNumber = $orderNumber !== '' ? $orderNumber : null;

try {

    // Enregistrer le message dans MySQL
    $sql = "
        INSERT INTO contact_messages (
            first_name,
            last_name,
            phone,
            email,
            order_number,
            subject,
            message
        ) VALUES (
            :first_name,
            :last_name,
            :phone,
            :email,
            :order_number,
            :subject,
            :message
        )
    ";

    $stmt = $pdo->prepare($sql);

    $stmt->execute([
        ':first_name' => $firstName,
        ':last_name' => $lastName,
        ':phone' => $phone,
        ':email' => $email,
        ':order_number' => $orderNumber,
        ':subject' => $subject,
        ':message' => $message
    ]);

    $contactId = $pdo->lastInsertId();

} catch (Throwable $e) {

    error_log('Enregistrement formulaire contact : ' . $e->getMessage());

    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Impossible d’enregistrer votre message.'
    ]);
    exit;
}

// Préparer les contenus HTML sécurisés
$safeFirstName = htmlspecialchars($firstName, ENT_QUOTES, 'UTF-8');
$safeLastName = htmlspecialchars($lastName, ENT_QUOTES, 'UTF-8');
$safeEmail = htmlspecialchars($email, ENT_QUOTES, 'UTF-8');
$safePhone = htmlspecialchars($phone ?? 'Non renseigné', ENT_QUOTES, 'UTF-8');
$safeOrderNumber = htmlspecialchars($orderNumber ?? 'Non renseigné', ENT_QUOTES, 'UTF-8');
$safeSubject = htmlspecialchars($subject, ENT_QUOTES, 'UTF-8');
$safeMessage = nl2br(htmlspecialchars($message, ENT_QUOTES, 'UTF-8'));

// Envoi des e-mails
try {

    // Notification à My Good Shop
    $adminMail = createMailer();

    $adminMail->addAddress('mygoodshop.store@gmail.com');
    $adminMail->addReplyTo($email, $firstName . ' ' . $lastName);

    $adminMail->Subject = 'Nouveau message de contact - My Good Shop';

    $adminMail->Body = "
        <h2>Nouveau message depuis le formulaire de contact</h2>

        <p><strong>Numéro du message :</strong> {$contactId}</p>
        <p><strong>Nom :</strong> {$safeFirstName} {$safeLastName}</p>
        <p><strong>E-mail :</strong> {$safeEmail}</p>
        <p><strong>Téléphone :</strong> {$safePhone}</p>
        <p><strong>Numéro de commande :</strong> {$safeOrderNumber}</p>
        <p><strong>Sujet :</strong> {$safeSubject}</p>

        <h3>Message :</h3>
        <p>{$safeMessage}</p>
    ";

    $adminMail->send();

    // Confirmation au client
    $customerMail = createMailer();

    $customerMail->addAddress($email, $firstName . ' ' . $lastName);
    $customerMail->Subject = 'Nous avons bien reçu votre message - My Good Shop';

    $customerMail->Body = "
        <h2>Bonjour {$safeFirstName},</h2>

        <p>Nous avons bien reçu votre message.</p>

        <p><strong>Sujet :</strong> {$safeSubject}</p>

        <p>Notre équipe va prendre connaissance de votre demande
        et reviendra vers vous dès que possible.</p>

        <p>Merci de votre confiance.</p>

        <p><strong>L'équipe My Good Shop</strong></p>
    ";

    $customerMail->send();

} catch (Throwable $e) {

    // Le message est déjà enregistré : éviter une nouvelle soumission
    error_log('Envoi e-mail formulaire contact : ' . $e->getMessage());
}

http_response_code(201);

echo json_encode([
    'success' => true,
    'message' => 'Votre message a bien été enregistré. Merci de nous avoir contactés.',
    'contactId' => $contactId
]);
