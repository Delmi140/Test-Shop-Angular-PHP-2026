
<?php

require_once __DIR__ . '/config/mail.php';

$mail = null;

try {
    $mail = createMailer();

    $mail->addAddress('mygoodshop.store@gmail.com', 'My Good Shop');

    $mail->Subject = 'Test de configuration Mailpit';
    $mail->Body = '
        <h1>Bonjour !</h1>
        <p>Si tu reçois cet e-mail dans Mailpit, la configuration SMTP fonctionne correctement.</p>
    ';
    $mail->AltBody = 'Bonjour ! La configuration SMTP de Mailpit fonctionne correctement.';

    $mail->send();

    echo 'E-mail envoyé avec succès vers Gmail !';

} catch (Exception $e) {
    http_response_code(500);

    $error = $mail instanceof PHPMailer\PHPMailer\PHPMailer
        ? $mail->ErrorInfo
        : $e->getMessage();

    echo 'Erreur lors de l’envoi : ' . htmlspecialchars($error);
}
