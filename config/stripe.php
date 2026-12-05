
<?php

require_once __DIR__ . '/../vendor/autoload.php';

$stripeSecrets = require __DIR__ . '/stripe-secrets.php';

$stripeSecretKey = $stripeSecrets['secret_key'];
$stripeWebhookSecret = $stripeSecrets['webhook_secret'];

\Stripe\Stripe::setApiKey($stripeSecretKey);