
<?php
require_once __DIR__ . '/vendor/autoload.php';

// Stripe Sandbox Secret Key
// Jangan letakkan secret key sebenar terus dalam kod.
$stripe_secret_key = getenv('STRIPE_SECRET_KEY');

if (!$stripe_secret_key || !str_starts_with($stripe_secret_key, 'sk_test_')) {
    throw new RuntimeException(
        'Stripe test secret key is not configured.'
    );
}

$stripe = new \Stripe\StripeClient($stripe_secret_key);
