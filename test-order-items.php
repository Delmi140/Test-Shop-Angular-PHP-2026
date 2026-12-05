
<?php

$url = 'http://localhost/my-good-shop-angular-api/api/orders/add-items.php';

$data = [
    'orderId' => 1,
    'items' => [
        [
            'productId' => '125',
            'title' => 'T-shirt noir',
            'image' => 'images/tshirt-noir.jpg',
            'price' => 29.90,
            'quantity' => 2
        ],
        [
            'productId' => '126',
            'title' => 'Jean bleu',
            'image' => 'images/jean-bleu.jpg',
            'price' => 90.10,
            'quantity' => 1
        ]
    ]
];

$ch = curl_init($url);

curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => json_encode($data),
    CURLOPT_HTTPHEADER => [
        'Content-Type: application/json'
    ],
    CURLOPT_RETURNTRANSFER => true
]);

$response = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

if ($response === false) {
    die('Erreur cURL : ' . curl_error($ch));
}

curl_close($ch);

echo "Code HTTP : " . $httpCode . "<br>";
echo "<pre>";
echo htmlspecialchars($response);
echo "</pre>";
