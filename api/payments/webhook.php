
<?php

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../config/stripe.php';
require_once __DIR__ . '/../../config/mail.php';

$payload = file_get_contents('php://input');
$sigHeader = $_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '';

try {

    // 1. Vérifier la signature envoyée par Stripe
    $event = \Stripe\Webhook::constructEvent(
        $payload,
        $sigHeader,
        $stripeWebhookSecret
    );

    // 2. Vérifier que le paiement est terminé
    if (
        $event->type === 'checkout.session.completed' ||
        $event->type === 'checkout.session.async_payment_succeeded'
    ) {

        $session = $event->data->object;

        if ($session->payment_status !== 'paid') {
            http_response_code(200);
            echo json_encode(['received' => true]);
            exit;
        }

        $orderId = $session->metadata->order_id ?? null;

        if (!$orderId) {
            throw new RuntimeException(
                'Identifiant de commande manquant.'
            );
        }

        $pdo->beginTransaction();

        // 3. Récupérer et verrouiller la commande
        $stmt = $pdo->prepare("
            SELECT
                id,
                order_number,
                total_amount,
                shipping_amount,
                discount_amount,
                currency,
                created_at,
                confirmation_email_sent_at
            FROM orders
            WHERE id = :id
            FOR UPDATE
        ");

        $stmt->execute([':id' => $orderId]);

        $order = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$order) {
            throw new RuntimeException('Commande introuvable.');
        }

        // 4. Vérifier le montant et la devise
        $expectedAmount = (int) round(
            (float) $order['total_amount'] * 100
        );

        if (
            (int) $session->amount_total !== $expectedAmount ||
            strtolower($session->currency) !==
            strtolower($order['currency'])
        ) {
            throw new RuntimeException(
                'Le montant ou la devise ne correspond pas à la commande.'
            );
        }

        // 5. Confirmer la commande
        $updateOrder = $pdo->prepare("
            UPDATE orders
            SET payment_status = 'paid',
                order_status = 'confirmed'
            WHERE id = :id
        ");

        $updateOrder->execute([':id' => $orderId]);

        // 6. Confirmer le paiement
        $paymentIntentId = is_string($session->payment_intent)
            ? $session->payment_intent
            : null;

        $updatePayment = $pdo->prepare("
            UPDATE payments
            SET payment_status = 'paid',
                stripe_payment_intent_id = :payment_intent,
                paid_at = NOW()
            WHERE order_id = :order_id
              AND stripe_session_id = :session_id
        ");

        $updatePayment->execute([
            ':payment_intent' => $paymentIntentId,
            ':order_id' => $orderId,
            ':session_id' => $session->id
        ]);

        if ($updatePayment->rowCount() === 0) {

            $checkPayment = $pdo->prepare("
                SELECT id
                FROM payments
                WHERE order_id = :order_id
                  AND stripe_session_id = :session_id
            ");

            $checkPayment->execute([
                ':order_id' => $orderId,
                ':session_id' => $session->id
            ]);

            if (!$checkPayment->fetch()) {
                throw new RuntimeException(
                    'Enregistrement du paiement introuvable.'
                );
            }
        }

        // 7. Envoyer l'e-mail uniquement s'il n'a pas déjà été envoyé
        if ($order['confirmation_email_sent_at'] === null) {

            // Récupérer les coordonnées du client
            $customerStmt = $pdo->prepare("
                SELECT
                    c.first_name,
                    c.last_name,
                    c.email,
                    c.address,
                    c.city,
                    c.postal_code,
                    c.country
                FROM orders o
                INNER JOIN customers c
                    ON c.id = o.customer_id
                WHERE o.id = :order_id
            ");

            $customerStmt->execute([
                ':order_id' => $orderId
            ]);

            $customer = $customerStmt->fetch(PDO::FETCH_ASSOC);

            if (!$customer || !filter_var(
                $customer['email'],
                FILTER_VALIDATE_EMAIL
            )) {
                throw new RuntimeException(
                    'Adresse e-mail du client introuvable ou invalide.'
                );
            }

            // Récupérer les articles de la commande
            $itemsStmt = $pdo->prepare("
                SELECT
                    product_title,
                    product_image,
                    quantity,
                    unit_price,
                    subtotal
                FROM order_items
                WHERE order_id = :order_id
            ");

            $itemsStmt->execute([
                ':order_id' => $orderId
            ]);

            $items = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

            if (empty($items)) {
                throw new RuntimeException(
                    'Aucun article trouvé pour cette commande.'
                );
            }

            // Préparer les fonctions de formatage
            $escape = function ($value): string {
                return htmlspecialchars(
                    (string) $value,
                    ENT_QUOTES,
                    'UTF-8'
                );
            };

            $formatPrice = function ($amount) use ($order): string {
                return number_format(
                    (float) $amount,
                    2,
                    ',',
                    ' '
                ) . ' ' . strtoupper($order['currency']);
            };

            // Construire le tableau des articles
            $itemsHtml = '';
            $itemsText = '';

            foreach ($items as $item) {

                $title = $escape($item['product_title']);
                $quantity = (int) $item['quantity'];
                $unitPrice = $formatPrice($item['unit_price']);
                $subtotal = $formatPrice($item['subtotal']);

                // Préparer la photo du produit
                $imageHtml = '';

                if (!empty($item['product_image'])) {

                    $imageUrl = filter_var(
                        $item['product_image'],
                        FILTER_VALIDATE_URL
                    );

                    // Autoriser uniquement les URL HTTP ou HTTPS
                    if (
                        $imageUrl &&
                        in_array(
                            strtolower(parse_url($imageUrl, PHP_URL_SCHEME)),
                            ['http', 'https'],
                            true
                        )
                    ) {
                        $imageUrl = $escape($imageUrl);

                        $imageHtml = "
                            <img
                                src='{$imageUrl}'
                                alt='{$title}'
                                width='65'
                                style='display:block;width:65px;height:auto;border:0;border-radius:4px;'
                            >
                        ";
                    }
                }

                $itemsHtml .= "
                    <tr>

                        <td style='padding:12px 8px;border-bottom:1px solid #eeeeee;text-align:center;'>
                            {$imageHtml}
                        </td>
                        <td style='padding:12px 8px;border-bottom:1px solid #eeeeee;'>
                            {$title}
                        </td>
                        <td style='padding:12px 8px;text-align:center;border-bottom:1px solid #eeeeee;'>
                            {$quantity}
                        </td>
                        <td style='padding:12px 8px;text-align:right;border-bottom:1px solid #eeeeee;'>
                            {$unitPrice}
                        </td>
                        <td style='padding:12px 8px;text-align:right;border-bottom:1px solid #eeeeee;'>
                            {$subtotal}
                        </td>
                    </tr>
                ";

                $itemsText .=
                    $item['product_title'] .
                    ' - Quantité : ' . $quantity .
                    ' - Prix unitaire : ' . $unitPrice .
                    ' - Sous-total : ' . $subtotal . "\n";
            }

            // Préparer les informations du client
            $fullName = $escape(
                $customer['first_name'] . ' ' . $customer['last_name']
            );

            $email = $escape($customer['email']);

            $address = $escape($customer['address']);
            $postalCode = $escape($customer['postal_code']);
            $city = $escape($customer['city']);
            $country = $escape($customer['country']);

            $orderNumber = $escape($order['order_number']);

            $orderDate = date(
                'd/m/Y à H:i',
                strtotime($order['created_at'])
            );

            // Calculer le sous-total des produits
            $productsSubtotal = 0;

            foreach ($items as $item) {
                $productsSubtotal += (float) $item['subtotal'];
            }

            // Récupérer la réduction et les frais de livraison
            $discountHtml = '';
            $discountText = '';

            if ((float) $order['discount_amount'] > 0) {
                $discount = $formatPrice($order['discount_amount']);

                $discountHtml = "
                    <p style='margin:5px 0;font-size:14px;color:#238636;'>
                        Réduction fidélité (5 %) : -{$discount}
                    </p>
                ";

                $discountText =
                    "Réduction fidélité (5 %) : -" . $discount . "\n";
            }

            $shipping = $formatPrice($order['shipping_amount']);

            // Calculer le sous-total et le total payé
            $productsSubtotalFormatted = $formatPrice($productsSubtotal);
            $total = $formatPrice($order['total_amount']);

            // 8. Créer l'e-mail
            $mail = createMailer();

            $mail->addAddress(
                $customer['email'],
                $customer['first_name'] . ' ' . $customer['last_name']
            );

            $mail->Subject =
                'Votre commande ' . $order['order_number'] .
                ' est confirmée - My Good Shop';

            $mail->Body = "
                <div style='margin:0;padding:30px 10px;background-color:#f5f5f5;font-family:Arial,sans-serif;color:#222222;'>
                    <div style='max-width:650px;margin:0 auto;background-color:#ffffff;border-radius:8px;overflow:hidden;'>

                        <div style='background-color:#222222;padding:30px;text-align:center;'>
                            <h1 style='margin:0;color:#ffffff;font-size:26px;letter-spacing:1px;'>
                                MY GOOD SHOP
                            </h1>
                        </div>

                        <div style='padding:35px 30px;'>

                            <h2 style='margin-top:0;color:#222222;'>
                                Merci pour votre commande !
                            </h2>

                            <p style='font-size:15px;line-height:1.6;'>
                                Bonjour {$fullName},
                            </p>

                            <p style='font-size:15px;line-height:1.6;'>
                                Nous avons le plaisir de vous confirmer que votre commande a bien été enregistrée et que votre paiement a été effectué avec succès.
                            </p>

                            <div style='background-color:#f5f5f5;padding:20px;margin:25px 0;border-radius:5px;'>
                                <p style='margin:5px 0;'>
                                    <strong>Commande :</strong> {$orderNumber}
                                </p>
                                <p style='margin:5px 0;'>
                                    <strong>Date :</strong> {$orderDate}
                                </p>
                                <p style='margin:5px 0;color:#238636;'>
                                    <strong>Statut : PAYÉE ET CONFIRMÉE</strong>
                                </p>
                            </div>

                            <h3 style='margin-top:30px;'>
                                Récapitulatif de votre commande
                            </h3>

                            <table style='width:100%;border-collapse:collapse;font-size:13px;'>
                                <thead>
                                    <tr style='background-color:#f5f5f5;'>
                                        <th style='padding:12px 8px;text-align:center;'>Photo</th>
                                        <th style='padding:12px 8px;text-align:left;'>Article</th>
                                        <th style='padding:12px 8px;text-align:center;'>Qté</th>
                                        <th style='padding:12px 8px;text-align:right;'>Prix unitaire</th>
                                        <th style='padding:12px 8px;text-align:right;'>Sous-total</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {$itemsHtml}
                                </tbody>
                            </table>

                            <div style='margin-top:25px;padding:20px;background-color:#f5f5f5;text-align:right;border-radius:5px;'>

                                <p style='margin:5px 0;font-size:14px;'>
                                    Sous-total des produits : {$productsSubtotalFormatted}
                                </p>

                                {$discountHtml}

                                <p style='margin:5px 0;font-size:14px;'>
                                    Livraison Colissimo à domicile : {$shipping}
                                </p>

                                <hr style='border:none;border-top:1px solid #dddddd;margin:15px 0;'>

                                <p style='margin:0;font-size:18px;'>
                                    <strong>Total payé : {$total}</strong>
                                </p>

                            </div>

                            <h3 style='margin-top:30px;'>
                                Adresse de livraison
                            </h3>

                            <p style='font-size:14px;line-height:1.7;'>
                                {$fullName}<br>
                                {$address}<br>
                                {$postalCode} {$city}<br>
                                {$country}
                            </p>

                            <h3 style='margin-top:30px;'>
                                Informations de paiement
                            </h3>

                            <p style='font-size:14px;line-height:1.7;'>
                                Moyen de paiement : Paiement sécurisé via Stripe<br>
                                Statut : Paiement effectué
                            </p>

                            <p style='font-size:14px;line-height:1.7;margin-top:30px;'>
                                Merci de votre confiance et à bientôt sur My Good Shop !
                            </p>

                        </div>

                        <div style='background-color:#222222;padding:22px;text-align:center;color:#ffffff;'>
                            <p style='margin:5px 0;font-size:14px;'>
                                <strong>My Good Shop</strong>
                            </p>
                            <p style='margin:5px 0;font-size:12px;color:#dddddd;'>
                                Une question concernant votre commande ?
                            </p>
                            <p style='margin:5px 0;font-size:12px;'>
                                <a href='mailto:mygoodshop.store@gmail.com' style='color:#f0c040;text-decoration:none;'>
                                    mygoodshop.store@gmail.com
                                </a>
                            </p>
                        </div>

                    </div>
                </div>
            ";

            // Version texte pour les logiciels de messagerie
            $mail->AltBody =
                "MY GOOD SHOP\n\n" .
                "Bonjour " . $customer['first_name'] . ",\n\n" .
                "Votre commande est confirmée et votre paiement a été effectué.\n\n" .
                "Commande : " . $order['order_number'] . "\n" .
                "Date : " . $orderDate . "\n\n" .
                "ARTICLES :\n" .
                $itemsText . "\n" .
                "Sous-total des produits : " . $productsSubtotalFormatted . "\n" .
                $discountText .
                "Livraison Colissimo à domicile : " . $shipping . "\n" .
                "Total payé : " . $total . "\n\n" .
                "Adresse de livraison :\n" .
                $customer['address'] . "\n" .
                $customer['postal_code'] . ' ' .
                $customer['city'] . "\n" .
                $customer['country'] . "\n\n" .
                "Paiement sécurisé via Stripe.\n\n" .
                "Merci de votre confiance !\n" .
                "My Good Shop\n" .
                "mygoodshop.store@gmail.com";

            // Envoyer l'e-mail
            $mail->send();

            // Enregistrer la date d'envoi
            $emailUpdate = $pdo->prepare("
                UPDATE orders
                SET confirmation_email_sent_at = NOW()
                WHERE id = :id
                  AND confirmation_email_sent_at IS NULL
            ");

            $emailUpdate->execute([
                ':id' => $orderId
            ]);
        }

        // 9. Valider la transaction
        $pdo->commit();
    }

    http_response_code(200);
    echo json_encode(['received' => true]);

} catch (\Stripe\Exception\SignatureVerificationException $e) {

    http_response_code(400);

    echo json_encode([
        'error' => 'Signature Stripe invalide.'
    ]);

} catch (Throwable $e) {

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log('Webhook Stripe : ' . $e->getMessage());

    http_response_code(500);

    echo json_encode([
        'error' => 'Erreur lors du traitement du webhook.'
    ]);
}
