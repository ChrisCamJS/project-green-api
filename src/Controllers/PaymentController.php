<?php

namespace App\Controllers;

use App\Database;
use PDO;

class PaymentController {

    private const TOKENS_PER_DOLLAR = 3;
    private const MIN_TOKENS = 15;            // $5.00 minimum purchase
    private const MAX_TOKENS = 1500;          // $500.00 single-order cap
    private const PREMIUM_PRICE_CENTS = 699;  // $6.99 / month + applicable tax

    private function calculateTokenAmountCents(int $tokens): int {
        if ($tokens >= 100) {
            return $tokens * 20; // 5 tokens per $1.00 ($20+ volume discount)
        }
        return (int)round(($tokens * 100) / self::TOKENS_PER_DOLLAR);
    }

    /**
     * =========================================================================
     * STRIPE CREDENTIALS & CONFIGURATION NOTE
     * =========================================================================
     * All Stripe API keys live in the backend .env file (NOT committed to git):
     *   c:\Program Files\Ampps\www\pantry-rebuild-api\.env   (local)
     *   <api-root>/.env                                      (production)
     *
     * To rotate keys or switch between Test Mode (sk_test_...) and Live Mode
     * (sk_live_...), edit these variables in .env:
     *   - STRIPE_SECRET_KEY       (Stripe Secret Key: sk_test_... or sk_live_...)
     *   - STRIPE_PUBLISHABLE_KEY  (Stripe Publishable Key: pk_test_... or pk_live_...)
     *   - STRIPE_WEBHOOK_SECRET   (Webhook Signing Secret: whsec_...)
     *   - FRONTEND_URL            (React app base URL for Stripe return redirects)
     *
     * To accept Crypto alongside Cards in Stripe Checkout:
     *   Enable "Crypto" in your Stripe Dashboard -> Settings -> Payment methods -> Crypto.
     * =========================================================================
     */
    private function getStripeConfig(): array {
        $env = Database::loadEnv();

        $secretKey = trim((string)($env['STRIPE_SECRET_KEY'] ?? ''));
        $publishableKey = trim((string)($env['STRIPE_PUBLISHABLE_KEY'] ?? ''));
        $webhookSecret = trim((string)($env['STRIPE_WEBHOOK_SECRET'] ?? ''));
        $frontendUrl = rtrim(trim((string)($env['FRONTEND_URL'] ?? '')), '/');
        $cryptoPmcId = trim((string)($env['STRIPE_CRYPTO_PMC_ID'] ?? ''));
        $productTaxCode = trim((string)($env['STRIPE_PRODUCT_TAX_CODE'] ?? 'txcd_10103000'));
        $managedEnv = strtolower(trim((string)($env['STRIPE_MANAGED_PAYMENTS'] ?? 'true')));
        $managedPaymentsEnabled = !in_array($managedEnv, ['false', '0', 'off', 'no'], true);

        $isPlaceholder = ($secretKey === '' || stripos($secretKey, 'REPLACE_WITH') !== false);

        return [
            'secret_key' => $secretKey,
            'publishable_key' => $publishableKey,
            'webhook_secret' => $webhookSecret,
            'frontend_url' => $frontendUrl,
            'crypto_pmc_id' => $cryptoPmcId,
            'product_tax_code' => $productTaxCode,
            'managed_payments_enabled' => $managedPaymentsEnabled,
            'is_configured' => !$isPlaceholder,
        ];
    }

    private function getBundles(): array {
        return [
            ['id' => 'chef', 'label' => "Chef's Stash", 'tokens' => 15, 'amountCents' => 500, 'priceDisplay' => '$5.00', 'tokensPerDollar' => 3, 'badge' => null],
            ['id' => 'masterpiece', 'label' => 'Masterpiece Pack', 'tokens' => 30, 'amountCents' => 1000, 'priceDisplay' => '$10.00', 'tokensPerDollar' => 3, 'badge' => 'Popular'],
            ['id' => 'legend', 'label' => 'Vault Legend', 'tokens' => 100, 'amountCents' => 2000, 'priceDisplay' => '$20.00', 'tokensPerDollar' => 5, 'badge' => null],
            ['id' => 'banquet', 'label' => 'Royal Pantry', 'tokens' => 250, 'amountCents' => 5000, 'priceDisplay' => '$50.00', 'tokensPerDollar' => 5, 'badge' => 'Best Value'],
        ];
    }

    private function ensureTablesExist(PDO $db): void {
        $db->exec("
            CREATE TABLE IF NOT EXISTS token_purchases (
                id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                stripe_session_id VARCHAR(255) NOT NULL UNIQUE,
                stripe_payment_intent VARCHAR(255) DEFAULT NULL,
                tokens_purchased DECIMAL(10, 2) NOT NULL,
                amount_cents INT NOT NULL,
                currency VARCHAR(10) NOT NULL DEFAULT 'usd',
                payment_method_hint VARCHAR(32) NOT NULL DEFAULT 'card',
                status VARCHAR(32) NOT NULL DEFAULT 'pending',
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                completed_at TIMESTAMP NULL DEFAULT NULL,
                INDEX idx_user_id (user_id),
                INDEX idx_status (status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");

        $db->exec("
            CREATE TABLE IF NOT EXISTS subscription_grants (
                id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                stripe_session_id VARCHAR(255) DEFAULT NULL UNIQUE,
                stripe_invoice_id VARCHAR(255) DEFAULT NULL UNIQUE,
                stripe_subscription_id VARCHAR(255) DEFAULT NULL,
                tokens_granted DECIMAL(10, 2) NOT NULL DEFAULT 0,
                amount_cents INT NOT NULL DEFAULT 0,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_sub_user_id (user_id),
                INDEX idx_sub_id (stripe_subscription_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");

        try {
            $cols = $db->query("SHOW COLUMNS FROM users")->fetchAll(PDO::FETCH_COLUMN);
            if (!in_array('stripe_customer_id', $cols, true)) {
                $db->exec("ALTER TABLE users ADD COLUMN stripe_customer_id VARCHAR(255) NULL DEFAULT NULL");
            }
            if (!in_array('stripe_subscription_id', $cols, true)) {
                $db->exec("ALTER TABLE users ADD COLUMN stripe_subscription_id VARCHAR(255) NULL DEFAULT NULL");
            }
            if (!in_array('subscription_status', $cols, true)) {
                $db->exec("ALTER TABLE users ADD COLUMN subscription_status VARCHAR(32) NULL DEFAULT NULL");
            }
            if (!in_array('subscription_current_period_end', $cols, true)) {
                $db->exec("ALTER TABLE users ADD COLUMN subscription_current_period_end DATETIME NULL DEFAULT NULL");
            }
        } catch (\Throwable $e) {
            error_log('PaymentController user subscription column check warning: ' . $e->getMessage());
        }
    }

    private function resolveFrontendUrl(array $config): string {
        if (!empty($config['frontend_url'])) {
            return $config['frontend_url'];
        }

        $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
        $allowedOrigins = [
            'https://theveggievault.com',
            'https://www.theveggievault.com',
            'https://veggievault.chrisandemmashow.com',
            'https://www.veggievault.chrisandemmashow.com',
            'http://localhost:5173',
        ];
        if (in_array($origin, $allowedOrigins, true)) {
            return rtrim($origin, '/');
        }

        return 'https://theveggievault.com';
    }

    private function resolveCaBundlePath(): ?string {
        $configured = trim((string)ini_get('curl.cainfo')) ?: trim((string)ini_get('openssl.cafile'));
        if ($configured !== '' && is_file($configured)) {
            return $configured;
        }

        $phpDir = dirname(PHP_BINARY);
        $candidates = [
            $phpDir . DIRECTORY_SEPARATOR . 'extras' . DIRECTORY_SEPARATOR . 'ssl' . DIRECTORY_SEPARATOR . 'cacert.pem',
            'C:\\Program Files\\Ampps\\php82\\extras\\ssl\\cacert.pem',
            'C:\\Program Files\\Ampps\\php\\extras\\ssl\\cacert.pem',
        ];
        foreach ($candidates as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }
        return null;
    }

    private function stripeRequest(string $method, string $path, string $secretKey, array $params = []): array {
        if (!function_exists('curl_init')) {
            return [
                'ok' => false,
                'status' => 500,
                'error' => 'PHP cURL extension is required to contact Stripe.',
                'data' => null,
            ];
        }

        $url = 'https://api.stripe.com/v1' . $path;
        $ch = curl_init();

        $headers = ['Accept: application/json'];
        if (strtoupper($method) === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($params));
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        } elseif (!empty($params)) {
            $url .= (strpos($url, '?') === false ? '?' : '&') . http_build_query($params);
        }

        $curlOpts = [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_USERPWD => $secretKey . ':',
            CURLOPT_HTTPHEADER => $headers,
        ];
        $caBundle = $this->resolveCaBundlePath();
        if ($caBundle !== null) {
            $curlOpts[CURLOPT_CAINFO] = $caBundle;
        }

        curl_setopt_array($ch, $curlOpts);

        $rawResponse = curl_exec($ch);
        $curlError = curl_error($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($rawResponse === false) {
            return [
                'ok' => false,
                'status' => 502,
                'error' => 'Could not reach Stripe API: ' . $curlError,
                'data' => null,
            ];
        }

        $decoded = json_decode($rawResponse, true);
        if (!is_array($decoded)) {
            return [
                'ok' => false,
                'status' => $httpCode ?: 502,
                'error' => 'Received an unexpected response from Stripe.',
                'data' => null,
            ];
        }

        if ($httpCode < 200 || $httpCode >= 300 || isset($decoded['error'])) {
            $stripeMsg = $decoded['error']['message'] ?? 'Stripe rejected the request.';
            return [
                'ok' => false,
                'status' => $httpCode ?: 400,
                'error' => $stripeMsg,
                'data' => $decoded,
            ];
        }

        return [
            'ok' => true,
            'status' => $httpCode,
            'error' => null,
            'data' => $decoded,
        ];
    }

    private function fulfillPurchaseSession(PDO $db, array $session): array {
        $sessionId = trim((string)($session['id'] ?? ''));
        $metadata = is_array($session['metadata'] ?? null) ? $session['metadata'] : [];
        $userId = (int)($metadata['user_id'] ?? $session['client_reference_id'] ?? 0);
        $tokens = (float)($metadata['tokens'] ?? 0);
        $amountCents = (int)($session['amount_total'] ?? $this->calculateTokenAmountCents((int)$tokens));
        $paymentIntent = is_string($session['payment_intent'] ?? null)
            ? $session['payment_intent']
            : ($session['payment_intent']['id'] ?? null);
        $paymentMethodHint = trim((string)($metadata['payment_method_hint'] ?? 'card')) ?: 'card';

        if ($tokens <= 0 && $amountCents > 0) {
            $tokens = round(($amountCents / 100) * self::TOKENS_PER_DOLLAR, 2);
        }

        if ($sessionId === '' || $userId <= 0 || $tokens <= 0) {
            return [
                'success' => false,
                'message' => 'Missing user or token metadata on the Stripe session.',
            ];
        }

        $startedTx = !$db->inTransaction();
        if ($startedTx) {
            $db->beginTransaction();
        }

        try {
            $lockStmt = $db->prepare("
                SELECT id, status, tokens_purchased
                FROM token_purchases
                WHERE stripe_session_id = :sid
                LIMIT 1
                FOR UPDATE
            ");
            $lockStmt->execute([':sid' => $sessionId]);
            $existing = $lockStmt->fetch(PDO::FETCH_ASSOC);

            if ($existing && $existing['status'] === 'completed') {
                $balStmt = $db->prepare("SELECT generation_tokens FROM users WHERE id = :uid LIMIT 1");
                $balStmt->execute([':uid' => $userId]);
                $currentBalance = (float)$balStmt->fetchColumn();

                if ($startedTx) {
                    $db->commit();
                }

                return [
                    'success' => true,
                    'alreadyCredited' => true,
                    'tokensAdded' => (float)$existing['tokens_purchased'],
                    'tokensRemaining' => $currentBalance,
                    'message' => 'Your tokens have already been added to your Vault balance!',
                ];
            }

            if ($existing) {
                $updPurchase = $db->prepare("
                    UPDATE token_purchases
                    SET status = 'completed',
                        stripe_payment_intent = :pi,
                        completed_at = NOW()
                    WHERE id = :id
                ");
                $updPurchase->execute([
                    ':pi' => $paymentIntent,
                    ':id' => $existing['id'],
                ]);
            } else {
                $insPurchase = $db->prepare("
                    INSERT INTO token_purchases
                        (user_id, stripe_session_id, stripe_payment_intent, tokens_purchased, amount_cents, currency, payment_method_hint, status, completed_at)
                    VALUES
                        (:uid, :sid, :pi, :tokens, :amount, :currency, :pm_hint, 'completed', NOW())
                ");
                $insPurchase->execute([
                    ':uid' => $userId,
                    ':sid' => $sessionId,
                    ':pi' => $paymentIntent,
                    ':tokens' => $tokens,
                    ':amount' => $amountCents,
                    ':currency' => strtolower((string)($session['currency'] ?? 'usd')),
                    ':pm_hint' => $paymentMethodHint,
                ]);
            }

            $creditStmt = $db->prepare("UPDATE users SET generation_tokens = generation_tokens + :tokens WHERE id = :uid");
            $creditStmt->execute([
                ':tokens' => $tokens,
                ':uid' => $userId,
            ]);

            $balStmt = $db->prepare("SELECT generation_tokens FROM users WHERE id = :uid LIMIT 1");
            $balStmt->execute([':uid' => $userId]);
            $newBalance = (float)$balStmt->fetchColumn();

            if ($startedTx) {
                $db->commit();
            }

            return [
                'success' => true,
                'credited' => true,
                'tokensAdded' => $tokens,
                'tokensRemaining' => $newBalance,
                'message' => "Top-up complete! {$tokens} tokens added to your Vault.",
            ];
        } catch (\Throwable $e) {
            if ($startedTx && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * GET /payments/config
     * Returns token pricing tiers, Stripe readiness, current user token balance, and recent purchases.
     */
    public function getPaymentConfig() {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }

        $db = Database::connect();
        $this->ensureTablesExist($db);
        $config = $this->getStripeConfig();

        $userId = $_SESSION['user_id'] ?? null;
        $currentTokens = null;
        $accountTier = 'basic';
        $subscriptionStatus = null;
        $subscriptionCurrentPeriodEnd = null;
        $hasStripeCustomer = false;
        $purchases = [];

        if ($userId) {
            $effectiveTier = \App\Services\TierPrivilegesService::getUserTier($db, (int)$userId);
            $balStmt = $db->prepare("
                SELECT generation_tokens, account_tier, is_admin, subscription_status, subscription_current_period_end, stripe_customer_id
                FROM users
                WHERE id = :uid
                LIMIT 1
            ");
            $balStmt->execute([':uid' => $userId]);
            $userRow = $balStmt->fetch(PDO::FETCH_ASSOC);
            if ($userRow) {
                $currentTokens = (float)$userRow['generation_tokens'];
                $accountTier = $effectiveTier;
                $subscriptionStatus = $userRow['subscription_status'] ?? null;
                $subscriptionCurrentPeriodEnd = $userRow['subscription_current_period_end'] ?? null;
                $hasStripeCustomer = !empty($userRow['stripe_customer_id']);
                $_SESSION['generation_tokens'] = $currentTokens;
                $_SESSION['account_tier'] = $accountTier;
            }

            $histStmt = $db->prepare("
                SELECT id, tokens_purchased, amount_cents, currency, payment_method_hint, status, created_at, completed_at
                FROM token_purchases
                WHERE user_id = :uid AND status = 'completed'
                ORDER BY COALESCE(completed_at, created_at) DESC, id DESC
                LIMIT 15
            ");
            $histStmt->execute([':uid' => $userId]);
            $purchases = $histStmt->fetchAll(PDO::FETCH_ASSOC);
        }

        $tierPrivileges = \App\Services\TierPrivilegesService::getPrivileges($db);

        echo json_encode([
            'success' => true,
            'pricePerTokenCents' => round(100 / self::TOKENS_PER_DOLLAR, 2),
            'tokensPerDollar' => self::TOKENS_PER_DOLLAR,
            'minTokens' => self::MIN_TOKENS,
            'maxTokens' => self::MAX_TOKENS,
            'membershipPriceCents' => self::PREMIUM_PRICE_CENTS,
            'bundles' => $this->getBundles(),
            'stripeConfigured' => $config['is_configured'],
            'publishableKey' => $config['is_configured'] ? $config['publishable_key'] : null,
            'currentTokens' => $currentTokens,
            'accountTier' => $accountTier,
            'subscriptionStatus' => $subscriptionStatus,
            'subscriptionCurrentPeriodEnd' => $subscriptionCurrentPeriodEnd,
            'hasStripeCustomer' => $hasStripeCustomer,
            'tierPrivileges' => $tierPrivileges,
            'purchases' => $purchases,
        ]);
    }

    /**
     * POST /payments/create-checkout-session
     * Creates a hosted Stripe Checkout Session for buying tokens via Card or Crypto.
     */
    public function createCheckoutSession() {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }

        $userId = $_SESSION['user_id'] ?? null;
        if (!$userId) {
            http_response_code(401);
            echo json_encode(['success' => false, 'message' => 'Please log in to purchase tokens.']);
            return;
        }

        $config = $this->getStripeConfig();
        if (!$config['is_configured']) {
            http_response_code(400);
            echo json_encode([
                'success' => false,
                'code' => 'STRIPE_NOT_CONFIGURED',
                'message' => 'Stripe credentials have not been configured yet. Add STRIPE_SECRET_KEY and STRIPE_PUBLISHABLE_KEY in pantry-rebuild-api/.env.',
            ]);
            return;
        }

        $data = json_decode(file_get_contents('php://input'), true);
        if (!is_array($data)) {
            $data = [];
        }

        $tokens = (int)($data['tokens'] ?? 0);
        if ($tokens < self::MIN_TOKENS || $tokens > self::MAX_TOKENS) {
            http_response_code(400);
            echo json_encode([
                'success' => false,
                'message' => 'Please choose between ' . self::MIN_TOKENS . ' and ' . self::MAX_TOKENS . ' tokens (' . self::TOKENS_PER_DOLLAR . ' tokens per $1.00 USD, minimum $5.00).',
            ]);
            return;
        }

        $paymentMethod = (($data['paymentMethod'] ?? 'card') === 'crypto') ? 'crypto' : 'card';

        $db = Database::connect();
        $this->ensureTablesExist($db);

        $userStmt = $db->prepare("SELECT email FROM users WHERE id = :uid LIMIT 1");
        $userStmt->execute([':uid' => $userId]);
        $userEmail = trim((string)($userStmt->fetchColumn() ?: ($_SESSION['email'] ?? '')));

        $frontendUrl = $this->resolveFrontendUrl($config);
        $amountCents = $this->calculateTokenAmountCents($tokens);

        $productData = [
            'name' => "Veggie Vault Generation Tokens ({$tokens} Tokens)",
            'description' => 'Unlock Emma Masterpiece Recipes, AI Dish Photos, Deep Dive Nutrition, and Live Audio Sessions (3 tokens per $1 USD — never expire).',
        ];
        if ($config['product_tax_code'] !== '') {
            $productData['tax_code'] = $config['product_tax_code'];
        }

        $basePayload = [
            'mode' => 'payment',
            'success_url' => $frontendUrl . '/buy-tokens?session_id={CHECKOUT_SESSION_ID}&status=success',
            'cancel_url' => $frontendUrl . '/buy-tokens?status=cancelled',
            'client_reference_id' => (string)$userId,
            'metadata' => [
                'user_id' => (string)$userId,
                'tokens' => (string)$tokens,
                'payment_method_hint' => $paymentMethod,
                'checkout_type' => 'tokens',
            ],
            'line_items' => [
                [
                    'price_data' => [
                        'currency' => 'usd',
                        'unit_amount' => $amountCents,
                        'product_data' => $productData,
                    ],
                    'quantity' => 1,
                ],
            ],
        ];

        if (!$config['managed_payments_enabled']) {
            $basePayload['managed_payments'] = ['enabled' => 'false'];
        }

        if ($userEmail !== '' && filter_var($userEmail, FILTER_VALIDATE_EMAIL)) {
            $basePayload['customer_email'] = $userEmail;
        }

        $fallbackUsed = false;
        $payload = $basePayload;
        if ($paymentMethod === 'crypto' && !empty($config['crypto_pmc_id'])) {
            // Optional Stripe Dashboard Payment Method Configuration ID for crypto-first checkout
            $payload['payment_method_configuration'] = $config['crypto_pmc_id'];
        }

        // Dynamic Payment Methods are managed in Stripe Dashboard -> Settings -> Payment methods
        // (do not pass legacy payment_method_types, which Stripe rejects on modern API versions).
        $res = $this->stripeRequest('POST', '/checkout/sessions', $config['secret_key'], $payload);

        if (!$res['ok'] || empty($res['data']['id']) || empty($res['data']['url'])) {
            http_response_code($res['status'] >= 400 ? $res['status'] : 500);
            echo json_encode([
                'success' => false,
                'message' => $res['error'] ?: 'Unable to start Stripe Checkout.',
            ]);
            return;
        }

        $session = $res['data'];
        $insertStmt = $db->prepare("
            INSERT INTO token_purchases
                (user_id, stripe_session_id, tokens_purchased, amount_cents, currency, payment_method_hint, status)
            VALUES
                (:uid, :sid, :tokens, :amount, 'usd', :pm_hint, 'pending')
            ON DUPLICATE KEY UPDATE
                tokens_purchased = VALUES(tokens_purchased),
                amount_cents = VALUES(amount_cents)
        ");
        $insertStmt->execute([
            ':uid' => $userId,
            ':sid' => $session['id'],
            ':tokens' => $tokens,
            ':amount' => $amountCents,
            ':pm_hint' => $paymentMethod,
        ]);

        echo json_encode([
            'success' => true,
            'checkoutUrl' => $session['url'],
            'sessionId' => $session['id'],
            'paymentMethod' => $paymentMethod,
            'fallbackUsed' => $fallbackUsed,
        ]);
    }

    /**
     * POST /payments/verify-session
     * Verifies a Stripe Checkout Session upon redirect return and idempotently credits tokens.
     */
    public function verifyCheckoutSession() {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }

        $userId = $_SESSION['user_id'] ?? null;
        if (!$userId) {
            http_response_code(401);
            echo json_encode(['success' => false, 'message' => 'Please log in to verify your purchase.']);
            return;
        }

        $config = $this->getStripeConfig();
        if (!$config['is_configured']) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Stripe credentials are not configured on the server.']);
            return;
        }

        $data = json_decode(file_get_contents('php://input'), true);
        $sessionId = trim((string)($data['session_id'] ?? ''));
        if ($sessionId === '') {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Missing Stripe session_id.']);
            return;
        }

        $res = $this->stripeRequest('GET', '/checkout/sessions/' . urlencode($sessionId), $config['secret_key']);
        if (!$res['ok'] || !is_array($res['data'])) {
            http_response_code($res['status'] >= 400 ? $res['status'] : 400);
            echo json_encode([
                'success' => false,
                'message' => $res['error'] ?: 'Could not verify Stripe session.',
            ]);
            return;
        }

        $session = $res['data'];
        $sessionUserId = (int)($session['metadata']['user_id'] ?? $session['client_reference_id'] ?? 0);
        if ($sessionUserId !== (int)$userId) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'This checkout session does not belong to your account.']);
            return;
        }

        $paymentStatus = (string)($session['payment_status'] ?? '');
        if ($paymentStatus !== 'paid') {
            echo json_encode([
                'success' => false,
                'pending' => true,
                'paymentStatus' => $paymentStatus,
                'message' => "Payment is currently '{$paymentStatus}'. Tokens will be credited once payment completes.",
            ]);
            return;
        }

        try {
            $db = Database::connect();
            $this->ensureTablesExist($db);

            $isMembership = (($session['mode'] ?? '') === 'subscription') || (($session['metadata']['checkout_type'] ?? '') === 'membership');
            $result = $isMembership
                ? $this->fulfillMembershipSession($db, $session)
                : $this->fulfillPurchaseSession($db, $session);

            if (!empty($result['success']) && isset($result['tokensRemaining'])) {
                $_SESSION['generation_tokens'] = $result['tokensRemaining'];
            } else {
                http_response_code(400);
            }

            echo json_encode($result);
        } catch (\Throwable $e) {
            http_response_code(500);
            echo json_encode([
                'success' => false,
                'message' => $e->getMessage() ?: 'Server error verifying checkout session.',
            ]);
        }
    }

    /**
     * POST /payments/create-membership-checkout
     * Creates a Stripe Checkout Session for the $6.99/month (+ applicable tax) Premium Membership.
     */
    public function createMembershipCheckoutSession() {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }

        $userId = $_SESSION['user_id'] ?? null;
        if (!$userId) {
            http_response_code(401);
            echo json_encode(['success' => false, 'message' => 'Please log in to subscribe to Premium Membership.']);
            return;
        }

        $config = $this->getStripeConfig();
        if (!$config['is_configured']) {
            http_response_code(400);
            echo json_encode([
                'success' => false,
                'code' => 'STRIPE_NOT_CONFIGURED',
                'message' => 'Stripe credentials have not been configured yet.',
            ]);
            return;
        }

        $db = Database::connect();
        $this->ensureTablesExist($db);

        $userStmt = $db->prepare("SELECT email, account_tier, subscription_status, stripe_customer_id FROM users WHERE id = :uid LIMIT 1");
        $userStmt->execute([':uid' => $userId]);
        $userRow = $userStmt->fetch(PDO::FETCH_ASSOC) ?: [];

        if (($userRow['account_tier'] ?? 'basic') === 'premium' && ($userRow['subscription_status'] ?? '') === 'active') {
            http_response_code(400);
            echo json_encode([
                'success' => false,
                'message' => 'Your Premium Membership is already active! Use Manage Membership to update billing.',
            ]);
            return;
        }

        $privileges = \App\Services\TierPrivilegesService::getPrivileges($db);
        $monthlyTokens = (int)($privileges['premium_monthly_tokens'] ?? 20);
        $dailyDrafts = (int)($privileges['premium_daily_draft_limit'] ?? 30);
        $frontendUrl = $this->resolveFrontendUrl($config);

        $productData = [
            'name' => 'The Veggie Vault Premium Membership',
            'description' => "Includes {$monthlyTokens} non-expiring tokens/month, unlimited Emma text chat, {$dailyDrafts} daily recipe creations, free Meal Planner AI, upgraded Emma audio voice, Stories & Variants.",
        ];
        if ($config['product_tax_code'] !== '') {
            $productData['tax_code'] = $config['product_tax_code'];
        }

        $payload = [
            'mode' => 'subscription',
            'success_url' => $frontendUrl . '/buy-tokens?session_id={CHECKOUT_SESSION_ID}&status=success&checkout_type=membership',
            'cancel_url' => $frontendUrl . '/buy-tokens?status=cancelled',
            'client_reference_id' => (string)$userId,
            'metadata' => [
                'user_id' => (string)$userId,
                'checkout_type' => 'membership',
            ],
            'subscription_data' => [
                'metadata' => [
                    'user_id' => (string)$userId,
                    'checkout_type' => 'membership',
                ],
            ],
            'line_items' => [
                [
                    'price_data' => [
                        'currency' => 'usd',
                        'unit_amount' => self::PREMIUM_PRICE_CENTS,
                        'recurring' => [
                            'interval' => 'month',
                        ],
                        'product_data' => $productData,
                    ],
                    'quantity' => 1,
                ],
            ],
            'automatic_tax' => ['enabled' => 'true'],
        ];

        if (!empty($userRow['stripe_customer_id'])) {
            $payload['customer'] = $userRow['stripe_customer_id'];
        } elseif (!empty($userRow['email']) && filter_var($userRow['email'], FILTER_VALIDATE_EMAIL)) {
            $payload['customer_email'] = $userRow['email'];
        }

        $res = $this->stripeRequest('POST', '/checkout/sessions', $config['secret_key'], $payload);

        // If Stripe Tax is not yet enabled in the Stripe Dashboard, retry cleanly without automatic_tax
        if (!$res['ok'] && stripos((string)($res['error'] ?? ''), 'automatic_tax') !== false) {
            unset($payload['automatic_tax']);
            $res = $this->stripeRequest('POST', '/checkout/sessions', $config['secret_key'], $payload);
        }

        if (!$res['ok'] || empty($res['data']['id']) || empty($res['data']['url'])) {
            http_response_code($res['status'] >= 400 ? $res['status'] : 500);
            echo json_encode([
                'success' => false,
                'message' => $res['error'] ?: 'Unable to start Premium Membership checkout.',
            ]);
            return;
        }

        echo json_encode([
            'success' => true,
            'checkoutUrl' => $res['data']['url'],
            'sessionId' => $res['data']['id'],
        ]);
    }

    /**
     * POST /payments/create-portal-session
     * Opens Stripe Customer Billing Portal so Premium members can manage or cancel their subscription.
     */
    public function createPortalSession() {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $userId = $_SESSION['user_id'] ?? null;
        if (!$userId) {
            http_response_code(401);
            echo json_encode(['success' => false, 'message' => 'Please log in first.']);
            return;
        }

        $config = $this->getStripeConfig();
        if (!$config['is_configured']) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Stripe is not configured.']);
            return;
        }

        $db = Database::connect();
        $this->ensureTablesExist($db);
        $stmt = $db->prepare("SELECT stripe_customer_id FROM users WHERE id = :uid LIMIT 1");
        $stmt->execute([':uid' => $userId]);
        $customerId = trim((string)$stmt->fetchColumn());
        if ($customerId === '') {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'No active Stripe billing profile found for your account.']);
            return;
        }

        $frontendUrl = $this->resolveFrontendUrl($config);
        $res = $this->stripeRequest('POST', '/billing_portal/sessions', $config['secret_key'], [
            'customer' => $customerId,
            'return_url' => $frontendUrl . '/buy-tokens',
        ]);

        if (!$res['ok'] || empty($res['data']['url'])) {
            http_response_code($res['status'] >= 400 ? $res['status'] : 500);
            echo json_encode(['success' => false, 'message' => $res['error'] ?: 'Could not open billing portal.']);
            return;
        }

        echo json_encode([
            'success' => true,
            'portalUrl' => $res['data']['url'],
        ]);
    }

    private function fulfillMembershipSession(PDO $db, array $session): array {
        $sessionId = trim((string)($session['id'] ?? ''));
        $metadata = is_array($session['metadata'] ?? null) ? $session['metadata'] : [];
        $userId = (int)($metadata['user_id'] ?? $session['client_reference_id'] ?? 0);
        $customerId = is_string($session['customer'] ?? null) ? $session['customer'] : ($session['customer']['id'] ?? null);
        $subscriptionId = is_string($session['subscription'] ?? null) ? $session['subscription'] : ($session['subscription']['id'] ?? null);
        $invoiceId = is_string($session['invoice'] ?? null) ? $session['invoice'] : ($session['invoice']['id'] ?? null);
        $amountCents = (int)($session['amount_total'] ?? self::PREMIUM_PRICE_CENTS);

        if ($sessionId === '' || $userId <= 0) {
            return ['success' => false, 'message' => 'Missing user metadata on membership checkout session.'];
        }

        $privileges = \App\Services\TierPrivilegesService::getPrivileges($db);
        $monthlyTokens = (float)($privileges['premium_monthly_tokens'] ?? 20);

        $startedTx = !$db->inTransaction();
        if ($startedTx) {
            $db->beginTransaction();
        }

        try {
            if ($invoiceId) {
                $checkStmt = $db->prepare("
                    SELECT id, tokens_granted
                    FROM subscription_grants
                    WHERE stripe_session_id = :sid
                       OR stripe_invoice_id = :iid
                    LIMIT 1
                    FOR UPDATE
                ");
                $checkStmt->execute([
                    ':sid' => $sessionId,
                    ':iid' => $invoiceId,
                ]);
            } else {
                $checkStmt = $db->prepare("
                    SELECT id, tokens_granted
                    FROM subscription_grants
                    WHERE stripe_session_id = :sid
                    LIMIT 1
                    FOR UPDATE
                ");
                $checkStmt->execute([':sid' => $sessionId]);
            }
            $existing = $checkStmt->fetch(PDO::FETCH_ASSOC);

            $updUser = $db->prepare("
                UPDATE users
                SET account_tier = 'premium',
                    stripe_customer_id = COALESCE(:cid, stripe_customer_id),
                    stripe_subscription_id = COALESCE(:sub_id, stripe_subscription_id),
                    subscription_status = 'active'
                WHERE id = :uid
            ");
            $updUser->execute([
                ':cid' => $customerId ?: null,
                ':sub_id' => $subscriptionId ?: null,
                ':uid' => $userId,
            ]);

            if ($existing) {
                $balStmt = $db->prepare("SELECT generation_tokens FROM users WHERE id = :uid LIMIT 1");
                $balStmt->execute([':uid' => $userId]);
                $currentBalance = (float)$balStmt->fetchColumn();
                if ($startedTx) {
                    $db->commit();
                }

                $_SESSION['account_tier'] = 'premium';
                $_SESSION['generation_tokens'] = $currentBalance;

                return [
                    'success' => true,
                    'alreadyCredited' => true,
                    'isMembership' => true,
                    'accountTier' => 'premium',
                    'tokensAdded' => (float)$existing['tokens_granted'],
                    'tokensRemaining' => $currentBalance,
                    'message' => 'Your Premium Membership is active!',
                ];
            }

            $insGrant = $db->prepare("
                INSERT INTO subscription_grants
                    (user_id, stripe_session_id, stripe_invoice_id, stripe_subscription_id, tokens_granted, amount_cents)
                VALUES
                    (:uid, :sid, :iid, :sub_id, :tokens, :amount)
            ");
            $insGrant->execute([
                ':uid' => $userId,
                ':sid' => $sessionId,
                ':iid' => $invoiceId ?: null,
                ':sub_id' => $subscriptionId ?: null,
                ':tokens' => $monthlyTokens,
                ':amount' => $amountCents,
            ]);

            if ($monthlyTokens > 0) {
                $creditStmt = $db->prepare("UPDATE users SET generation_tokens = generation_tokens + :tokens WHERE id = :uid");
                $creditStmt->execute([
                    ':tokens' => $monthlyTokens,
                    ':uid' => $userId,
                ]);
            }

            $balStmt = $db->prepare("SELECT generation_tokens FROM users WHERE id = :uid LIMIT 1");
            $balStmt->execute([':uid' => $userId]);
            $newBalance = (float)$balStmt->fetchColumn();

            if ($startedTx) {
                $db->commit();
            }

            $_SESSION['account_tier'] = 'premium';
            $_SESSION['generation_tokens'] = $newBalance;

            // Unlock the Premium Membership achievement immediately
            $newlyEarned = [];
            try {
                $achRes = AchievementController::syncAndFetch($db, $userId);
                $newlyEarned = $achRes['newlyEarned'] ?? [];
            } catch (\Throwable $ae) {
                error_log('Membership achievement sync warning: ' . $ae->getMessage());
            }

            return [
                'success' => true,
                'credited' => true,
                'isMembership' => true,
                'accountTier' => 'premium',
                'tokensAdded' => $monthlyTokens,
                'tokensRemaining' => $newBalance,
                'newlyEarnedAchievements' => $newlyEarned,
                'message' => "Welcome to Premium! {$monthlyTokens} non-expiring tokens added to your Vault.",
            ];
        } catch (\Throwable $e) {
            if ($startedTx && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    private function handleInvoicePaidWebhook(PDO $db, array $invoice): void {
        $subscriptionId = is_string($invoice['subscription'] ?? null) ? $invoice['subscription'] : ($invoice['subscription']['id'] ?? null);
        $customerId = is_string($invoice['customer'] ?? null) ? $invoice['customer'] : ($invoice['customer']['id'] ?? null);
        $invoiceId = trim((string)($invoice['id'] ?? ''));
        if (!$subscriptionId || $invoiceId === '') {
            return;
        }

        // Skip initial invoice if already granted by checkout session; check idempotency by invoice ID
        $existsStmt = $db->prepare("SELECT id FROM subscription_grants WHERE stripe_invoice_id = :iid LIMIT 1");
        $existsStmt->execute([':iid' => $invoiceId]);
        if ($existsStmt->fetchColumn()) {
            return;
        }

        if ($customerId) {
            $userStmt = $db->prepare("
                SELECT id FROM users
                WHERE stripe_subscription_id = :sub_id OR stripe_customer_id = :cid
                LIMIT 1
            ");
            $userStmt->execute([
                ':sub_id' => $subscriptionId,
                ':cid' => $customerId,
            ]);
        } else {
            $userStmt = $db->prepare("
                SELECT id FROM users
                WHERE stripe_subscription_id = :sub_id
                LIMIT 1
            ");
            $userStmt->execute([':sub_id' => $subscriptionId]);
        }
        $userId = (int)$userStmt->fetchColumn();
        if ($userId <= 0) {
            return;
        }

        $privileges = \App\Services\TierPrivilegesService::getPrivileges($db);
        $monthlyTokens = (float)($privileges['premium_monthly_tokens'] ?? 20);
        $amountCents = (int)($invoice['amount_paid'] ?? self::PREMIUM_PRICE_CENTS);

        $db->beginTransaction();
        try {
            $db->prepare("UPDATE users SET account_tier = 'premium', subscription_status = 'active' WHERE id = :uid")
                ->execute([':uid' => $userId]);
            $db->prepare("
                INSERT IGNORE INTO subscription_grants (user_id, stripe_invoice_id, stripe_subscription_id, tokens_granted, amount_cents)
                VALUES (:uid, :iid, :sub_id, :tokens, :amount)
            ")->execute([
                ':uid' => $userId,
                ':iid' => $invoiceId,
                ':sub_id' => $subscriptionId,
                ':tokens' => $monthlyTokens,
                ':amount' => $amountCents,
            ]);
            if ($monthlyTokens > 0) {
                $db->prepare("UPDATE users SET generation_tokens = generation_tokens + :tokens WHERE id = :uid")
                    ->execute([':tokens' => $monthlyTokens, ':uid' => $userId]);
            }
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    private function handleSubscriptionStatusWebhook(PDO $db, array $subscription): void {
        $subscriptionId = trim((string)($subscription['id'] ?? ''));
        $customerId = is_string($subscription['customer'] ?? null) ? $subscription['customer'] : ($subscription['customer']['id'] ?? null);
        $status = strtolower(trim((string)($subscription['status'] ?? '')));
        $periodEndTs = isset($subscription['current_period_end']) ? (int)$subscription['current_period_end'] : null;
        $periodEnd = $periodEndTs ? date('Y-m-d H:i:s', $periodEndTs) : null;

        if ($subscriptionId === '' && !$customerId) {
            return;
        }

        $isPremiumActive = in_array($status, ['active', 'trialing'], true);
        $nextTier = $isPremiumActive ? 'premium' : 'basic';

        if ($customerId) {
            $stmt = $db->prepare("
                UPDATE users
                SET account_tier = :tier,
                    subscription_status = :status,
                    subscription_current_period_end = COALESCE(:pend, subscription_current_period_end)
                WHERE stripe_subscription_id = :sub_id
                   OR stripe_customer_id = :cid
            ");
            $stmt->execute([
                ':tier' => $nextTier,
                ':status' => $status ?: null,
                ':pend' => $periodEnd,
                ':sub_id' => $subscriptionId,
                ':cid' => $customerId,
            ]);
        } else {
            $stmt = $db->prepare("
                UPDATE users
                SET account_tier = :tier,
                    subscription_status = :status,
                    subscription_current_period_end = COALESCE(:pend, subscription_current_period_end)
                WHERE stripe_subscription_id = :sub_id
            ");
            $stmt->execute([
                ':tier' => $nextTier,
                ':status' => $status ?: null,
                ':pend' => $periodEnd,
                ':sub_id' => $subscriptionId,
            ]);
        }
    }

    /**
     * POST /payments/webhook
     * Handles asynchronous Stripe Checkout webhooks (including async crypto confirmations).
     */
    public function handleWebhook() {
        $config = $this->getStripeConfig();
        $webhookSecret = $config['webhook_secret'];
        if ($webhookSecret === '' || stripos($webhookSecret, 'REPLACE_WITH') !== false) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'STRIPE_WEBHOOK_SECRET is not configured in .env.']);
            return;
        }

        $rawPayload = file_get_contents('php://input');
        $sigHeader = $_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '';
        if ($sigHeader === '' || $rawPayload === false) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Missing Stripe signature header.']);
            return;
        }

        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $sigHeader) as $part) {
            $kv = explode('=', trim($part), 2);
            if (count($kv) !== 2) continue;
            if ($kv[0] === 't') {
                $timestamp = (int)$kv[1];
            } elseif ($kv[0] === 'v1') {
                $signatures[] = $kv[1];
            }
        }

        if (!$timestamp || empty($signatures) || abs(time() - $timestamp) > 300) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Invalid or expired Stripe webhook timestamp.']);
            return;
        }

        $expectedSig = hash_hmac('sha256', "{$timestamp}.{$rawPayload}", $webhookSecret);
        $validSig = false;
        foreach ($signatures as $sig) {
            if (hash_equals($expectedSig, $sig)) {
                $validSig = true;
                break;
            }
        }

        if (!$validSig) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Invalid Stripe webhook signature.']);
            return;
        }

        $event = json_decode($rawPayload, true);
        if (!is_array($event)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Invalid webhook JSON payload.']);
            return;
        }

        $type = $event['type'] ?? '';
        if ($type === 'checkout.session.completed' || $type === 'checkout.session.async_payment_succeeded') {
            $session = $event['data']['object'] ?? [];
            if (($session['payment_status'] ?? '') === 'paid') {
                $db = Database::connect();
                $this->ensureTablesExist($db);
                $isMembership = (($session['mode'] ?? '') === 'subscription') || (($session['metadata']['checkout_type'] ?? '') === 'membership');
                if ($isMembership) {
                    $this->fulfillMembershipSession($db, $session);
                } else {
                    $this->fulfillPurchaseSession($db, $session);
                }
            }
        } elseif ($type === 'invoice.paid') {
            $invoice = $event['data']['object'] ?? [];
            $db = Database::connect();
            $this->ensureTablesExist($db);
            $this->handleInvoicePaidWebhook($db, $invoice);
        } elseif ($type === 'customer.subscription.updated' || $type === 'customer.subscription.deleted') {
            $subscription = $event['data']['object'] ?? [];
            $db = Database::connect();
            $this->ensureTablesExist($db);
            $this->handleSubscriptionStatusWebhook($db, $subscription);
        }

        echo json_encode(['received' => true]);
    }
}
