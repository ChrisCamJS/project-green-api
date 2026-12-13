<?php
namespace App\Services;

use PDO;

/**
 * Pure-PHP Web Push service implementing VAPID (RFC 8292) and AES-128-GCM payload
 * encryption (RFC 8291) using PHP's built-in OpenSSL & cURL extensions.
 */
class WebPushService {
    public static function ensureSchema(PDO $db): void {
        $db->exec("
            CREATE TABLE IF NOT EXISTS app_settings (
                setting_key VARCHAR(100) PRIMARY KEY,
                setting_value TEXT NOT NULL,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $db->exec("
            CREATE TABLE IF NOT EXISTS push_subscriptions (
                id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                endpoint VARCHAR(1024) NOT NULL,
                endpoint_hash CHAR(64) NOT NULL UNIQUE,
                p256dh VARCHAR(255) NOT NULL,
                auth_secret VARCHAR(255) NOT NULL,
                user_agent VARCHAR(255) DEFAULT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_push_user (user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    }

    /**
     * Returns ['publicKey' => base64url, 'privatePem' => string], generating and persisting
     * a P-256 VAPID keypair in app_settings on first run if not configured in .env.
     */
    public static function getOrCreateVapidKeys(PDO $db): array {
        self::ensureSchema($db);

        $stmt = $db->prepare("SELECT setting_key, setting_value FROM app_settings WHERE setting_key IN ('vapid_public_key', 'vapid_private_pem')");
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];

        if (!empty($rows['vapid_public_key']) && !empty($rows['vapid_private_pem'])) {
            return [
                'publicKey' => (string)$rows['vapid_public_key'],
                'privatePem' => (string)$rows['vapid_private_pem'],
            ];
        }

        $pkey = openssl_pkey_new([
            'curve_name' => 'prime256v1',
            'private_key_type' => OPENSSL_KEYTYPE_EC,
        ]);
        if (!$pkey) {
            throw new \RuntimeException('Failed to generate VAPID EC P-256 keypair.');
        }

        $details = openssl_pkey_get_details($pkey);
        $x = str_pad((string)($details['ec']['x'] ?? ''), 32, "\x00", STR_PAD_LEFT);
        $y = str_pad((string)($details['ec']['y'] ?? ''), 32, "\x00", STR_PAD_LEFT);
        $publicKeyB64 = self::base64UrlEncode("\x04" . $x . $y);

        $privatePem = '';
        openssl_pkey_export($pkey, $privatePem);

        $upsert = $db->prepare("
            INSERT INTO app_settings (setting_key, setting_value)
            VALUES (:k, :v)
            ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)
        ");
        $upsert->execute([':k' => 'vapid_public_key', ':v' => $publicKeyB64]);
        $upsert->execute([':k' => 'vapid_private_pem', ':v' => $privatePem]);

        return [
            'publicKey' => $publicKeyB64,
            'privatePem' => $privatePem,
        ];
    }

    /**
     * Best-effort push notification helper safe to call inside notification flows.
     */
    public static function notifyUserBestEffort(
        PDO $db,
        int $userId,
        string $title,
        string $body,
        string $url = '/'
    ): void {
        if ($userId <= 0 || !function_exists('curl_init') || !extension_loaded('openssl')) {
            return;
        }
        try {
            self::sendToUser($db, $userId, [
                'title' => $title,
                'body' => $body,
                'url' => $url,
                'icon' => '/pwa-192x192.png',
                'badge' => '/pwa-badge-96x96.png',
            ]);
        } catch (\Throwable $e) {
            error_log('WebPush skipped: ' . $e->getMessage());
        }
    }

    /**
     * Sends an encrypted Web Push notification to all active subscriptions for a user.
     *
     * @return array{sent: int, failed: int}
     */
    public static function sendToUser(PDO $db, int $userId, array $payload): array {
        self::ensureSchema($db);
        $stmt = $db->prepare("SELECT id, endpoint, p256dh, auth_secret FROM push_subscriptions WHERE user_id = ?");
        $stmt->execute([$userId]);
        $subs = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        if (empty($subs)) {
            return ['sent' => 0, 'failed' => 0];
        }

        $vapid = self::getOrCreateVapidKeys($db);
        $jsonPayload = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $sent = 0;
        $failed = 0;

        foreach ($subs as $sub) {
            $endpoint = (string)$sub['endpoint'];
            $userPublic = self::base64UrlDecode((string)$sub['p256dh']);
            $userAuth = self::base64UrlDecode((string)$sub['auth_secret']);

            if (strlen($userPublic) !== 65 || strlen($userAuth) < 16) {
                $failed++;
                continue;
            }

            $encrypted = self::encryptPayload($jsonPayload, $userPublic, $userAuth);
            if ($encrypted === null) {
                $failed++;
                continue;
            }

            $parsed = parse_url($endpoint);
            $aud = ($parsed['scheme'] ?? 'https') . '://' . ($parsed['host'] ?? '');
            $jwt = self::createVapidJwt($aud, 'mailto:chris@theveggievault.com', $vapid['privatePem']);

            $ch = curl_init($endpoint);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $encrypted,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 5,
                CURLOPT_HTTPHEADER => [
                    'Content-Type: application/octet-stream',
                    'Content-Encoding: aes128gcm',
                    'TTL: 86400',
                    'Urgency: normal',
                    'Authorization: vapid t=' . $jwt . ', k=' . $vapid['publicKey'],
                ],
            ]);
            curl_exec($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($status >= 200 && $status < 300) {
                $sent++;
            } else {
                $failed++;
                if ($status === 404 || $status === 410) {
                    $del = $db->prepare("DELETE FROM push_subscriptions WHERE id = ?");
                    $del->execute([(int)$sub['id']]);
                }
            }
        }

        return ['sent' => $sent, 'failed' => $failed];
    }

    /**
     * Encrypts payload per RFC 8291 (aes128gcm).
     */
    private static function encryptPayload(string $plaintext, string $uaPublicBin, string $authSecretBin): ?string {
        $localKey = openssl_pkey_new([
            'curve_name' => 'prime256v1',
            'private_key_type' => OPENSSL_KEYTYPE_EC,
        ]);
        if (!$localKey) {
            return null;
        }
        $localDetails = openssl_pkey_get_details($localKey);
        $asPublicBin = "\x04"
            . str_pad((string)$localDetails['ec']['x'], 32, "\x00", STR_PAD_LEFT)
            . str_pad((string)$localDetails['ec']['y'], 32, "\x00", STR_PAD_LEFT);

        $uaPublicPem = self::rawP256PointToPem($uaPublicBin);
        $uaKey = openssl_pkey_get_public($uaPublicPem);
        if (!$uaKey) {
            return null;
        }

        $sharedSecret = openssl_pkey_derive($uaKey, $localKey, 32);
        if ($sharedSecret === false || strlen($sharedSecret) !== 32) {
            return null;
        }

        $ikmInfo = "WebPush: info\x00" . $uaPublicBin . $asPublicBin;
        $prkKey = hash_hmac('sha256', $sharedSecret, $authSecretBin, true);
        $ikm = self::hkdfExpand($prkKey, $ikmInfo, 32);

        $salt = random_bytes(16);
        $prk = hash_hmac('sha256', $ikm, $salt, true);
        $cek = self::hkdfExpand($prk, "Content-Encoding: aes128gcm\x00", 16);
        $nonce = self::hkdfExpand($prk, "Content-Encoding: nonce\x00", 12);

        $padded = $plaintext . "\x02";
        $tag = '';
        $ciphertext = openssl_encrypt($padded, 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
        if ($ciphertext === false) {
            return null;
        }

        $header = $salt . pack('N', 4096) . chr(strlen($asPublicBin)) . $asPublicBin;
        return $header . $ciphertext . $tag;
    }

    private static function createVapidJwt(string $aud, string $sub, string $privatePem): string {
        $header = self::base64UrlEncode(json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
        $payload = self::base64UrlEncode(json_encode([
            'aud' => $aud,
            'exp' => time() + 43200,
            'sub' => $sub,
        ]));
        $signingInput = $header . '.' . $payload;
        $derSig = '';
        openssl_sign($signingInput, $derSig, $privatePem, OPENSSL_ALGO_SHA256);
        $rawSig = self::derToRawEcdsa($derSig);
        return $signingInput . '.' . self::base64UrlEncode($rawSig);
    }

    private static function rawP256PointToPem(string $point65): string {
        $spki = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $point65;
        return "-----BEGIN PUBLIC KEY-----\n"
            . chunk_split(base64_encode($spki), 64, "\n")
            . "-----END PUBLIC KEY-----\n";
    }

    private static function hkdfExpand(string $prk, string $info, int $length): string {
        $t = '';
        $okm = '';
        $counter = 1;
        while (strlen($okm) < $length) {
            $t = hash_hmac('sha256', $t . $info . chr($counter), $prk, true);
            $okm .= $t;
            $counter++;
        }
        return substr($okm, 0, $length);
    }

    private static function derToRawEcdsa(string $der): string {
        $offset = 2;
        if (ord($der[1]) & 0x80) {
            $offset += (ord($der[1]) & 0x7f);
        }
        $offset++; // 0x02
        $rLen = ord($der[$offset++]);
        $r = substr($der, $offset, $rLen);
        $offset += $rLen;
        $offset++; // 0x02
        $sLen = ord($der[$offset++]);
        $s = substr($der, $offset, $sLen);

        $r = str_pad(ltrim($r, "\x00"), 32, "\x00", STR_PAD_LEFT);
        $s = str_pad(ltrim($s, "\x00"), 32, "\x00", STR_PAD_LEFT);
        return substr($r, -32) . substr($s, -32);
    }

    public static function base64UrlEncode(string $bin): string {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    public static function base64UrlDecode(string $b64): string {
        $pad = strlen($b64) % 4;
        if ($pad > 0) {
            $b64 .= str_repeat('=', 4 - $pad);
        }
        $decoded = base64_decode(strtr($b64, '-_', '+/'), true);
        return $decoded === false ? '' : $decoded;
    }
}
