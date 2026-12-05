<?php

use PHPMailer\PHPMailer\PHPMailer;

require_once __DIR__ . '/../vendor/autoload.php';

$secrets = require __DIR__ . '/mail-secrets.php';

function createMailer(): PHPMailer
{
    global $secrets;

    $mail = new PHPMailer(true);

    // Configuration SMTP Gmail
    $mail->isSMTP();
    $mail->Host = 'smtp.gmail.com';
    $mail->SMTPAuth = true;
    $mail->Username = 'mygoodshop.store@gmail.com';
    $mail->Password = $secrets['gmail_app_password'];
    $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
    $mail->Port = 587;

    // Expéditeur
    $mail->CharSet = 'UTF-8';
    $mail->setFrom(
        'mygoodshop.store@gmail.com',
        'My Good Shop'
    );

    // Format du message
    $mail->isHTML(true);

    return $mail;
}