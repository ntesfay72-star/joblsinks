<?php
declare(strict_types=1);

final class PaymentController
{
    public static function createCheckout(): void
    {
        $in = Response::input();
        Validator::make($in)->required('amount')->validate();
        if (!is_numeric($in['amount'])) Response::error('Invalid amount', 422);

        // The widget shows amounts in the admin-chosen donation currency. Stripe may not support every
        // currency on the account, so unsupported ones are converted to USD at the current rate.
        $donationCur = strtoupper((string)Settings::get('donation_currency', 'USD'));
        if (!CurrencyService::exists($donationCur)) $donationCur = 'USD';
        $supported = array_map('trim', explode(',', strtoupper((string)env('STRIPE_SUPPORTED_CURRENCIES', 'USD,EUR,GBP,AED'))));
        $amount = (float)$in['amount'];
        $chargeCur = in_array($donationCur, $supported, true) ? $donationCur : 'USD';
        $chargeAmount = CurrencyService::convert($amount, $donationCur, $chargeCur);

        // limits are expressed in USD: $1 .. $500
        $usd = CurrencyService::convert($amount, $donationCur, 'USD');
        if ($usd < 0.99 || $usd > 500.5) Response::error('Amount must be between $1 and $500 (or the equivalent)', 422);
        $minor = CurrencyService::toMinor($chargeAmount, $chargeCur);
        $zeroDecimal = in_array($chargeCur, ['JPY', 'KRW', 'VND', 'UGX', 'RWF', 'XOF', 'XAF'], true);
        if ($zeroDecimal && CurrencyService::decimals($chargeCur) !== 0) $minor = (int)round($chargeAmount); // Stripe zero-decimal currencies

        $userId = null;
        $email = null;
        if ($u = AuthMiddleware::optional()) { // donations also work for guests / expired sessions
            $userId = (int)$u['id'];
            $email = $u['email'];
        }

        $base = rtrim((string)env('APP_URL', 'http://localhost:8000'), '/');
        try {
            $session = stripeClient()->checkout->sessions->create([
                'mode' => 'payment',
                'payment_method_types' => ['card'],
                'line_items' => [[
                    'quantity' => 1,
                    'price_data' => [
                        'currency' => strtolower($chargeCur),
                        'unit_amount' => $minor,
                        'product_data' => ['name' => 'Buy me a coffee ☕'],
                    ],
                ]],
                'customer_email' => $email,
                'success_url' => $base . '/payment-success.html?session_id={CHECKOUT_SESSION_ID}',
                'cancel_url' => $base . '/payment-cancel.html',
            ]);
        } catch (\Throwable $e) {
            error_log('Stripe error: ' . $e->getMessage());
            Response::error('Could not start checkout', 500);
        }

        db()->prepare('INSERT INTO donations (user_id, amount, currency, stripe_session_id, status, donor_email) VALUES (?,?,?,?,?,?)')
            ->execute([$userId, $minor, $chargeCur, $session->id, 'pending', $email]);

        Response::json(['url' => $session->url, 'id' => $session->id]);
    }

    public static function webhook(): void
    {
        $payload = file_get_contents('php://input');
        $sig = $_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '';
        $secret = env('STRIPE_WEBHOOK_SECRET');
        if (!$secret) Response::error('Webhook not configured', 500);

        try {
            $event = \Stripe\Webhook::constructEvent($payload, $sig, $secret);
        } catch (\Throwable $e) {
            Response::error('Invalid signature', 400);
        }

        $obj = $event->data->object;
        switch ($event->type) {
            case 'checkout.session.completed':
            case 'checkout.session.async_payment_succeeded':
                if (($obj->payment_status ?? '') === 'paid') {
                    $email = $obj->customer_details->email ?? null;
                    $pi = is_string($obj->payment_intent ?? null) ? $obj->payment_intent : null;
                    $upd = db()->prepare("UPDATE donations SET status='paid', donor_email = COALESCE(?, donor_email), payment_intent = COALESCE(?, payment_intent)
                                          WHERE stripe_session_id = ? AND status = 'pending'");
                    $upd->execute([$email, $pi, $obj->id]);
                    if ($upd->rowCount() > 0) {
                        $d = db()->prepare('SELECT id FROM donations WHERE stripe_session_id = ?');
                        $d->execute([$obj->id]);
                        if ($did = $d->fetchColumn()) EventBus::emit('pay.thanks', ['donation_id' => (int)$did]);
                    }
                }
                break;
            case 'checkout.session.expired':
            case 'checkout.session.async_payment_failed':
                db()->prepare("UPDATE donations SET status='failed' WHERE stripe_session_id = ? AND status='pending'")
                    ->execute([$obj->id]);
                break;
        }
        Response::json(['received' => true]);
    }
}
