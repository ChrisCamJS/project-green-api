<?php

namespace App\Services;

use App\Database;
use PDO;

class SecurityGuardService {
    private static bool $schemaChecked = false;

    public static function ensureSchema(PDO $db): void {
        if (self::$schemaChecked) {
            return;
        }
        self::$schemaChecked = true;

        try {
            $db->exec("
                CREATE TABLE IF NOT EXISTS security_alerts (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    user_id INT NULL DEFAULT NULL,
                    username VARCHAR(100) NULL DEFAULT NULL,
                    ip_address VARCHAR(64) NULL DEFAULT NULL,
                    method VARCHAR(12) NOT NULL DEFAULT 'POST',
                    endpoint VARCHAR(255) NOT NULL DEFAULT '',
                    matched_rule VARCHAR(100) NOT NULL,
                    severity VARCHAR(20) NOT NULL DEFAULT 'high',
                    payload_snippet TEXT NOT NULL,
                    auto_held TINYINT(1) NOT NULL DEFAULT 0,
                    status VARCHAR(20) NOT NULL DEFAULT 'open',
                    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    INDEX idx_sec_user (user_id),
                    INDEX idx_sec_status (status),
                    INDEX idx_sec_created (created_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            ");
        } catch (\Throwable $e) {
            error_log('SecurityGuardService schema warning: ' . $e->getMessage());
        }
    }

    /**
     * High-confidence SQLi & XSS exploit signatures designed to avoid false positives
     * on normal recipe text, cooking instructions, or markdown.
     */
    private static function matchSuspiciousPattern(string $value): ?array {
        if ($value === '' || strlen($value) < 6) {
            return null;
        }

        // Skip base64 image uploads
        if (stripos($value, 'data:image/') === 0 || stripos($value, 'data:audio/') === 0) {
            return null;
        }

        $criticalRules = [
            'Stacked SQL Command' => '/;\s*(?:DROP\s+(?:TABLE|DATABASE|INDEX)|TRUNCATE\s+TABLE|ALTER\s+TABLE|DELETE\s+FROM|INSERT\s+INTO|UPDATE\s+[a-z_][a-z0-9_]*\s+SET)\b/i',
            'UNION SELECT Injection' => '/\bUNION\s+(?:ALL\s+)?SELECT\b/i',
            'Database Schema / File Probe' => '/\b(?:INFORMATION_SCHEMA\.(?:TABLES|COLUMNS|SCHEMATA)|LOAD_FILE\s*\(|INTO\s+(?:OUTFILE|DUMPFILE)|@@(?:version|datadir|hostname))\b/i',
        ];

        foreach ($criticalRules as $rule => $regex) {
            if (preg_match($regex, $value)) {
                return ['rule' => $rule, 'severity' => 'critical'];
            }
        }

        $highRules = [
            'SQL Auth / Tautology Bypass' => '/(?:\'|")\s*(?:OR|AND)\s+(?:\d+\s*=\s*\d+|\'[^\']*\'=\'[^\']*\'|true|false)\b/i',
            'Time-Based Blind SQLi' => '/\b(?:SLEEP|BENCHMARK|PG_SLEEP)\s*\(\s*\d+/i',
            'SQL Comment Injection' => '/(?:\'|")\s*(?:--|#|\/\*)\s*(?:SELECT|UNION|DROP|OR|AND|$)/i',
            'XSS Script Injection' => '/<\s*script\b[^>]*>|<\/\s*script\s*>|\bjavascript\s*:|\bon(?:error|load)\s*=\s*["\']?[a-z_\(]/i',
        ];

        foreach ($highRules as $rule => $regex) {
            if (preg_match($regex, $value)) {
                return ['rule' => $rule, 'severity' => 'high'];
            }
        }

        return null;
    }

    private static function scanValue($val, string $path = ''): ?array {
        if (is_string($val)) {
            $match = self::matchSuspiciousPattern($val);
            if ($match !== null) {
                $snippet = trim((string)preg_replace('/\s+/', ' ', $val));
                if (function_exists('mb_substr')) {
                    $snippet = mb_substr($snippet, 0, 260, 'UTF-8');
                } else {
                    $snippet = substr($snippet, 0, 260);
                }
                $match['snippet'] = ($path !== '' ? "[{$path}] " : '') . $snippet;
                return $match;
            }
            return null;
        }

        if (is_array($val)) {
            foreach ($val as $k => $item) {
                $subPath = $path === '' ? (string)$k : "{$path}.{$k}";
                $found = self::scanValue($item, $subPath);
                if ($found !== null) {
                    return $found;
                }
            }
        }

        return null;
    }

    public static function inspectIncomingRequest(string $uri, string $method): void {
        $upperMethod = strtoupper($method);
        if ($upperMethod === 'OPTIONS') {
            return;
        }

        // Never inspect Stripe webhooks or admin review routes
        if (strpos($uri, '/payments/webhook') === 0 || strpos($uri, '/admin/') === 0) {
            return;
        }

        if (session_status() === PHP_SESSION_NONE) {
            @session_start();
        }

        if (!empty($_SESSION['is_admin'])) {
            return;
        }

        $found = self::scanValue($_GET, 'query');

        if ($found === null && !empty($_POST)) {
            $found = self::scanValue($_POST, 'post');
        }

        if ($found === null && in_array($upperMethod, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            $raw = file_get_contents('php://input');
            if ($raw !== false && $raw !== '') {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    $found = self::scanValue($decoded);
                } else {
                    $found = self::scanValue($raw, 'body');
                }
            }
        }

        if ($found === null) {
            return;
        }

        $userId = !empty($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
        $username = !empty($_SESSION['username']) ? (string)$_SESSION['username'] : null;
        $ip = trim((string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? ''));
        if (strpos($ip, ',') !== false) {
            $ip = trim(explode(',', $ip)[0]);
        }

        $autoHeld = 0;

        try {
            $db = Database::connect();
            self::ensureSchema($db);
            UsageLogService::ensureUserModerationColumns($db);

            if ($userId !== null && $userId > 0) {
                $countStmt = $db->prepare("
                    SELECT COUNT(*)
                    FROM security_alerts
                    WHERE user_id = :uid
                      AND status = 'open'
                      AND created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
                ");
                $countStmt->execute([':uid' => $userId]);
                $recentOpenCount = (int)$countStmt->fetchColumn();

                // Auto-hold on critical payload OR 3+ high-severity hits within 24h
                if ($found['severity'] === 'critical' || ($recentOpenCount + 1) >= 3) {
                    $autoHeld = 1;
                    $holdReason = 'Account placed on security hold due to suspicious input activity. Pending admin review.';
                    $db->prepare("UPDATE users SET is_suspended = 1, suspended_reason = :reason WHERE id = :uid AND is_admin = 0")
                        ->execute([':reason' => $holdReason, ':uid' => $userId]);
                }
            }

            $ins = $db->prepare("
                INSERT INTO security_alerts
                    (user_id, username, ip_address, method, endpoint, matched_rule, severity, payload_snippet, auto_held, status)
                VALUES
                    (:uid, :uname, :ip, :method, :endpoint, :rule, :sev, :snippet, :held, 'open')
            ");
            $ins->execute([
                ':uid' => $userId,
                ':uname' => $username,
                ':ip' => $ip !== '' ? substr($ip, 0, 64) : null,
                ':method' => substr($upperMethod, 0, 12),
                ':endpoint' => substr($uri, 0, 255),
                ':rule' => $found['rule'],
                ':sev' => $found['severity'],
                ':snippet' => $found['snippet'],
                ':held' => $autoHeld,
            ]);
        } catch (\Throwable $e) {
            error_log('SecurityGuardService log warning: ' . $e->getMessage());
        }

        if ($autoHeld === 1) {
            if (session_status() === PHP_SESSION_ACTIVE) {
                @session_destroy();
            }
            http_response_code(403);
            echo json_encode([
                'success' => false,
                'code' => 'SECURITY_HOLD',
                'message' => 'Your account has been placed on a security hold pending admin review.',
            ]);
            exit();
        }

        http_response_code(400);
        echo json_encode([
            'success' => false,
            'code' => 'SUSPICIOUS_INPUT',
            'message' => 'Your input contained disallowed syntax and could not be processed.',
        ]);
        exit();
    }
}
