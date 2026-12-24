<?php

namespace App\Services;

use PDO;

class TierPrivilegesService {
    private static bool $schemaChecked = false;

    public static function getDefaults(): array {
        return [
            'premium_monthly_price_cents' => 699,
            'premium_monthly_tokens' => 20,
            'premium_unlimited_chat' => true,
            'premium_daily_chat_limit' => 20,
            'premium_daily_draft_limit' => 30,
            'premium_free_meal_planner' => true,
            'premium_daily_live_meal_minutes' => 15,
            'premium_upgraded_audio' => true,
            'basic_daily_chat_limit' => 20,
            'basic_daily_draft_limit' => 10,
            'basic_daily_ingredient_check_limit' => 5,
            'basic_can_create_stories' => false,
            'basic_can_create_variants' => false,
        ];
    }

    public static function ensureSchema(PDO $db): void {
        if (self::$schemaChecked) {
            return;
        }
        self::$schemaChecked = true;

        InviteCodeService::ensureSchema($db);

        try {
            $db->exec("
                INSERT IGNORE INTO site_settings (setting_key, setting_value)
                VALUES
                    ('premium_monthly_tokens', '20'),
                    ('premium_unlimited_chat', '1'),
                    ('premium_daily_chat_limit', '20'),
                    ('premium_daily_draft_limit', '30'),
                    ('premium_free_meal_planner', '1'),
                    ('premium_daily_live_meal_minutes', '15'),
                    ('premium_upgraded_audio', '1'),
                    ('basic_can_create_stories', '0'),
                    ('basic_can_create_variants', '0')
            ");
        } catch (\Throwable $e) {
            error_log('TierPrivilegesService schema check warning: ' . $e->getMessage());
        }
    }

    public static function getPrivileges(PDO $db): array {
        self::ensureSchema($db);
        $defaults = self::getDefaults();

        $keys = [
            'premium_monthly_tokens',
            'premium_unlimited_chat',
            'premium_daily_chat_limit',
            'premium_daily_draft_limit',
            'premium_free_meal_planner',
            'premium_daily_live_meal_minutes',
            'premium_upgraded_audio',
            'daily_free_chat_limit',
            'daily_free_draft_limit',
            'daily_free_ingredient_checks_limit',
            'basic_can_create_stories',
            'basic_can_create_variants',
        ];

        try {
            $placeholders = implode(',', array_fill(0, count($keys), '?'));
            $stmt = $db->prepare("SELECT setting_key, setting_value FROM site_settings WHERE setting_key IN ({$placeholders})");
            $stmt->execute($keys);
            $rows = $stmt->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];

            $toBool = static function ($val, bool $fallback): bool {
                if ($val === null || $val === '') return $fallback;
                return in_array(strtolower((string)$val), ['1', 'true', 'yes', 'on'], true);
            };
            $toInt = static function ($val, int $fallback, int $min = 0, int $max = 10000): int {
                if ($val === null || !is_numeric($val)) return $fallback;
                return max($min, min($max, (int)$val));
            };

            return [
                'premium_monthly_price_cents' => $defaults['premium_monthly_price_cents'],
                'premium_monthly_tokens' => $toInt($rows['premium_monthly_tokens'] ?? null, $defaults['premium_monthly_tokens'], 0, 10000),
                'premium_unlimited_chat' => $toBool($rows['premium_unlimited_chat'] ?? null, $defaults['premium_unlimited_chat']),
                'premium_daily_chat_limit' => $toInt($rows['premium_daily_chat_limit'] ?? null, $defaults['premium_daily_chat_limit']),
                'premium_daily_draft_limit' => $toInt($rows['premium_daily_draft_limit'] ?? null, $defaults['premium_daily_draft_limit']),
                'premium_free_meal_planner' => $toBool($rows['premium_free_meal_planner'] ?? null, $defaults['premium_free_meal_planner']),
                'premium_daily_live_meal_minutes' => $toInt($rows['premium_daily_live_meal_minutes'] ?? null, $defaults['premium_daily_live_meal_minutes']),
                'premium_upgraded_audio' => $toBool($rows['premium_upgraded_audio'] ?? null, $defaults['premium_upgraded_audio']),
                'basic_daily_chat_limit' => $toInt($rows['daily_free_chat_limit'] ?? null, $defaults['basic_daily_chat_limit']),
                'basic_daily_draft_limit' => $toInt($rows['daily_free_draft_limit'] ?? null, $defaults['basic_daily_draft_limit']),
                'basic_daily_ingredient_check_limit' => $toInt($rows['daily_free_ingredient_checks_limit'] ?? null, $defaults['basic_daily_ingredient_check_limit']),
                'basic_can_create_stories' => $toBool($rows['basic_can_create_stories'] ?? null, $defaults['basic_can_create_stories']),
                'basic_can_create_variants' => $toBool($rows['basic_can_create_variants'] ?? null, $defaults['basic_can_create_variants']),
            ];
        } catch (\Throwable $e) {
            error_log('TierPrivilegesService::getPrivileges warning: ' . $e->getMessage());
            return $defaults;
        }
    }

    public static function savePrivileges(PDO $db, array $input): array {
        self::ensureSchema($db);
        $current = self::getPrivileges($db);

        $next = [
            'premium_monthly_tokens' => isset($input['premium_monthly_tokens']) ? max(0, min(10000, (int)$input['premium_monthly_tokens'])) : $current['premium_monthly_tokens'],
            'premium_unlimited_chat' => array_key_exists('premium_unlimited_chat', $input) ? (bool)$input['premium_unlimited_chat'] : $current['premium_unlimited_chat'],
            'premium_daily_chat_limit' => isset($input['premium_daily_chat_limit']) ? max(0, min(10000, (int)$input['premium_daily_chat_limit'])) : $current['premium_daily_chat_limit'],
            'premium_daily_draft_limit' => isset($input['premium_daily_draft_limit']) ? max(0, min(10000, (int)$input['premium_daily_draft_limit'])) : $current['premium_daily_draft_limit'],
            'premium_free_meal_planner' => array_key_exists('premium_free_meal_planner', $input) ? (bool)$input['premium_free_meal_planner'] : $current['premium_free_meal_planner'],
            'premium_daily_live_meal_minutes' => isset($input['premium_daily_live_meal_minutes']) ? max(0, min(1440, (int)$input['premium_daily_live_meal_minutes'])) : $current['premium_daily_live_meal_minutes'],
            'premium_upgraded_audio' => array_key_exists('premium_upgraded_audio', $input) ? (bool)$input['premium_upgraded_audio'] : $current['premium_upgraded_audio'],
            'basic_daily_chat_limit' => isset($input['basic_daily_chat_limit']) ? max(0, min(10000, (int)$input['basic_daily_chat_limit'])) : $current['basic_daily_chat_limit'],
            'basic_daily_draft_limit' => isset($input['basic_daily_draft_limit']) ? max(0, min(10000, (int)$input['basic_daily_draft_limit'])) : $current['basic_daily_draft_limit'],
            'basic_can_create_stories' => array_key_exists('basic_can_create_stories', $input) ? (bool)$input['basic_can_create_stories'] : $current['basic_can_create_stories'],
            'basic_can_create_variants' => array_key_exists('basic_can_create_variants', $input) ? (bool)$input['basic_can_create_variants'] : $current['basic_can_create_variants'],
        ];

        $map = [
            'premium_monthly_tokens' => (string)$next['premium_monthly_tokens'],
            'premium_unlimited_chat' => $next['premium_unlimited_chat'] ? '1' : '0',
            'premium_daily_chat_limit' => (string)$next['premium_daily_chat_limit'],
            'premium_daily_draft_limit' => (string)$next['premium_daily_draft_limit'],
            'premium_free_meal_planner' => $next['premium_free_meal_planner'] ? '1' : '0',
            'premium_daily_live_meal_minutes' => (string)$next['premium_daily_live_meal_minutes'],
            'premium_upgraded_audio' => $next['premium_upgraded_audio'] ? '1' : '0',
            'daily_free_chat_limit' => (string)$next['basic_daily_chat_limit'],
            'daily_free_draft_limit' => (string)$next['basic_daily_draft_limit'],
            'basic_can_create_stories' => $next['basic_can_create_stories'] ? '1' : '0',
            'basic_can_create_variants' => $next['basic_can_create_variants'] ? '1' : '0',
        ];

        $stmt = $db->prepare("
            INSERT INTO site_settings (setting_key, setting_value)
            VALUES (:key, :val)
            ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)
        ");
        foreach ($map as $key => $val) {
            $stmt->execute([':key' => $key, ':val' => $val]);
        }

        return self::getPrivileges($db);
    }

    public static function ensureUserSubscriptionColumns(PDO $db): void {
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
            error_log('TierPrivilegesService::ensureUserSubscriptionColumns warning: ' . $e->getMessage());
        }
    }

    public static function getUserTier(PDO $db, int $userId): string {
        if ($userId <= 0) {
            return 'basic';
        }
        try {
            $stmt = $db->prepare("
                SELECT account_tier, is_admin, subscription_status, subscription_current_period_end
                FROM users
                WHERE id = :id
                LIMIT 1
            ");
            $stmt->execute([':id' => $userId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                return 'basic';
            }
            if (!empty($row['is_admin'])) {
                return 'premium';
            }

            $tier = strtolower(trim((string)($row['account_tier'] ?? 'basic')));
            if ($tier === 'premium') {
                $subStatus = strtolower(trim((string)($row['subscription_status'] ?? '')));
                $periodEnd = $row['subscription_current_period_end'] ?? null;
                if ($subStatus === 'gifted' && !empty($periodEnd)) {
                    $endTs = strtotime((string)$periodEnd);
                    if ($endTs !== false && $endTs < time()) {
                        $db->prepare("UPDATE users SET account_tier = 'basic', subscription_status = 'expired' WHERE id = :id")
                            ->execute([':id' => $userId]);
                        return 'basic';
                    }
                }
                return 'premium';
            }

            return 'basic';
        } catch (\Throwable $e) {
            return 'basic';
        }
    }

    public static function isUserPremiumOrAdmin(PDO $db, int $userId, bool $isAdmin = false): bool {
        if ($isAdmin) {
            return true;
        }
        return self::getUserTier($db, $userId) === 'premium';
    }
}
