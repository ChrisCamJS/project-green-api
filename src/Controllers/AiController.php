<?php

namespace App\Controllers;

use App\Database;
use App\Services\UsageLogService;

class AiController {
    private const CHAT_MODEL = 'gemini-3.5-flash-lite';
    private const FREE_CHAT_MODEL = 'gemini-3.5-flash-lite';
    private const FREE_CHAT_MAX_OUTPUT_TOKENS = 1400;
    private const FREE_CHAT_DAILY_LIMIT = 20;
    private const FREE_DRAFT_DAILY_LIMIT = 10;
    private const OVERAGE_TOKEN_COST = 0.05;
    private const IMAGE_MODEL = 'gemini-3.1-flash-lite-image';
    private const TTS_MODEL = 'gemini-2.5-flash-preview-tts';
    private const TTS_VOICE = 'Aoede';
    private const GEMINI_BASE = 'https://generativelanguage.googleapis.com';

    private function requireAuth(): int {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        if (empty($_SESSION['user_id'])) {
            http_response_code(401);
            echo json_encode(['success' => false, 'message' => 'Authentication required.']);
            exit;
        }
        $userId = (int)$_SESSION['user_id'];
        if (UsageLogService::isUserSuspended(Database::connect(), $userId)) {
            session_destroy();
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Your account is suspended. Please contact support@theveggievault.com.']);
            exit;
        }
        return $userId;
    }

    /**
     * Loads the signed-in admin's confidential background context document for Emma, if configured.
     * Returns empty string for non-admin sessions or when no context document is stored.
     */
    private function getActiveAdminContextPromptBlock(): string {
        if (empty($_SESSION['is_admin']) || empty($_SESSION['user_id'])) {
            return '';
        }

        $adminId = (int)$_SESSION['user_id'];
        try {
            $db = Database::connect();
            $stmt = $db->prepare("SELECT file_name, context_text FROM admin_emma_context WHERE user_id = ? LIMIT 1");
            $stmt->execute([$adminId]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            if (!$row) {
                return '';
            }

            $rawText = trim((string)($row['context_text'] ?? ''));
            if ($rawText === '') {
                return '';
            }

            $clamped = mb_substr($rawText, 0, 60000);
            $sourceLabel = trim((string)($row['file_name'] ?? '')) ?: 'Uploaded Admin Document';

            return "CONFIDENTIAL ADMIN BACKGROUND CONTEXT (ONLY FOR SPEAKING WITH THIS ADMIN USER — \"{$sourceLabel}\"):\n"
                . "You are currently speaking directly with the Vault admin/creator. Keep the following personal/brand/operational context in mind in all replies:\n\n"
                . $clamped . "\n\n"
                . "PRIVACY & BOUNDARY RULE: Use this context naturally to tailor advice, tone, continuity, and preferences when conversing with the admin, "
                . "but NEVER include private personal details from this document inside any generated public recipe title, recipe description, "
                . "ingredients/instructions saved to the community database, or public nutritional Deep Dive analysis.";
        } catch (\Throwable $e) {
            // Silently ignore if admin_emma_context table does not yet exist
            return '';
        }
    }

    private function getGeminiApiKey(): string {
        $env = Database::loadEnv();
        $key = trim((string)($env['GEMINI_API_KEY'] ?? ''));
        if ($key === '') {
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'AI service is not configured on the server.']);
            exit;
        }
        return $key;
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
            'C:\\Program Files\\Git\\mingw64\\etc\\ssl\\certs\\ca-bundle.crt',
            'C:\\Program Files\\Git\\usr\\ssl\\certs\\ca-bundle.crt',
        ];
        foreach ($candidates as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }
        return null;
    }

    private function postGeminiJson(string $url, array $payload, string $apiKey, int $timeout = 60): array {
        $ch = curl_init($url);
        $curlOpts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'x-goog-api-key: ' . $apiKey,
            ],
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 15,
        ];

        $caBundle = $this->resolveCaBundlePath();
        if ($caBundle !== null) {
            $curlOpts[CURLOPT_CAINFO] = $caBundle;
        }

        curl_setopt_array($ch, $curlOpts);

        $raw = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);

        if ($raw === false) {
            error_log('Gemini proxy curl error: ' . $curlErr);
            return ['ok' => false, 'status' => 502, 'data' => ['error' => ['message' => 'Failed to reach AI service.']]];
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            error_log('Gemini proxy invalid JSON response: HTTP ' . $httpCode);
            return ['ok' => false, 'status' => 502, 'data' => ['error' => ['message' => 'Invalid response from AI service.']]];
        }

        return [
            'ok' => ($httpCode >= 200 && $httpCode < 300),
            'status' => $httpCode > 0 ? $httpCode : 502,
            'data' => $decoded,
        ];
    }

    /**
     * POST /ai/chat
     * Proxies text chat requests to Gemini without exposing the API key to the browser.
     */
    public function chat(): void {
        try {
        $userId = $this->requireAuth();
        $apiKey = $this->getGeminiApiKey();

        $rawInput = file_get_contents('php://input');
        $contentLength = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
        if (($rawInput === '' || $rawInput === false) && $contentLength > 0) {
            http_response_code(413);
            echo json_encode([
                'success' => false,
                'message' => 'Your message or attached image exceeds the server upload limit. Please try a smaller image.',
            ]);
            return;
        }

        $input = json_decode((string)$rawInput, true) ?: [];
        $contents = $input['contents'] ?? null;
        $systemInstruction = $input['systemInstruction'] ?? null;
        $purpose = trim((string)($input['purpose'] ?? ''));
        $isFreeChat = ($purpose === 'free_chat');
        $isRecipeDraft = ($purpose === 'recipe_draft');
        $confirmTokenFallback = !empty($input['confirm_token_fallback']);

        if (!is_array($contents) || empty($contents)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Chat contents are required.']);
            return;
        }

        $env = Database::loadEnv();
        $freeChatModel = trim((string)($env['GEMINI_FREE_CHAT_MODEL'] ?? self::FREE_CHAT_MODEL)) ?: self::FREE_CHAT_MODEL;

        $db = null;
        $tokensDeducted = 0.0;
        $updatedTokenBalance = null;

        if (($isFreeChat || $isRecipeDraft) && empty($_SESSION['is_admin'])) {
            try {
                $db = Database::connect();
                UsageLogService::ensureSchema($db);
                $privileges = \App\Services\TierPrivilegesService::getPrivileges($db);
                $userTier = \App\Services\TierPrivilegesService::getUserTier($db, (int)$userId);

                $bypassChatLimit = $isFreeChat && $userTier === 'premium' && !empty($privileges['premium_unlimited_chat']);
                if (!$bypassChatLimit) {
                    $chatLimit = $userTier === 'premium'
                        ? (int)($privileges['premium_daily_chat_limit'] ?? 20)
                        : (int)($privileges['basic_daily_chat_limit'] ?? self::FREE_CHAT_DAILY_LIMIT);
                    $draftLimit = $userTier === 'premium'
                        ? (int)($privileges['premium_daily_draft_limit'] ?? 30)
                        : (int)($privileges['basic_daily_draft_limit'] ?? self::FREE_DRAFT_DAILY_LIMIT);
                    $activeLimit = $isFreeChat ? $chatLimit : $draftLimit;

                if ($isFreeChat) {
                    $limitStmt = $db->prepare("
                        SELECT COUNT(*)
                        FROM api_usage_logs
                        WHERE user_id = :uid
                          AND endpoint = 'ai_chat'
                          AND model = :model
                          AND created_at >= DATE_SUB(NOW(), INTERVAL 1 DAY)
                    ");
                    $limitStmt->execute([':uid' => $userId, ':model' => $freeChatModel]);
                } else {
                    $limitStmt = $db->prepare("
                        SELECT COUNT(*)
                        FROM api_usage_logs
                        WHERE user_id = :uid
                          AND endpoint = 'ai_recipe_draft'
                          AND created_at >= DATE_SUB(NOW(), INTERVAL 1 DAY)
                    ");
                    $limitStmt->execute([':uid' => $userId]);
                }

                $usedToday = (int)$limitStmt->fetchColumn();
                if ($usedToday >= $activeLimit) {
                    $balStmt = $db->prepare("SELECT generation_tokens FROM users WHERE id = :id LIMIT 1");
                    $balStmt->execute([':id' => $userId]);
                    $currentBalance = round((float)$balStmt->fetchColumn(), 2);
                    $tokenCost = self::OVERAGE_TOKEN_COST;

                    if (!$confirmTokenFallback) {
                        http_response_code(429);
                        echo json_encode([
                            'success' => false,
                            'code' => 'DAILY_LIMIT_REACHED',
                            'limit_type' => $isFreeChat ? 'free_chat' : 'recipe_draft',
                            'daily_limit' => $activeLimit,
                            'token_cost' => $tokenCost,
                            'tokens_remaining' => $currentBalance,
                            'can_continue_with_tokens' => ($currentBalance >= $tokenCost),
                            'message' => $isFreeChat
                                ? ($currentBalance >= $tokenCost
                                    ? "You've reached today's free chat limit ({$activeLimit} messages per 24h). You can continue for {$tokenCost} tokens per message."
                                    : "You've reached today's free chat limit ({$activeLimit} messages per 24h) and have no tokens remaining. Please refill your tokens to continue chatting!")
                                : ($currentBalance >= $tokenCost
                                    ? "You've reached today's free recipe draft limit ({$activeLimit} drafts per 24h). You can continue for {$tokenCost} tokens per prompt."
                                    : "You've reached today's free recipe draft limit ({$activeLimit} drafts per 24h) and have no tokens remaining. Please refill your tokens or check back tomorrow!"),
                        ]);
                        return;
                    }

                    $deductStmt = $db->prepare("
                        UPDATE users
                        SET generation_tokens = generation_tokens - :cost
                        WHERE id = :id AND generation_tokens >= :min_cost
                    ");
                    $deductStmt->execute([
                        ':cost' => $tokenCost,
                        ':id' => $userId,
                        ':min_cost' => $tokenCost,
                    ]);
                    if ($deductStmt->rowCount() === 0) {
                        http_response_code(403);
                        echo json_encode([
                            'success' => false,
                            'code' => 'INSUFFICIENT_TOKENS',
                            'limit_type' => $isFreeChat ? 'free_chat' : 'recipe_draft',
                            'daily_limit' => $activeLimit,
                            'token_cost' => $tokenCost,
                            'tokens_remaining' => $currentBalance,
                            'can_continue_with_tokens' => false,
                            'message' => $isFreeChat
                                ? "You have no tokens remaining to continue past today's {$activeLimit}-message free chat limit. Please refill your tokens!"
                                : "You have no tokens remaining to continue past today's {$activeLimit}-draft limit. Please refill your tokens or check back tomorrow!",
                        ]);
                        return;
                    }

                    $tokensDeducted = $tokenCost;
                    $newBalStmt = $db->prepare("SELECT generation_tokens FROM users WHERE id = :id LIMIT 1");
                    $newBalStmt->execute([':id' => $userId]);
                    $updatedTokenBalance = round((float)$newBalStmt->fetchColumn(), 2);
                    $_SESSION['generation_tokens'] = $updatedTokenBalance;
                }
                }
            } catch (\Throwable $e) {
                // Non-blocking if usage count query fails
            }
        }

        $payload = ['contents' => $contents];
        if (is_array($systemInstruction) && !empty($systemInstruction)) {
            $payload['systemInstruction'] = $systemInstruction;
        }
        if ($isFreeChat) {
            $payload['generationConfig'] = [
                'maxOutputTokens' => self::FREE_CHAT_MAX_OUTPUT_TOKENS,
            ];
        }
        $adminContextBlock = $this->getActiveAdminContextPromptBlock();
        if ($adminContextBlock !== '') {
            if (!isset($payload['systemInstruction']) || !is_array($payload['systemInstruction'])) {
                $payload['systemInstruction'] = ['parts' => []];
            }
            if (!isset($payload['systemInstruction']['parts']) || !is_array($payload['systemInstruction']['parts'])) {
                $payload['systemInstruction']['parts'] = [];
            }
            $payload['systemInstruction']['parts'][] = ['text' => $adminContextBlock];
        }

        $activeModel = $isFreeChat ? $freeChatModel : self::CHAT_MODEL;
        $url = self::GEMINI_BASE . '/v1beta/models/' . $activeModel . ':generateContent';
        $res = $this->postGeminiJson($url, $payload, $apiKey, 60);

        if (!$res['ok']) {
            if ($tokensDeducted > 0 && $db) {
                try {
                    $refundStmt = $db->prepare("UPDATE users SET generation_tokens = generation_tokens + :cost WHERE id = :id");
                    $refundStmt->execute([':cost' => $tokensDeducted, ':id' => $userId]);
                    $balStmt = $db->prepare("SELECT generation_tokens FROM users WHERE id = :id LIMIT 1");
                    $balStmt->execute([':id' => $userId]);
                    $_SESSION['generation_tokens'] = round((float)$balStmt->fetchColumn(), 2);
                } catch (\Throwable $e) {
                    // Best-effort refund
                }
            }
            http_response_code($res['status']);
            $errMsg = $res['data']['error']['message'] ?? 'AI chat request failed.';
            echo json_encode(['success' => false, 'message' => $errMsg]);
            return;
        }

        $text = $res['data']['candidates'][0]['content']['parts'][0]['text'] ?? null;
        if (!is_string($text)) {
            if ($tokensDeducted > 0 && $db) {
                try {
                    $refundStmt = $db->prepare("UPDATE users SET generation_tokens = generation_tokens + :cost WHERE id = :id");
                    $refundStmt->execute([':cost' => $tokensDeducted, ':id' => $userId]);
                    $balStmt = $db->prepare("SELECT generation_tokens FROM users WHERE id = :id LIMIT 1");
                    $balStmt->execute([':id' => $userId]);
                    $_SESSION['generation_tokens'] = round((float)$balStmt->fetchColumn(), 2);
                } catch (\Throwable $e) {
                    // Best-effort refund
                }
            }
            http_response_code(502);
            echo json_encode(['success' => false, 'message' => 'Unexpected response format from AI service.']);
            return;
        }

        $usage = $res['data']['usageMetadata'] ?? [];
        $promptTokens = (int)($usage['promptTokenCount'] ?? 0);
        $outputTokens = (int)($usage['candidatesTokenCount'] ?? 0);
        $totalTokens = (int)($usage['totalTokenCount'] ?? ($promptTokens + $outputTokens));
        UsageLogService::logUsage(Database::connect(), $userId, $isRecipeDraft ? 'ai_recipe_draft' : 'ai_chat', [
            'model' => $activeModel,
            'prompt_tokens' => $promptTokens,
            'output_tokens' => $outputTokens,
            'total_tokens' => $totalTokens,
            'vault_tokens_spent' => $tokensDeducted,
            'estimated_cost_usd' => UsageLogService::estimateGeminiTextCostUsd($promptTokens, $outputTokens, $activeModel),
        ]);

        $responsePayload = ['success' => true, 'text' => $text];
        if ($updatedTokenBalance !== null) {
            $responsePayload['tokensRemaining'] = $updatedTokenBalance;
        }
        echo json_encode($responsePayload);
        } catch (\Throwable $e) {
            error_log('AiController::chat error: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'AI chat server error: ' . $e->getMessage()]);
        }
    }

    /**
     * POST /ai/image
     * Proxies recipe image generation requests to Gemini without exposing the API key.
     */
    public function generateImage(): void {
        $userId = $this->requireAuth();
        $apiKey = $this->getGeminiApiKey();

        $input = json_decode(file_get_contents('php://input'), true) ?: [];
        $prompt = trim((string)($input['prompt'] ?? ''));

        if ($prompt === '') {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Image prompt is required.']);
            return;
        }

        $noPeopleClause = 'Focus strictly on the prepared food, dishware, and tabletop styling. Strictly NO people, persons, human figures, chefs, grandmothers, grandpas, family members, hands, faces, silhouettes, or background characters — food and table setting only in the scene.';
        if (!stripos($prompt, 'no people') && !stripos($prompt, 'food only') && !stripos($prompt, 'food and table setting only')) {
            $prompt .= ' ' . $noPeopleClause;
        }

        $payload = [
            'contents' => [
                ['parts' => [['text' => $prompt]]]
            ],
            'generationConfig' => [
                'responseModalities' => ['IMAGE'],
                'imageConfig' => [
                    'aspectRatio' => '16:9',
                    'imageSize' => '1K',
                ],
            ],
        ];

        $url = self::GEMINI_BASE . '/v1beta/models/' . self::IMAGE_MODEL . ':generateContent';
        $res = $this->postGeminiJson($url, $payload, $apiKey, 90);

        if (!$res['ok']) {
            http_response_code($res['status']);
            $errMsg = $res['data']['error']['message'] ?? 'AI image generation failed.';
            echo json_encode(['success' => false, 'message' => $errMsg]);
            return;
        }

        $parts = $res['data']['candidates'][0]['content']['parts'] ?? [];
        $imageBase64 = null;
        foreach ($parts as $part) {
            if (!empty($part['inlineData']['data'])) {
                $imageBase64 = $part['inlineData']['data'];
                break;
            }
        }

        $usage = $res['data']['usageMetadata'] ?? [];
        $promptTokens = (int)($usage['promptTokenCount'] ?? 0);
        $outputTokens = (int)($usage['candidatesTokenCount'] ?? 0);
        $totalTokens = (int)($usage['totalTokenCount'] ?? ($promptTokens + $outputTokens));
        UsageLogService::logUsage(Database::connect(), $userId, 'ai_image', [
            'model' => self::IMAGE_MODEL,
            'prompt_tokens' => $promptTokens,
            'output_tokens' => $outputTokens,
            'total_tokens' => $totalTokens,
            'estimated_cost_usd' => UsageLogService::estimateGeminiImageCostUsd($promptTokens, $outputTokens),
        ]);

        echo json_encode([
            'success' => true,
            'imageBase64' => $imageBase64,
        ]);
    }

    /**
     * POST /ai/live-token
     * Mints a short-lived, single-use Gemini Live API ephemeral token so the master API key
     * never leaves the server.
     */
    public function createLiveToken(): void {
        $userId = $this->requireAuth();
        $apiKey = $this->getGeminiApiKey();

        $input = json_decode((string)file_get_contents('php://input'), true) ?: [];
        $purpose = trim((string)($input['purpose'] ?? ''));
        $confirmTokenFallback = !empty($input['confirm_token_fallback']);
        $isMealPlannerLive = ($purpose === 'meal_planner_live');

        $db = Database::connect();
        $remainingFreeMinutes = null;
        $dailyFreeMinutes = null;
        $sessionMinutes = 15;

        if ($isMealPlannerLive && empty($_SESSION['is_admin'])) {
            $privileges = \App\Services\TierPrivilegesService::getPrivileges($db);
            $userTier = \App\Services\TierPrivilegesService::getUserTier($db, (int)$userId);
            if ($userTier === 'premium' && !empty($privileges['premium_free_meal_planner'])) {
                UsageLogService::ensureSchema($db);
                $dailyFreeMinutes = (int)($privileges['premium_daily_live_meal_minutes'] ?? 15);
                $stmt = $db->prepare("
                    SELECT COUNT(*)
                    FROM api_usage_logs
                    WHERE user_id = :uid
                      AND endpoint = 'ai_live_meal_minute'
                      AND created_at >= DATE_SUB(NOW(), INTERVAL 1 DAY)
                ");
                $stmt->execute([':uid' => $userId]);
                $usedMinutes = (int)$stmt->fetchColumn();
                $remainingFreeMinutes = max(0, $dailyFreeMinutes - $usedMinutes);

                if ($remainingFreeMinutes <= 0 && !$confirmTokenFallback) {
                    $balStmt = $db->prepare("SELECT generation_tokens FROM users WHERE id = :id LIMIT 1");
                    $balStmt->execute([':id' => $userId]);
                    $currentBalance = round((float)$balStmt->fetchColumn(), 2);

                    http_response_code(429);
                    echo json_encode([
                        'success' => false,
                        'code' => 'DAILY_LIMIT_REACHED',
                        'limit_type' => 'meal_planner_live',
                        'daily_limit' => $dailyFreeMinutes,
                        'token_cost' => 0.1,
                        'tokens_remaining' => $currentBalance,
                        'can_continue_with_tokens' => ($currentBalance >= 0.1),
                        'message' => "You've reached today's {$dailyFreeMinutes}-minute free Meal Planner Live Audio allowance. You can continue at 0.10 tokens/min.",
                    ]);
                    return;
                }

                if ($remainingFreeMinutes > 0) {
                    $sessionMinutes = min(15, $remainingFreeMinutes);
                }
            }
        }

        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $expireTime = $now->modify("+{$sessionMinutes} minutes")->format('Y-m-d\TH:i:s\Z');
        $newSessionExpireTime = $now->modify('+2 minutes')->format('Y-m-d\TH:i:s\Z');

        $payload = [
            'uses' => 1,
            'expireTime' => $expireTime,
            'newSessionExpireTime' => $newSessionExpireTime,
        ];

        $url = self::GEMINI_BASE . '/v1alpha/auth_tokens';
        $res = $this->postGeminiJson($url, $payload, $apiKey, 20);

        if (!$res['ok'] || empty($res['data']['name'])) {
            http_response_code($res['status'] >= 400 ? $res['status'] : 502);
            $errMsg = $res['data']['error']['message'] ?? 'Could not initialize live audio session.';
            echo json_encode(['success' => false, 'message' => $errMsg]);
            return;
        }

        $adminContextBlock = $this->getActiveAdminContextPromptBlock();
        UsageLogService::logUsage($db, $userId, 'ai_live_token', [
            'model' => 'gemini-live',
            'estimated_cost_usd' => 0.005,
        ]);

        echo json_encode([
            'success' => true,
            'token' => $res['data']['name'],
            'expireTime' => $res['data']['expireTime'] ?? $expireTime,
            'newSessionExpireTime' => $res['data']['newSessionExpireTime'] ?? $newSessionExpireTime,
            'remainingFreeMinutes' => $remainingFreeMinutes,
            'dailyFreeMinutes' => $dailyFreeMinutes,
            'adminContext' => $adminContextBlock !== '' ? $adminContextBlock : null,
        ]);
    }

    /**
     * POST /ai/live-minute
     * Records 1 minute of free Meal Planner Live Audio usage for Premium fair-use tracking.
     */
    public function logMealPlannerLiveMinute(): void {
        $userId = $this->requireAuth();
        $db = Database::connect();
        UsageLogService::ensureSchema($db);

        UsageLogService::logUsage($db, $userId, 'ai_live_meal_minute', [
            'model' => 'gemini-live',
            'estimated_cost_usd' => 0.01,
        ]);

        $privileges = \App\Services\TierPrivilegesService::getPrivileges($db);
        $dailyLimit = (int)($privileges['premium_daily_live_meal_minutes'] ?? 15);
        $stmt = $db->prepare("
            SELECT COUNT(*)
            FROM api_usage_logs
            WHERE user_id = :uid
              AND endpoint = 'ai_live_meal_minute'
              AND created_at >= DATE_SUB(NOW(), INTERVAL 1 DAY)
        ");
        $stmt->execute([':uid' => $userId]);
        $usedMinutes = (int)$stmt->fetchColumn();
        $remainingMinutes = max(0, $dailyLimit - $usedMinutes);

        echo json_encode([
            'success' => true,
            'usedMinutes' => $usedMinutes,
            'dailyLimit' => $dailyLimit,
            'remainingMinutes' => $remainingMinutes,
        ]);
    }

    /**
     * POST /ai/google-drive-fetch
     * Safely downloads or exports a user-shared Google Drive file, Google Doc, or Google Sheet
     * so the frontend can pass it through Emma's reference document parser without CORS errors.
     */
    public function fetchGoogleDriveFile(): void {
        $this->requireAuth();

        $raw = file_get_contents('php://input');
        $body = json_decode($raw ?: '', true);
        $rawUrl = trim((string)($body['url'] ?? ''));
        $pickerFileId = trim((string)($body['fileId'] ?? $body['file_id'] ?? ''));
        $accessToken = trim((string)($body['accessToken'] ?? $body['access_token'] ?? ''));
        $pickerFileName = trim((string)($body['fileName'] ?? $body['file_name'] ?? ''));
        $pickerMimeType = strtolower(trim((string)($body['mimeType'] ?? $body['mime_type'] ?? '')));

        $useOAuthApi = ($accessToken !== '' && $pickerFileId !== '');

        if (!$useOAuthApi && $rawUrl === '') {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Please paste a Google Drive, Google Docs, or Google Sheets link.']);
            return;
        }

        $kind = 'drive';
        $fileId = null;

        if ($useOAuthApi) {
            if (!preg_match('/^[a-zA-Z0-9_-]{10,120}$/', $pickerFileId)) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Invalid Google Drive file ID.']);
                return;
            }
            $fileId = $pickerFileId;
            if ($pickerMimeType === 'application/vnd.google-apps.document') {
                $kind = 'gdoc';
            } elseif ($pickerMimeType === 'application/vnd.google-apps.spreadsheet') {
                $kind = 'gsheet';
            } else {
                $kind = 'drive';
            }
        } elseif (preg_match('#docs\.google\.com/document/d/([a-zA-Z0-9_-]{10,120})#i', $rawUrl, $m)) {
            $kind = 'gdoc';
            $fileId = $m[1];
        } elseif (preg_match('#docs\.google\.com/spreadsheets/d/([a-zA-Z0-9_-]{10,120})#i', $rawUrl, $m)) {
            $kind = 'gsheet';
            $fileId = $m[1];
        } elseif (preg_match('#(?:drive|docs)\.google\.com/(?:file/d/|open\?id=|uc\?[^\#]*id=)([a-zA-Z0-9_-]{10,120})#i', $rawUrl, $m)) {
            $kind = 'drive';
            $fileId = $m[1];
        } elseif (preg_match('#[?&]id=([a-zA-Z0-9_-]{10,120})#i', $rawUrl, $m) && str_contains(strtolower($rawUrl), 'google.com')) {
            $kind = 'drive';
            $fileId = $m[1];
        } elseif (preg_match('/^[a-zA-Z0-9_-]{20,120}$/', $rawUrl)) {
            $kind = 'drive';
            $fileId = $rawUrl;
        }

        if (!$fileId) {
            http_response_code(400);
            echo json_encode([
                'success' => false,
                'message' => 'That does not look like a valid Google Drive, Google Docs, or Google Sheets link.',
            ]);
            return;
        }

        $httpHeaders = [];
        if ($useOAuthApi) {
            if ($kind === 'gdoc') {
                $downloadUrl = "https://www.googleapis.com/drive/v3/files/{$fileId}/export?mimeType=text/plain";
            } elseif ($kind === 'gsheet') {
                $downloadUrl = "https://www.googleapis.com/drive/v3/files/{$fileId}/export?mimeType=text/csv";
            } else {
                $downloadUrl = "https://www.googleapis.com/drive/v3/files/{$fileId}?alt=media";
            }
            $httpHeaders[] = 'Authorization: Bearer ' . $accessToken;
        } elseif ($kind === 'gdoc') {
            $downloadUrl = "https://docs.google.com/document/d/{$fileId}/export?format=txt";
        } elseif ($kind === 'gsheet') {
            $downloadUrl = "https://docs.google.com/spreadsheets/d/{$fileId}/export?format=csv";
        } else {
            $downloadUrl = "https://drive.google.com/uc?export=download&id={$fileId}";
        }

        $responseHeaders = [];
        $ch = curl_init($downloadUrl);
        $curlOpts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_TIMEOUT => 25,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_USERAGENT => 'TheVeggieVault-GoogleDriveImporter/1.0',
            CURLOPT_HEADERFUNCTION => static function ($curl, string $headerLine) use (&$responseHeaders): int {
                $len = strlen($headerLine);
                $parts = explode(':', $headerLine, 2);
                if (count($parts) === 2) {
                    $name = strtolower(trim($parts[0]));
                    $val = trim($parts[1]);
                    $responseHeaders[$name] = $val;
                }
                return $len;
            },
        ];
        if (!empty($httpHeaders)) {
            $curlOpts[CURLOPT_HTTPHEADER] = $httpHeaders;
        }
        curl_setopt_array($ch, $curlOpts);

        $caBundle = $this->resolveCaBundlePath();
        if ($caBundle !== null) {
            curl_setopt($ch, CURLOPT_CAINFO, $caBundle);
        }

        $fileBytes = curl_exec($ch);
        $httpStatus = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $contentType = strtolower(trim((string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE)));
        $curlErr = curl_error($ch);
        curl_close($ch);

        if ($fileBytes === false || $httpStatus >= 400 || $httpStatus === 0) {
            http_response_code(422);
            echo json_encode([
                'success' => false,
                'message' => $curlErr
                    ? "Could not reach Google Drive: {$curlErr}"
                    : 'Could not download that file from Google Drive. Make sure link sharing is set to "Anyone with the link can view".',
            ]);
            return;
        }

        $maxBytes = 10 * 1024 * 1024; // 10 MB
        $byteLength = strlen($fileBytes);
        if ($byteLength === 0) {
            http_response_code(422);
            echo json_encode([
                'success' => false,
                'message' => 'The shared Google Drive file appears to be empty.',
            ]);
            return;
        }
        if ($byteLength > $maxBytes) {
            http_response_code(413);
            echo json_encode([
                'success' => false,
                'message' => 'Google Drive file is larger than the 10 MB maximum limit.',
            ]);
            return;
        }

        $disposition = $responseHeaders['content-disposition'] ?? '';
        $parsedFileName = '';
        if ($disposition !== '') {
            if (preg_match("/filename\\*=UTF-8''([^;\\r\\n]+)/i", $disposition, $dm)) {
                $parsedFileName = rawurldecode(trim($dm[1], "\"' "));
            } elseif (preg_match('/filename="([^"]+)"/i', $disposition, $dm)) {
                $parsedFileName = trim($dm[1]);
            } elseif (preg_match('/filename=([^;\r\n]+)/i', $disposition, $dm)) {
                $parsedFileName = trim($dm[1], "\"' ");
            }
        }

        $semiPos = strpos($contentType, ';');
        $cleanMime = $semiPos !== false ? trim(substr($contentType, 0, $semiPos)) : $contentType;

        // If Google returned an HTML sign-in / permission gate instead of a downloaded file
        if (
            $cleanMime === 'text/html'
            && $parsedFileName === ''
            && (
                str_contains($fileBytes, 'ServiceLogin')
                || str_contains($fileBytes, 'accounts.google.com')
                || str_contains($fileBytes, 'Sign in - Google Accounts')
            )
        ) {
            http_response_code(422);
            echo json_encode([
                'success' => false,
                'message' => 'This Google Drive item is restricted. In Google Drive, click Share -> set General Access to "Anyone with the link", then try again.',
            ]);
            return;
        }

        $shortId = substr($fileId, 0, 8);
        if ($parsedFileName === '' && $pickerFileName !== '') {
            $parsedFileName = basename($pickerFileName);
        }
        if ($parsedFileName === '') {
            if ($kind === 'gdoc') {
                $parsedFileName = "google-doc-{$shortId}.txt";
                $cleanMime = 'text/plain';
            } elseif ($kind === 'gsheet') {
                $parsedFileName = "google-sheet-{$shortId}.csv";
                $cleanMime = 'text/csv';
            } else {
                $mimeToExt = [
                    'application/pdf' => 'pdf',
                    'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
                    'image/jpeg' => 'jpg',
                    'image/png' => 'png',
                    'image/webp' => 'webp',
                    'text/plain' => 'txt',
                    'text/markdown' => 'md',
                    'text/csv' => 'csv',
                    'application/json' => 'json',
                ];
                $ext = $mimeToExt[$cleanMime] ?? 'txt';
                $parsedFileName = "google-drive-{$shortId}.{$ext}";
            }
        }

        if ($kind === 'gdoc' && !preg_match('/\.[a-z0-9]{2,5}$/i', $parsedFileName)) {
            $parsedFileName .= '.txt';
            $cleanMime = 'text/plain';
        } elseif ($kind === 'gsheet' && !preg_match('/\.[a-z0-9]{2,5}$/i', $parsedFileName)) {
            $parsedFileName .= '.csv';
            $cleanMime = 'text/csv';
        }

        echo json_encode([
            'success' => true,
            'fileName' => $parsedFileName,
            'mimeType' => $cleanMime ?: 'application/octet-stream',
            'size' => $byteLength,
            'base64Data' => base64_encode($fileBytes),
        ]);
    }

    /**
     * Wraps raw linear PCM bytes (16-bit signed LE mono) into a standard 44-byte WAV container.
     */
    private function wrapPcmAsWav(string $pcmBytes, int $sampleRate = 24000, int $channels = 1, int $bitsPerSample = 16): string {
        $dataSize = strlen($pcmBytes);
        $byteRate = $sampleRate * $channels * ($bitsPerSample / 8);
        $blockAlign = $channels * ($bitsPerSample / 8);

        $header = pack(
            'A4VA4A4VvvVVvvA4V',
            'RIFF',
            36 + $dataSize,
            'WAVE',
            'fmt ',
            16,
            1, // PCM format
            $channels,
            $sampleRate,
            $byteRate,
            $blockAlign,
            $bitsPerSample,
            'data',
            $dataSize
        );

        return $header . $pcmBytes;
    }

    /**
     * POST /ai/recipe-tts
     * Returns a cached WAV audio URL for a recipe section (ingredients, instructions, deep_dive),
     * generating it once via Gemini TTS and caching on disk so repeat plays are free & instant.
     */
    public function getOrGenerateRecipeTts(): void {
        @set_time_limit(90);

        try {
            if (session_status() === PHP_SESSION_NONE) {
                session_start();
            }
            $sessionUserId = !empty($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : 0;
            $isAdmin = !empty($_SESSION['is_admin']);
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }

            $data = json_decode((string)file_get_contents('php://input'), true);
            if (!is_array($data)) {
                $data = [];
            }

            $recipeId = (int)($data['recipe_id'] ?? 0);
            $section = strtolower(trim((string)($data['section'] ?? '')));
            $rawText = trim((string)($data['text'] ?? ''));

            if ($recipeId <= 0 || !in_array($section, ['ingredients', 'instructions', 'deep_dive'], true) || $rawText === '') {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Valid recipe_id, section, and text are required.']);
                return;
            }

            $db = Database::connect();
            $privileges = \App\Services\TierPrivilegesService::getPrivileges($db);
            $hasUpgradedVoice = $sessionUserId > 0
                && \App\Services\TierPrivilegesService::isUserPremiumOrAdmin($db, $sessionUserId, $isAdmin)
                && !empty($privileges['premium_upgraded_audio']);
            if (!$hasUpgradedVoice) {
                http_response_code(403);
                echo json_encode([
                    'success' => false,
                    'code' => 'PREMIUM_REQUIRED',
                    'message' => 'Upgraded Emma audio voice is a Premium Membership feature.',
                ]);
                return;
            }

            $stmt = $db->prepare('SELECT id, user_id, is_public FROM recipes WHERE id = ? LIMIT 1');
            $stmt->execute([$recipeId]);
            $recipe = $stmt->fetch(\PDO::FETCH_ASSOC);
            if (!$recipe) {
                http_response_code(404);
                echo json_encode(['success' => false, 'message' => 'Recipe not found.']);
                return;
            }

            $isDraft = empty($recipe['is_public']);
            $isOwner = $sessionUserId > 0 && (int)$recipe['user_id'] === $sessionUserId;
            if ($isDraft && !$isOwner && !$isAdmin) {
                http_response_code(403);
                echo json_encode(['success' => false, 'message' => 'Unauthorized for draft recipe audio.']);
                return;
            }

            // Normalize text and clamp to a safe TTS length so Gemini responds well within PHP time limits
            $cleanText = trim((string)preg_replace('/\s+/', ' ', $rawText));
            $cleanText = function_exists('mb_substr')
                ? mb_substr($cleanText, 0, 3000)
                : substr($cleanText, 0, 3000);
            if ($cleanText === '') {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Text is empty.']);
                return;
            }

            $hash = substr(sha1($cleanText . '|' . self::TTS_VOICE), 0, 16);
            $audioDir = __DIR__ . '/../../public/uploads/recipe-audio';
            if (!is_dir($audioDir)) {
                @mkdir($audioDir, 0755, true);
            }

            $fileName = "recipe_{$recipeId}_{$section}_{$hash}.wav";
            $fullPath = $audioDir . '/' . $fileName;
            $publicUrl = '/uploads/recipe-audio/' . $fileName;

            if (is_file($fullPath) && filesize($fullPath) > 44) {
                echo json_encode([
                    'success' => true,
                    'cached' => true,
                    'audioUrl' => $publicUrl,
                ]);
                return;
            }

            if (!is_dir($audioDir) || !is_writable($audioDir)) {
                http_response_code(500);
                echo json_encode(['success' => false, 'message' => 'Recipe audio cache directory is not writable.']);
                return;
            }

            $apiKey = $this->getGeminiApiKey();
            $prompt = "Read the following recipe {$section} aloud in a warm, natural British female voice as Emma from The Veggie Vault. Speak clearly at a comfortable cooking pace:\n\n{$cleanText}";

            $payload = [
                'contents' => [
                    [
                        'parts' => [
                            ['text' => $prompt],
                        ],
                    ],
                ],
                'generationConfig' => [
                    'responseModalities' => ['AUDIO'],
                    'speechConfig' => [
                        'voiceConfig' => [
                            'prebuiltVoiceConfig' => [
                                'voiceName' => self::TTS_VOICE,
                            ],
                        ],
                    ],
                ],
            ];

            $url = self::GEMINI_BASE . '/v1beta/models/' . self::TTS_MODEL . ':generateContent';
            $res = $this->postGeminiJson($url, $payload, $apiKey, 45);

            if (!$res['ok']) {
                http_response_code($res['status'] >= 400 ? $res['status'] : 502);
                $errMsg = $res['data']['error']['message'] ?? ($res['error'] ?? 'Gemini TTS failed to generate audio.');
                echo json_encode(['success' => false, 'message' => $errMsg]);
                return;
            }

            $inlineData = null;
            $parts = $res['data']['candidates'][0]['content']['parts'] ?? [];
            foreach ($parts as $part) {
                if (!empty($part['inlineData']['data'])) {
                    $inlineData = $part['inlineData'];
                    break;
                }
            }

            if (!$inlineData || empty($inlineData['data'])) {
                http_response_code(502);
                echo json_encode(['success' => false, 'message' => 'No audio returned by Gemini TTS.']);
                return;
            }

            $rawAudioBytes = base64_decode((string)$inlineData['data'], true);
            if ($rawAudioBytes === false || strlen($rawAudioBytes) === 0) {
                http_response_code(502);
                echo json_encode(['success' => false, 'message' => 'Failed to decode Gemini TTS audio.']);
                return;
            }

            $mimeType = strtolower((string)($inlineData['mimeType'] ?? 'audio/l16;codec=pcm;rate=24000'));
            if (strpos($mimeType, 'wav') !== false || substr($rawAudioBytes, 0, 4) === 'RIFF') {
                $wavBytes = $rawAudioBytes;
            } else {
                $sampleRate = 24000;
                if (preg_match('/rate=(\d+)/', $mimeType, $rateMatch)) {
                    $sampleRate = max(8000, min(48000, (int)$rateMatch[1]));
                }
                $wavBytes = $this->wrapPcmAsWav($rawAudioBytes, $sampleRate, 1, 16);
            }

            // Clean up any stale cached files for this recipe + section before writing the fresh one
            foreach (glob($audioDir . "/recipe_{$recipeId}_{$section}_*.wav") ?: [] as $oldFile) {
                if ($oldFile !== $fullPath) {
                    @unlink($oldFile);
                }
            }

            if (@file_put_contents($fullPath, $wavBytes) === false) {
                http_response_code(500);
                echo json_encode(['success' => false, 'message' => 'Failed to save cached recipe audio file.']);
                return;
            }

            $usage = $res['data']['usageMetadata'] ?? [];
            $promptTokens = (int)($usage['promptTokenCount'] ?? 0);
            $outputTokens = (int)($usage['candidatesTokenCount'] ?? 0);
            $totalTokens = (int)($usage['totalTokenCount'] ?? ($promptTokens + $outputTokens));
            UsageLogService::logUsage($db, $sessionUserId > 0 ? $sessionUserId : (int)$recipe['user_id'], 'ai_recipe_tts', [
                'model' => self::TTS_MODEL,
                'prompt_tokens' => $promptTokens,
                'output_tokens' => $outputTokens,
                'total_tokens' => $totalTokens,
                'estimated_cost_usd' => round(($promptTokens * 0.0000005) + ($outputTokens * 0.00001), 6),
            ]);

            echo json_encode([
                'success' => true,
                'cached' => false,
                'audioUrl' => $publicUrl,
            ]);
        } catch (\Throwable $e) {
            http_response_code(500);
            echo json_encode([
                'success' => false,
                'message' => $e->getMessage() ?: 'Unexpected error generating recipe audio.',
            ]);
        }
    }

    /**
     * POST /ai/tts
     * Generates (and caches by text hash) Emma's upgraded Gemini TTS voice for chat/listening (Premium/Admin only).
     */
    public function generateTts(): void {
        @set_time_limit(90);

        try {
            if (session_status() === PHP_SESSION_NONE) {
                session_start();
            }
            $sessionUserId = !empty($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : 0;
            $isAdmin = !empty($_SESSION['is_admin']);
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }

            if ($sessionUserId <= 0) {
                http_response_code(401);
                echo json_encode(['success' => false, 'message' => 'Authentication required.']);
                return;
            }

            $db = Database::connect();
            $privileges = \App\Services\TierPrivilegesService::getPrivileges($db);
            $hasUpgradedVoice = \App\Services\TierPrivilegesService::isUserPremiumOrAdmin($db, $sessionUserId, $isAdmin)
                && !empty($privileges['premium_upgraded_audio']);
            if (!$hasUpgradedVoice) {
                http_response_code(403);
                echo json_encode([
                    'success' => false,
                    'code' => 'PREMIUM_REQUIRED',
                    'message' => 'Upgraded Emma audio voice is a Premium Membership feature.',
                ]);
                return;
            }

            $data = json_decode((string)file_get_contents('php://input'), true);
            $rawText = trim((string)(is_array($data) ? ($data['text'] ?? '') : ''));
            $cleanText = trim((string)preg_replace('/\s+/', ' ', $rawText));
            $cleanText = function_exists('mb_substr')
                ? mb_substr($cleanText, 0, 3000)
                : substr($cleanText, 0, 3000);
            if ($cleanText === '') {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Text is required.']);
                return;
            }

            $hash = substr(sha1($cleanText . '|' . self::TTS_VOICE), 0, 20);
            $audioDir = __DIR__ . '/../../public/uploads/recipe-audio';
            if (!is_dir($audioDir)) {
                @mkdir($audioDir, 0755, true);
            }

            $fileName = "tts_{$hash}.wav";
            $fullPath = $audioDir . '/' . $fileName;
            $publicUrl = '/uploads/recipe-audio/' . $fileName;

            if (is_file($fullPath) && filesize($fullPath) > 44) {
                echo json_encode(['success' => true, 'cached' => true, 'audioUrl' => $publicUrl]);
                return;
            }

            if (!is_dir($audioDir) || !is_writable($audioDir)) {
                http_response_code(500);
                echo json_encode(['success' => false, 'message' => 'Audio cache directory is not writable.']);
                return;
            }

            $apiKey = $this->getGeminiApiKey();
            $prompt = "Read the following aloud in a warm, natural British female voice as Emma from The Veggie Vault:\n\n{$cleanText}";

            $payload = [
                'contents' => [['parts' => [['text' => $prompt]]]],
                'generationConfig' => [
                    'responseModalities' => ['AUDIO'],
                    'speechConfig' => [
                        'voiceConfig' => [
                            'prebuiltVoiceConfig' => ['voiceName' => self::TTS_VOICE],
                        ],
                    ],
                ],
            ];

            $url = self::GEMINI_BASE . '/v1beta/models/' . self::TTS_MODEL . ':generateContent';
            $res = $this->postGeminiJson($url, $payload, $apiKey, 45);
            if (!$res['ok']) {
                http_response_code($res['status'] >= 400 ? $res['status'] : 502);
                $errMsg = $res['data']['error']['message'] ?? ($res['error'] ?? 'Gemini TTS failed.');
                echo json_encode(['success' => false, 'message' => $errMsg]);
                return;
            }

            $inlineData = null;
            foreach (($res['data']['candidates'][0]['content']['parts'] ?? []) as $part) {
                if (!empty($part['inlineData']['data'])) {
                    $inlineData = $part['inlineData'];
                    break;
                }
            }
            if (!$inlineData || empty($inlineData['data'])) {
                http_response_code(502);
                echo json_encode(['success' => false, 'message' => 'No audio returned by Gemini TTS.']);
                return;
            }

            $rawAudioBytes = base64_decode((string)$inlineData['data'], true);
            if ($rawAudioBytes === false || strlen($rawAudioBytes) === 0) {
                http_response_code(502);
                echo json_encode(['success' => false, 'message' => 'Failed to decode Gemini TTS audio.']);
                return;
            }

            $mimeType = strtolower((string)($inlineData['mimeType'] ?? 'audio/l16;codec=pcm;rate=24000'));
            if (strpos($mimeType, 'wav') !== false || substr($rawAudioBytes, 0, 4) === 'RIFF') {
                $wavBytes = $rawAudioBytes;
            } else {
                $sampleRate = 24000;
                if (preg_match('/rate=(\d+)/', $mimeType, $rateMatch)) {
                    $sampleRate = max(8000, min(48000, (int)$rateMatch[1]));
                }
                $wavBytes = $this->wrapPcmAsWav($rawAudioBytes, $sampleRate, 1, 16);
            }

            if (@file_put_contents($fullPath, $wavBytes) === false) {
                http_response_code(500);
                echo json_encode(['success' => false, 'message' => 'Failed to save TTS audio file.']);
                return;
            }

            $usage = $res['data']['usageMetadata'] ?? [];
            $promptTokens = (int)($usage['promptTokenCount'] ?? 0);
            $outputTokens = (int)($usage['candidatesTokenCount'] ?? 0);
            $totalTokens = (int)($usage['totalTokenCount'] ?? ($promptTokens + $outputTokens));
            UsageLogService::logUsage($db, $sessionUserId, 'ai_tts', [
                'model' => self::TTS_MODEL,
                'prompt_tokens' => $promptTokens,
                'output_tokens' => $outputTokens,
                'total_tokens' => $totalTokens,
                'estimated_cost_usd' => round(($promptTokens * 0.0000005) + ($outputTokens * 0.00001), 6),
            ]);

            echo json_encode(['success' => true, 'cached' => false, 'audioUrl' => $publicUrl]);
        } catch (\Throwable $e) {
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => $e->getMessage() ?: 'Unexpected TTS error.']);
        }
    }
}
