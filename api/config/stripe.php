<?php
declare(strict_types=1);

function stripeClient(): \Stripe\StripeClient
{
    $key = env('STRIPE_SECRET_KEY');
    if (!$key) {
        Response::error('Payments are not configured', 500);
    }
    return new \Stripe\StripeClient($key);
}
