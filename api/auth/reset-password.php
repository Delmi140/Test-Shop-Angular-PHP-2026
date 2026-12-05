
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

$token = trim($data['token'] ?? '');
$newPassword = $data['newPassword'] ?? '';
$confirmPassword = $data['confirmPassword'] ?? '';

// Vérifier le jeton
if (
    $token === '' ||
    !preg_match('/^[a-f0-9]{64}$/', $token)
) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => 'Le lien de réinitialisation est invalide.'
    ]);
    exit;
}

// Vérifier les mots de passe
if ($newPassword === '' || $confirmPassword === '') {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => 'Veuillez remplir les deux champs du mot de passe.'
    ]);
    exit;
}

if ($newPassword !== $confirmPassword) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => 'Les deux mots de passe ne correspondent pas.'
    ]);
    exit;
}

if (strlen($newPassword) < 12) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => 'Le mot de passe doit contenir au moins 12 caractères.'
    ]);
    exit;
}

try {

    // Calculer l'empreinte du jeton
    $tokenHash = hash('sha256', $token);

    // Rechercher le compte correspondant
    $query = $pdo->prepare("
        SELECT id, email
        FROM users
        WHERE password_reset_token_hash = :token_hash
        AND password_reset_expires_at > NOW()
        AND is_active = 1
        AND email_verified_at IS NOT NULL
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
            'message' => 'Ce lien de réinitialisation est invalide ou a expiré. Veuillez effectuer une nouvelle demande.'
        ]);
        exit;
    }

    // Hacher le nouveau mot de passe
    $passwordHash = password_hash(
        $newPassword,
        PASSWORD_DEFAULT
    );

    // Modifier le mot de passe et supprimer le jeton
    $update = $pdo->prepare("
        UPDATE users
        SET
            password_hash = :password_hash,
            password_reset_token_hash = NULL,
            password_reset_expires_at = NULL
        WHERE id = :user_id
        AND password_reset_token_hash = :token_hash
        AND password_reset_expires_at > NOW()
    ");

    $update->execute([
        ':password_hash' => $passwordHash,
        ':user_id' => $user['id'],
        ':token_hash' => $tokenHash
    ]);

    if ($update->rowCount() !== 1) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'message' => 'Ce lien de réinitialisation est invalide ou a expiré.'
        ]);
        exit;
    }

    // Envoyer un e-mail de confirmation
    $mail = createMailer();

    $mail->addAddress($user['email']);

    $mail->Subject = 'Votre mot de passe a été modifié - My Good Shop';

    $mail->Body = <<<HTML
    <div style="font-family: Arial, sans-serif; max-width: 600px; margin: auto;">
        <h1>Mot de passe modifié</h1>

        <p>Bonjour,</p>

        <p>
            Le mot de passe associé à votre compte My Good Shop
            vient d'être modifié avec succès.
        </p>

        <p>
            Si vous êtes à l'origine de cette modification,
            vous n'avez rien à faire.
        </p>

        <p>
            Si vous n'êtes pas à l'origine de cette modification,
            nous vous recommandons de sécuriser votre compte.
        </p>

        <p>L'équipe My Good Shop</p>
    </div>
    HTML;

    $mail->AltBody =
        "Le mot de passe associé à votre compte My Good Shop "
        . "vient d'être modifié avec succès.\n\n"
        . "Si vous n'êtes pas à l'origine de cette modification, "
        . "nous vous recommandons de sécuriser votre compte.";

    $mail->send();

    echo json_encode([
        'success' => true,
        'message' => 'Votre mot de passe a été modifié avec succès. Un e-mail de confirmation vous a été envoyé.'
    ]);

} catch (Throwable $e) {

    error_log('Réinitialisation du mot de passe : ' . $e->getMessage());

    http_response_code(500);

    echo json_encode([
        'success' => false,
        'message' => 'Une erreur est survenue lors de la réinitialisation du mot de passe.'
    ]);
}
