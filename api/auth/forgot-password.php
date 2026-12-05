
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

$email = strtolower(trim($data['email'] ?? ''));

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => 'Veuillez saisir une adresse e-mail valide.'
    ]);
    exit;
}

try {

    // Rechercher le compte correspondant à cette adresse
    $query = $pdo->prepare("
        SELECT id, email
        FROM users
        WHERE email = :email
        AND is_active = 1
        AND email_verified_at IS NOT NULL
        LIMIT 1
    ");

    $query->execute([
        ':email' => $email
    ]);

    $user = $query->fetch(PDO::FETCH_ASSOC);

    // Ne pas révéler si l'adresse possède un compte
    if ($user) {

        // Générer un jeton sécurisé
        $token = bin2hex(random_bytes(32));

        // Calculer son empreinte
        $tokenHash = hash('sha256', $token);

        // Expiration dans 30 minutes
        $expiresAt = date(
            'Y-m-d H:i:s',
            time() + (30 * 60)
        );

        // Enregistrer le jeton dans la base de données
        $update = $pdo->prepare("
            UPDATE users
            SET
                password_reset_token_hash = :token_hash,
                password_reset_expires_at = :expires_at
            WHERE id = :user_id
        ");

        $update->execute([
            ':token_hash' => $tokenHash,
            ':expires_at' => $expiresAt,
            ':user_id' => $user['id']
        ]);

        // Construire le lien Angular
        $resetUrl = 'http://localhost:4200/reinitialiser-mot-de-passe?token='
            . urlencode($token);

        // Préparer le mail
        $mail = createMailer();

        $mail->addAddress($user['email']);

        $mail->Subject = 'Réinitialisation de votre mot de passe - My Good Shop';

        $safeResetUrl = htmlspecialchars(
            $resetUrl,
            ENT_QUOTES,
            'UTF-8'
        );

        $mail->Body = <<<HTML
        <div style="font-family: Arial, sans-serif; max-width: 600px; margin: auto;">
            <h1>Réinitialisation de votre mot de passe</h1>

            <p>Bonjour,</p>

            <p>
                Vous avez demandé à réinitialiser votre mot de passe
                sur My Good Shop.
            </p>

            <p style="margin: 30px 0;">
                <a
                    href="{$safeResetUrl}"
                    style="
                        background-color: #222;
                        color: white;
                        padding: 14px 24px;
                        text-decoration: none;
                        border-radius: 4px;
                        display: inline-block;
                    "
                >
                    Réinitialiser mon mot de passe
                </a>
            </p>

            <p>
                Ce lien est valable pendant 30 minutes
                et ne peut être utilisé qu'une seule fois.
            </p>

            <p>
                Si vous n'avez pas demandé cette réinitialisation,
                vous pouvez ignorer cet e-mail.
            </p>

            <p>L'équipe My Good Shop</p>
        </div>
        HTML;

        $mail->AltBody =
            "Vous avez demandé à réinitialiser votre mot de passe My Good Shop.\n\n"
            . "Ouvrez ce lien pour choisir un nouveau mot de passe :\n"
            . $resetUrl
            . "\n\nCe lien expire dans 30 minutes.";

        // Envoyer l'e-mail
        $mail->send();
    }

    // Même réponse si l'adresse n'existe pas
    echo json_encode([
        'success' => true,
        'message' => 'Si un compte correspondant existe, un e-mail de réinitialisation lui a été envoyé.'
    ]);

} catch (Throwable $e) {

    error_log('Mot de passe oublié : ' . $e->getMessage());

    http_response_code(500);

    echo json_encode([
        'success' => false,
        'message' => 'Une erreur est survenue lors de la demande de réinitialisation.'
    ]);
}
