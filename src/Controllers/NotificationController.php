<?php
namespace App\Controllers;

use App\Database;
use App\Services\StoryService;
use App\Services\WebPushService;

class NotificationController {

    private function requireAuthUserId() {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $userId = $_SESSION['user_id'] ?? null;
        if (!$userId) {
            http_response_code(401);
            echo json_encode(["error" => "Authentication required"]);
            exit;
        }
        return (int)$userId;
    }

    public function getNotifications() {
        $userId = $this->requireAuthUserId();
        $db = Database::connect();
        StoryService::ensureSchema($db);

        // Sync achievements on notification fetch so any newly unlocked milestone
        // immediately generates an achievement notification across all activity types.
        try {
            AchievementController::syncAndFetch($db, $userId);
        } catch (\Throwable $e) {
            // Non-fatal
        }

        $stmt = $db->prepare("
            SELECT
                n.id,
                n.user_id,
                n.actor_user_id,
                n.actor_username,
                n.recipe_id,
                n.comment_id,
                n.story_slug,
                n.type,
                n.message,
                n.is_read,
                n.created_at,
                r.title AS recipe_title
            FROM notifications n
            LEFT JOIN recipes r ON n.recipe_id = r.id
            WHERE n.user_id = :uid
            ORDER BY n.created_at DESC, n.id DESC
            LIMIT 40
        ");
        $stmt->execute([':uid' => $userId]);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        foreach ($rows as &$row) {
            $row['id'] = (int)$row['id'];
            $row['recipe_id'] = (int)$row['recipe_id'];
            $row['comment_id'] = $row['comment_id'] !== null ? (int)$row['comment_id'] : null;
            $row['is_read'] = (int)$row['is_read'];
        }

        $countStmt = $db->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = :uid AND is_read = 0");
        $countStmt->execute([':uid' => $userId]);
        $unreadCount = (int)$countStmt->fetchColumn();

        echo json_encode([
            "notifications" => $rows,
            "unread_count" => $unreadCount
        ]);
    }

    public function markRead() {
        $userId = $this->requireAuthUserId();
        $data = json_decode(file_get_contents("php://input"), true) ?? [];
        $db = Database::connect();

        if (!empty($data['all'])) {
            $stmt = $db->prepare("UPDATE notifications SET is_read = 1 WHERE user_id = :uid AND is_read = 0");
            $stmt->execute([':uid' => $userId]);
        } elseif (!empty($data['id'])) {
            $stmt = $db->prepare("UPDATE notifications SET is_read = 1 WHERE id = :id AND user_id = :uid");
            $stmt->execute([':id' => (int)$data['id'], ':uid' => $userId]);
        } else {
            http_response_code(400);
            echo json_encode(["error" => "Missing notification id or all flag"]);
            return;
        }

        $countStmt = $db->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = :uid AND is_read = 0");
        $countStmt->execute([':uid' => $userId]);
        $unreadCount = (int)$countStmt->fetchColumn();

        echo json_encode([
            "success" => true,
            "unread_count" => $unreadCount
        ]);
    }

    public function deleteNotification() {
        $userId = $this->requireAuthUserId();
        $db = Database::connect();

        if (!empty($_GET['all'])) {
            $stmt = $db->prepare("DELETE FROM notifications WHERE user_id = :uid");
            $stmt->execute([':uid' => $userId]);
        } elseif (!empty($_GET['id'])) {
            $stmt = $db->prepare("DELETE FROM notifications WHERE id = :id AND user_id = :uid");
            $stmt->execute([':id' => (int)$_GET['id'], ':uid' => $userId]);
        } else {
            http_response_code(400);
            echo json_encode(["error" => "Missing notification id or all flag"]);
            return;
        }

        echo json_encode(["success" => true]);
    }

    public function getPushKey() {
        $userId = $this->requireAuthUserId();
        $db = Database::connect();
        try {
            $keys = WebPushService::getOrCreateVapidKeys($db);
            $stmt = $db->prepare("SELECT COUNT(*) FROM push_subscriptions WHERE user_id = ?");
            $stmt->execute([$userId]);
            $count = (int)$stmt->fetchColumn();
            echo json_encode([
                "success" => true,
                "publicKey" => $keys['publicKey'],
                "subscriptionCount" => $count,
            ]);
        } catch (\Throwable $e) {
            http_response_code(500);
            echo json_encode(["success" => false, "message" => "Push setup unavailable: " . $e->getMessage()]);
        }
    }

    public function subscribePush() {
        $userId = $this->requireAuthUserId();
        $data = json_decode(file_get_contents("php://input"), true) ?? [];
        $endpoint = trim((string)($data['endpoint'] ?? ''));
        $p256dh = trim((string)($data['keys']['p256dh'] ?? ''));
        $authSecret = trim((string)($data['keys']['auth'] ?? ''));

        if ($endpoint === '' || !preg_match('#^https://#i', $endpoint) || $p256dh === '' || $authSecret === '') {
            http_response_code(400);
            echo json_encode(["success" => false, "message" => "Invalid push subscription payload."]);
            return;
        }

        $db = Database::connect();
        WebPushService::ensureSchema($db);
        $hash = hash('sha256', $endpoint);
        $ua = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);

        $stmt = $db->prepare("
            INSERT INTO push_subscriptions (user_id, endpoint, endpoint_hash, p256dh, auth_secret, user_agent)
            VALUES (:uid, :ep, :eh, :p256, :auth, :ua)
            ON DUPLICATE KEY UPDATE
                user_id = VALUES(user_id),
                endpoint = VALUES(endpoint),
                p256dh = VALUES(p256dh),
                auth_secret = VALUES(auth_secret),
                user_agent = VALUES(user_agent)
        ");
        $stmt->execute([
            ':uid' => $userId,
            ':ep' => substr($endpoint, 0, 1024),
            ':eh' => $hash,
            ':p256' => $p256dh,
            ':auth' => $authSecret,
            ':ua' => $ua,
        ]);

        echo json_encode(["success" => true, "message" => "Push notifications enabled on this device!"]);
    }

    public function unsubscribePush() {
        $userId = $this->requireAuthUserId();
        $data = json_decode(file_get_contents("php://input"), true) ?? [];
        $endpoint = trim((string)($data['endpoint'] ?? ''));

        $db = Database::connect();
        WebPushService::ensureSchema($db);
        if ($endpoint !== '') {
            $stmt = $db->prepare("DELETE FROM push_subscriptions WHERE user_id = ? AND endpoint_hash = ?");
            $stmt->execute([$userId, hash('sha256', $endpoint)]);
        } else {
            $stmt = $db->prepare("DELETE FROM push_subscriptions WHERE user_id = ?");
            $stmt->execute([$userId]);
        }

        echo json_encode(["success" => true, "message" => "Push notifications disabled."]);
    }

    public function sendTestPush() {
        $userId = $this->requireAuthUserId();
        $db = Database::connect();
        $res = WebPushService::sendToUser($db, $userId, [
            'title' => 'The Veggie Vault 🌱',
            'body' => 'Push notifications are active on your device!',
            'url' => '/profile',
            'icon' => '/pwa-192x192.png',
            'badge' => '/pwa-badge-96x96.png',
        ]);
        echo json_encode([
            "success" => $res['sent'] > 0,
            "sent" => $res['sent'],
            "failed" => $res['failed'],
            "message" => $res['sent'] > 0
                ? "Test notification sent!"
                : "No active push subscription delivered.",
        ]);
    }
}
