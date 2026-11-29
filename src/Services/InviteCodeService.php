<?php

namespace App\Services;

use PDO;

class InviteCodeService {
    private static bool $schemaChecked = false;

    public static function ensureSchema(PDO $db): void {
        if (self::$schemaChecked) {
            return;
        }
        self::$schemaChecked = true;

        try {
            $cols = $db->query("SHOW COLUMNS FROM invite_codes")->fetchAll(PDO::FETCH_COLUMN);
            if (!in_array('max_uses', $cols, true)) {
                $db->exec("ALTER TABLE invite_codes ADD COLUMN max_uses INT NULL DEFAULT NULL AFTER is_active");
            }
            if (!in_array('uses_count', $cols, true)) {
                $db->exec("ALTER TABLE invite_codes ADD COLUMN uses_count INT NOT NULL DEFAULT 0 AFTER max_uses");
            }
            if (!in_array('expires_at', $cols, true)) {
                $db->exec("ALTER TABLE invite_codes ADD COLUMN expires_at DATETIME NULL DEFAULT NULL AFTER uses_count");
            }
            if (!in_array('bonus_tokens', $cols, true)) {
                $db->exec("ALTER TABLE invite_codes ADD COLUMN bonus_tokens DECIMAL(10,2) NULL DEFAULT NULL AFTER expires_at");
            }
            $db->exec("
                CREATE TABLE IF NOT EXISTS site_settings (
                    setting_key VARCHAR(64) NOT NULL PRIMARY KEY,
                    setting_value TEXT NOT NULL,
                    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            ");
            $db->exec("
                INSERT IGNORE INTO site_settings (setting_key, setting_value)
                VALUES ('default_signup_tokens', '10')
            ");
        } catch (\Throwable $e) {
            error_log('InviteCodeService schema check warning: ' . $e->getMessage());
        }
    }

    public static function getDefaultSignupTokens(PDO $db): float {
        self::ensureSchema($db);
        try {
            $stmt = $db->prepare("SELECT setting_value FROM site_settings WHERE setting_key = 'default_signup_tokens' LIMIT 1");
            $stmt->execute();
            $val = $stmt->fetchColumn();
            if ($val !== false && is_numeric($val)) {
                return max(0.0, round((float)$val, 2));
            }
        } catch (\Throwable $e) {
            error_log('getDefaultSignupTokens warning: ' . $e->getMessage());
        }
        return 10.0;
    }

    public static function setDefaultSignupTokens(PDO $db, float $tokens): void {
        self::ensureSchema($db);
        $normalized = max(0.0, round($tokens, 2));
        $stmt = $db->prepare("
            INSERT INTO site_settings (setting_key, setting_value)
            VALUES ('default_signup_tokens', :val)
            ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)
        ");
        $stmt->execute([':val' => (string)$normalized]);
    }

    public static function formatRow(array $row): array {
        $id = (int)($row['id'] ?? 0);
        $code = (string)($row['code'] ?? '');
        $isActive = (int)($row['is_active'] ?? 0) === 1 ? 1 : 0;
        $maxUses = ($row['max_uses'] !== null && $row['max_uses'] !== '')
            ? (int)$row['max_uses']
            : null;
        $usesCount = (int)($row['uses_count'] ?? 0);
        $expiresAt = !empty($row['expires_at']) ? (string)$row['expires_at'] : null;
        $createdAt = (string)($row['created_at'] ?? '');

        $expiresTimestamp = $expiresAt !== null ? strtotime($expiresAt) : false;
        $isExpired = $expiresTimestamp !== false && $expiresTimestamp <= time();
        $isExhausted = $maxUses !== null && $usesCount >= $maxUses;
        $remainingUses = $maxUses !== null ? max(0, $maxUses - $usesCount) : null;

        if ($isExhausted) {
            $effectiveStatus = 'exhausted';
        } elseif ($isExpired) {
            $effectiveStatus = 'expired';
        } elseif ($isActive !== 1) {
            $effectiveStatus = 'revoked';
        } else {
            $effectiveStatus = 'active';
        }

        return [
            'id' => $id,
            'code' => $code,
            'is_active' => $isActive,
            'max_uses' => $maxUses,
            'uses_count' => $usesCount,
            'expires_at' => $expiresAt,
            'bonus_tokens' => ($row['bonus_tokens'] !== null && $row['bonus_tokens'] !== '') ? (float)$row['bonus_tokens'] : null,
            'created_at' => $createdAt,
            'is_expired' => $isExpired,
            'is_exhausted' => $isExhausted,
            'remaining_uses' => $remainingUses,
            'effective_status' => $effectiveStatus,
        ];
    }
}
