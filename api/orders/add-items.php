
<?php

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: http://localhost:4200');
header('Access-Control-Allow-Credentials: true');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

// Gérer les requêtes OPTIONS
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// Vérifier la méthode HTTP
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode([
        'success' => false,
        'message' => 'Méthode non autorisée.'
    ]);
    exit;
}

// Configuration de la session PHP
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

// Récupérer les données JSON
$data = json_decode(file_get_contents('php://input'), true);

// Vérifier les données reçues
if (
    !is_array($data) ||
    empty($data['orderId']) ||
    empty($data['items']) ||
    !is_array($data['items'])
) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => 'Données de commande invalides.'
    ]);
    exit;
}

try {

    $pdo->beginTransaction();

    // Vérifier si un utilisateur est connecté
    $authenticatedUserId = null;

    if (!empty($_SESSION['user_id'])) {

        $userStmt = $pdo->prepare("
            SELECT id
            FROM users
            WHERE id = :user_id
              AND is_active = 1
              AND email_verified_at IS NOT NULL
            LIMIT 1
        ");

        $userStmt->execute([
            ':user_id' => $_SESSION['user_id']
        ]);

        $authenticatedUser = $userStmt->fetch(PDO::FETCH_ASSOC);

        if ($authenticatedUser) {
            $authenticatedUserId = (int) $authenticatedUser['id'];
        }
    }

    // Vérifier que la commande existe et la verrouiller
    $orderStmt = $pdo->prepare(
        'SELECT id, user_id, order_status, payment_status
         FROM orders
         WHERE id = :id
         FOR UPDATE'
    );

    $orderStmt->execute([
        ':id' => $data['orderId']
    ]);

    $order = $orderStmt->fetch(PDO::FETCH_ASSOC);

    if (!$order) {
        throw new RuntimeException('Commande introuvable.');
    }

    // Vérifier que la commande appartient au bon utilisateur
    $orderUserId = $order['user_id'] !== null
        ? (int) $order['user_id']
        : null;

    if ($authenticatedUserId !== $orderUserId) {
        throw new DomainException(
            'Cette commande ne correspond pas à votre session.'
        );
    }

    // Vérifier que la commande est encore modifiable
    if (
        $order['order_status'] !== 'pending' ||
        $order['payment_status'] !== 'pending'
    ) {
        throw new RuntimeException(
            'Cette commande ne peut plus être modifiée.'
        );
    }

    // Regrouper les produits identiques
    $groupedItems = [];

    foreach ($data['items'] as $item) {

        if (
            !isset(
                $item['productId'],
                $item['title'],
                $item['price'],
                $item['quantity']
            ) ||
            trim((string) $item['productId']) === '' ||
            trim((string) $item['title']) === '' ||
            !is_numeric($item['price']) ||
            !is_finite((float) $item['price']) ||
            (float) $item['price'] < 0 ||
            !is_numeric($item['quantity']) ||
            (int) $item['quantity'] < 1 ||
            (float) $item['quantity'] != (int) $item['quantity']
        ) {
            throw new InvalidArgumentException(
                'Un produit contient des informations invalides.'
            );
        }

        $productId = (string) $item['productId'];

        // Convertir le prix en centimes
        $priceCents = (int) round(
            (float) $item['price'] * 100
        );

        $quantity = (int) $item['quantity'];

        if (!isset($groupedItems[$productId])) {

            $groupedItems[$productId] = [
                'productId' => $productId,
                'title' => $item['title'],
                'image' => $item['image'] ?? null,
                'priceCents' => $priceCents,
                'quantity' => 0
            ];
        }

        // Vérifier la cohérence des informations du produit
        if (
            $groupedItems[$productId]['priceCents'] !== $priceCents ||
            $groupedItems[$productId]['title'] !== $item['title']
        ) {
            throw new InvalidArgumentException(
                'Informations différentes pour un même produit.'
            );
        }

        // Additionner les quantités
        $groupedItems[$productId]['quantity'] += $quantity;
    }

    // Supprimer les anciens articles de cette commande
    $deleteItems = $pdo->prepare(
        'DELETE FROM order_items WHERE order_id = :order_id'
    );

    $deleteItems->execute([
        ':order_id' => $data['orderId']
    ]);

    // Préparer la nouvelle insertion
    $stmt = $pdo->prepare("
        INSERT INTO order_items (
            order_id,
            product_id,
            product_title,
            product_image,
            unit_price,
            quantity,
            subtotal
        ) VALUES (
            :order_id,
            :product_id,
            :product_title,
            :product_image,
            :unit_price,
            :quantity,
            :subtotal
        )
    ");

    $totalAmountCents = 0;

    foreach ($groupedItems as $item) {

        $subtotalCents =
            $item['priceCents'] * $item['quantity'];

        $stmt->execute([
            ':order_id' => $data['orderId'],
            ':product_id' => $item['productId'],
            ':product_title' => $item['title'],
            ':product_image' => $item['image'],
            ':unit_price' => number_format(
                $item['priceCents'] / 100,
                2,
                '.',
                ''
            ),
            ':quantity' => $item['quantity'],
            ':subtotal' => number_format(
                $subtotalCents / 100,
                2,
                '.',
                ''
            )
        ]);

        $totalAmountCents += $subtotalCents;
    }

    // Calculer les frais de livraison Colissimo
    $shippingAmountCents = 799;

    // Calculer la réduction de 5 % pour les clients connectés
    $discountAmountCents = 0;

    if ($authenticatedUserId !== null) {
        $discountAmountCents = (int) round(
            $totalAmountCents * 0.05
        );
    }

    // Calculer le total après réduction et livraison
    $totalWithShippingCents =
        $totalAmountCents
        - $discountAmountCents
        + $shippingAmountCents;

    // Formater les montants
    $shippingAmount = number_format(
        $shippingAmountCents / 100,
        2,
        '.',
        ''
    );

    $discountAmount = number_format(
        $discountAmountCents / 100,
        2,
        '.',
        ''
    );

    $totalAmount = number_format(
        $totalWithShippingCents / 100,
        2,
        '.',
        ''
    );

    // Mettre à jour les montants de la commande
    $updateOrder = $pdo->prepare("
        UPDATE orders
        SET total_amount = :total,
            shipping_amount = :shipping,
            discount_amount = :discount
        WHERE id = :order_id
    ");

    $updateOrder->execute([
        ':total' => $totalAmount,
        ':shipping' => $shippingAmount,
        ':discount' => $discountAmount,
        ':order_id' => $data['orderId']
    ]);

    // Valider la transaction
    $pdo->commit();

    http_response_code(200);

    echo json_encode([
        'success' => true,
        'message' => 'Les articles de la commande ont été synchronisés.',
        'orderId' => $data['orderId'],
        'productsCount' => count($groupedItems),
        'subtotalAmount' => number_format(
            $totalAmountCents / 100,
            2,
            '.',
            ''
        ),
        'discountAmount' => $discountAmount,
        'shippingAmount' => $shippingAmount,
        'totalAmount' => $totalAmount
    ]);

} catch (InvalidArgumentException $e) {

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    http_response_code(400);

    echo json_encode([
        'success' => false,
        'message' => $e->getMessage()
    ]);

} catch (DomainException $e) {

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    http_response_code(403);

    echo json_encode([
        'success' => false,
        'message' => $e->getMessage()
    ]);

} catch (Throwable $e) {

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log('Synchronisation commande : ' . $e->getMessage());

    http_response_code(500);

    echo json_encode([
        'success' => false,
        'message' => 'Une erreur est survenue lors de la synchronisation de la commande.'
    ]);
}
