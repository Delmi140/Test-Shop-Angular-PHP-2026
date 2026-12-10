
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
require_once __DIR__ . '/../../config/stripe.php';

$data = json_decode(file_get_contents('php://input'), true);

if (!is_array($data) || empty($data['orderId'])) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => 'Identifiant de commande manquant.'
    ]);
    exit;
}

try {

    // Récupérer la commande
    $stmt = $pdo->prepare("
        SELECT
            id,
            order_number,
            total_amount,
            shipping_amount,
            discount_amount,
            currency,
            order_status,
            payment_status
        FROM orders
        WHERE id = :id
    ");

    $stmt->execute([
        ':id' => $data['orderId']
    ]);

    $order = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$order) {
        throw new RuntimeException('Commande introuvable.');
    }

    if (
        $order['order_status'] !== 'pending' ||
        $order['payment_status'] !== 'pending'
    ) {
        throw new RuntimeException(
            'Cette commande ne peut pas être payée.'
        );
    }

    // Récupérer les produits enregistrés
    $itemsStmt = $pdo->prepare("
        SELECT product_title, unit_price, quantity
        FROM order_items
        WHERE order_id = :order_id
    ");

    $itemsStmt->execute([
        ':order_id' => $order['id']
    ]);

    $items = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

    if (empty($items)) {
        throw new RuntimeException(
            'Cette commande ne contient aucun produit.'
        );
    }

    
    // Construire les produits pour Stripe
    $lineItems = [];

    $productSubtotalCents = 0;
    $preparedItems = [];

    // Calculer le sous-total réel des produits en centimes
    foreach ($items as $item) {

        $priceCents = (int) round(
            (float) $item['unit_price'] * 100
        );

        $quantity = (int) $item['quantity'];

        if ($priceCents < 0 || $quantity < 1) {
            throw new RuntimeException(
                'Un produit contient un montant ou une quantité invalide.'
            );
        }

        $subtotalCents = $priceCents * $quantity;

        $productSubtotalCents += $subtotalCents;

        $preparedItems[] = [
            'title' => $item['product_title'],
            'quantity' => $quantity,
            'subtotalCents' => $subtotalCents
        ];
    }

    // Récupérer la réduction enregistrée en base de données
    $discountCents = (int) round(
        (float) $order['discount_amount'] * 100
    );

    // Vérifier que la réduction est cohérente
    if (
        $discountCents < 0 ||
        $discountCents > $productSubtotalCents
    ) {
        throw new RuntimeException(
            'Le montant de la réduction est invalide.'
        );
    }

    // Répartir la réduction entre les produits
    $allocatedDiscountCents = 0;

    foreach ($preparedItems as $index => $item) {

        if ($productSubtotalCents > 0) {

            $numerator =
                $discountCents * $item['subtotalCents'];

            $itemDiscountCents = intdiv(
                $numerator,
                $productSubtotalCents
            );

            $remainder = $numerator % $productSubtotalCents;

        } else {

            $itemDiscountCents = 0;
            $remainder = 0;
        }

        $preparedItems[$index]['discountCents'] =
            $itemDiscountCents;

        $preparedItems[$index]['remainder'] = $remainder;

        $allocatedDiscountCents += $itemDiscountCents;
    }

    // Distribuer les éventuels centimes restants
    $remainingCents = $discountCents - $allocatedDiscountCents;

    if ($remainingCents > 0) {

        $sortedIndexes = array_keys($preparedItems);

        usort(
            $sortedIndexes,
            function ($a, $b) use ($preparedItems) {
                return $preparedItems[$b]['remainder']
                    <=> $preparedItems[$a]['remainder'];
            }
        );

        for ($i = 0; $i < $remainingCents; $i++) {

            $index = $sortedIndexes[$i];

            $preparedItems[$index]['discountCents']++;
        }
    }

    // Créer les lignes de produits avec leur prix remisé
    foreach ($preparedItems as $item) {

        $discountedSubtotalCents =
            $item['subtotalCents'] - $item['discountCents'];

        if ($discountedSubtotalCents <= 0) {
            continue;
        }

        // Stripe reçoit une ligne à quantité 1
        // Le nombre d'articles est indiqué dans le nom
        $productName = $item['title'];

        if ($item['quantity'] > 1) {
            $productName .= ' (quantité : ' . $item['quantity'] . ')';
        }

        $lineItems[] = [
            'price_data' => [
                'currency' => strtolower($order['currency']),
                'product_data' => [
                    'name' => $productName
                ],
                'unit_amount' => $discountedSubtotalCents
            ],
            'quantity' => 1
        ];
    }

    // Ajouter les frais de livraison sans réduction
    $shippingCents = (int) round(
        (float) $order['shipping_amount'] * 100
    );

    if ($shippingCents > 0) {

        $lineItems[] = [
            'price_data' => [
                'currency' => strtolower($order['currency']),
                'product_data' => [
                    'name' => 'Livraison Colissimo à domicile'
                ],
                'unit_amount' => $shippingCents
            ],
            'quantity' => 1
        ];
    }

    // Vérifier que le total Stripe correspond au total de la commande
    $expectedTotalCents =
        $productSubtotalCents
        - $discountCents
        + $shippingCents;

    $orderTotalCents = (int) round(
        (float) $order['total_amount'] * 100
    );

    if ($expectedTotalCents !== $orderTotalCents) {
        throw new RuntimeException(
            'Le total Stripe ne correspond pas au total de la commande.'
        );
    }

    // Préparer les paramètres de la session Stripe
    $sessionParams = [
        'mode' => 'payment',
        'line_items' => $lineItems,

        'success_url' =>
            'http://localhost:4200/panier/paiement?success=1&session_id={CHECKOUT_SESSION_ID}',

        'cancel_url' =>
            'http://localhost:4200/panier/paiement?cancelled=1',

        'metadata' => [
            'order_id' => (string) $order['id'],
            'order_number' => $order['order_number']
        ]
    ];

    
    // Créer la session Stripe
    $session = \Stripe\Checkout\Session::create($sessionParams);

    // Enregistrer l'identifiant de session
    $update = $pdo->prepare("
        UPDATE orders
        SET stripe_session_id = :session_id
        WHERE id = :id
    ");

    $update->execute([
        ':session_id' => $session->id,
        ':id' => $order['id']
    ]);

    // Enregistrer le paiement en attente
    $payment = $pdo->prepare("
        INSERT INTO payments (
            order_id,
            payment_provider,
            stripe_session_id,
            amount,
            currency,
            payment_status
        ) VALUES (
            :order_id,
            'stripe',
            :session_id,
            :amount,
            :currency,
            'pending'
        )
    ");

    $payment->execute([
        ':order_id' => $order['id'],
        ':session_id' => $session->id,
        ':amount' => $order['total_amount'],
        ':currency' => $order['currency']
    ]);

    echo json_encode([
        'success' => true,
        'checkoutUrl' => $session->url,
        'sessionId' => $session->id
    ]);

} catch (Throwable $e) {

    http_response_code(400);

    echo json_encode([
        'success' => false,
        'message' => $e->getMessage()
    ]);

}
