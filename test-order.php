
<?php

$url = 'http://localhost/my-good-shop-angular-api/api/orders/create.php';

$data = [
    'customerId' => 1,
    'totalAmount' => 149.90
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
