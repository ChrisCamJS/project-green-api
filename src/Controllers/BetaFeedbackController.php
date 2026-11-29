<?php

namespace App\Controllers;

use App\Database;
use PDO;

class BetaFeedbackController
{
    private PDO $db;

    public function __construct()
    {
        $this->db = Database::connect();
        $this->ensureSchema();
    }

    private function ensureSchema(): void
    {
        $this->db->exec("
            CREATE TABLE IF NOT EXISTS site_settings (
                setting_key VARCHAR(64) NOT NULL PRIMARY KEY,
                setting_value TEXT NOT NULL,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");

        $this->db->exec("
            INSERT IGNORE INTO site_settings (setting_key, setting_value)
            VALUES ('beta_tracker_enabled', '1')
        ");

        $this->db->exec("
            CREATE TABLE IF NOT EXISTS beta_feedback (
                id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NULL DEFAULT NULL,
                username VARCHAR(100) NULL DEFAULT NULL,
                email VARCHAR(255) NULL DEFAULT NULL,
                category VARCHAR(50) NOT NULL DEFAULT 'bug',
                title VARCHAR(200) NOT NULL,
                description TEXT NOT NULL,
                page_url VARCHAR(500) NULL DEFAULT NULL,
                viewport VARCHAR(64) NULL DEFAULT NULL,
                user_agent VARCHAR(255) NULL DEFAULT NULL,
                screenshots_json TEXT NULL DEFAULT NULL,
                status VARCHAR(32) NOT NULL DEFAULT 'open',
                admin_notes TEXT NULL DEFAULT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_beta_feedback_status (status),
                INDEX idx_beta_feedback_created (created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    }

    private function getSessionUser(): ?array
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $userId = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : 0;
        if ($userId <= 0) {
            return null;
        }
        $stmt = $this->db->prepare("SELECT id, username, email, is_admin FROM users WHERE id = ? LIMIT 1");
        $stmt->execute([$userId]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        return $user ?: null;
    }

    private function requireAdmin(): ?array
    {
        $user = $this->getSessionUser();
        if (!$user || empty($user['is_admin'])) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Admin access required.']);
            return null;
        }
        return $user;
    }

    private function isBetaTrackerEnabled(): bool
    {
        $stmt = $this->db->prepare("SELECT setting_value FROM site_settings WHERE setting_key = 'beta_tracker_enabled' LIMIT 1");
        $stmt->execute();
        $val = $stmt->fetchColumn();
        return $val === false ? true : ($val === '1' || $val === 'true');
    }

    public function getStatus(): void
    {
        header('Content-Type: application/json');
        echo json_encode([
            'success' => true,
            'beta_tracker_enabled' => $this->isBetaTrackerEnabled(),
        ]);
    }

    public function submit(): void
    {
        header('Content-Type: application/json');
        $raw = file_get_contents('php://input');
        $data = json_decode($raw ?: '{}', true) ?: [];

        $category = trim((string)($data['category'] ?? 'bug'));
        $allowedCategories = ['bug', 'ui', 'feature', 'recipe_emma', 'other'];
        if (!in_array($category, $allowedCategories, true)) {
            $category = 'bug';
        }

        $title = trim((string)($data['title'] ?? ''));
        $description = trim((string)($data['description'] ?? ''));
        $pageUrl = trim((string)($data['page_url'] ?? ''));
        $viewport = trim((string)($data['viewport'] ?? ''));
        $userAgent = substr(trim((string)($_SERVER['HTTP_USER_AGENT'] ?? '')), 0, 255);

        if ($title === '' || $description === '') {
            http_response_code(400);
            echo json_encode([
                'success' => false,
                'message' => 'Please enter both a short summary and details for your feedback.',
            ]);
            return;
        }

        $user = $this->getSessionUser();
        $savedScreenshots = [];
        $rawScreenshots = $data['screenshots_base64'] ?? [];
        if (is_array($rawScreenshots) && count($rawScreenshots) > 0) {
            $uploadDir = __DIR__ . '/../../public/images/feedback/';
            if (!is_dir($uploadDir)) {
                mkdir($uploadDir, 0755, true);
            }

            $mimeToExt = [
                'image/jpeg' => 'jpg',
                'image/png' => 'png',
                'image/webp' => 'webp',
                'image/gif' => 'gif',
            ];

            $slice = array_slice($rawScreenshots, 0, 3);
            foreach ($slice as $idx => $base64Image) {
                if (!is_string($base64Image) || strpos($base64Image, 'data:image') !== 0) {
                    continue;
                }
                $parts = explode(',', $base64Image, 2);
                $decoded = base64_decode($parts[1] ?? '', true);
                if ($decoded === false || strlen($decoded) === 0 || strlen($decoded) > 8 * 1024 * 1024) {
                    continue;
                }
                $imgInfo = @getimagesizefromstring($decoded);
                $mime = $imgInfo['mime'] ?? '';
                if ($imgInfo === false || !isset($mimeToExt[$mime])) {
                    continue;
                }
                $ext = $mimeToExt[$mime];
                $filename = 'fb_' . time() . '_' . bin2hex(random_bytes(4)) . '_' . $idx . '.' . $ext;
                if (file_put_contents($uploadDir . $filename, $decoded) !== false) {
                    $savedScreenshots[] = '/images/feedback/' . $filename;
                }
            }
        }

        $stmt = $this->db->prepare("
            INSERT INTO beta_feedback
                (user_id, username, email, category, title, description, page_url, viewport, user_agent, screenshots_json, status)
            VALUES
                (:uid, :uname, :email, :cat, :title, :descr, :purl, :vp, :ua, :shots, 'open')
        ");
        $stmt->execute([
            ':uid' => $user ? (int)$user['id'] : null,
            ':uname' => $user['username'] ?? null,
            ':email' => $user['email'] ?? null,
            ':cat' => $category,
            ':title' => mb_substr($title, 0, 200),
            ':descr' => $description,
            ':purl' => $pageUrl !== '' ? mb_substr($pageUrl, 0, 500) : null,
            ':vp' => $viewport !== '' ? mb_substr($viewport, 0, 64) : null,
            ':ua' => $userAgent !== '' ? $userAgent : null,
            ':shots' => !empty($savedScreenshots) ? json_encode($savedScreenshots) : null,
        ]);

        echo json_encode([
            'success' => true,
            'id' => (int)$this->db->lastInsertId(),
            'screenshots' => $savedScreenshots,
        ]);
    }

    public function getAdminList(): void
    {
        header('Content-Type: application/json');
        if (!$this->requireAdmin()) {
            return;
        }

        $rows = $this->db->query("
            SELECT id, user_id, username, email, category, title, description, page_url, viewport, user_agent, screenshots_json, status, admin_notes, created_at
            FROM beta_feedback
            ORDER BY created_at DESC, id DESC
            LIMIT 200
        ")->fetchAll(PDO::FETCH_ASSOC);

        $items = array_map(function ($row) {
            $shots = [];
            if (!empty($row['screenshots_json'])) {
                $decoded = json_decode($row['screenshots_json'], true);
                if (is_array($decoded)) {
                    $shots = $decoded;
                }
            }
            $row['screenshots'] = $shots;
            unset($row['screenshots_json']);
            return $row;
        }, $rows);

        echo json_encode([
            'success' => true,
            'beta_tracker_enabled' => $this->isBetaTrackerEnabled(),
            'items' => $items,
        ]);
    }

    public function toggleVisibility(): void
    {
        header('Content-Type: application/json');
        if (!$this->requireAdmin()) {
            return;
        }

        $raw = file_get_contents('php://input');
        $data = json_decode($raw ?: '{}', true) ?: [];
        $enabled = !empty($data['enabled']);

        $stmt = $this->db->prepare("
            INSERT INTO site_settings (setting_key, setting_value)
            VALUES ('beta_tracker_enabled', :val)
            ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)
        ");
        $stmt->execute([':val' => $enabled ? '1' : '0']);

        echo json_encode([
            'success' => true,
            'beta_tracker_enabled' => $enabled,
        ]);
    }

    public function updateItem(): void
    {
        header('Content-Type: application/json');
        if (!$this->requireAdmin()) {
            return;
        }

        $raw = file_get_contents('php://input');
        $data = json_decode($raw ?: '{}', true) ?: [];
        $id = (int)($data['id'] ?? 0);
        $status = trim((string)($data['status'] ?? 'open'));
        $adminNotes = isset($data['admin_notes']) ? trim((string)$data['admin_notes']) : null;

        $allowedStatuses = ['open', 'in_progress', 'resolved', 'dismissed'];
        if ($id <= 0 || !in_array($status, $allowedStatuses, true)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Invalid feedback ID or status.']);
            return;
        }

        $stmt = $this->db->prepare("UPDATE beta_feedback SET status = :st, admin_notes = :notes WHERE id = :id");
        $stmt->execute([
            ':st' => $status,
            ':notes' => $adminNotes !== '' ? $adminNotes : null,
            ':id' => $id,
        ]);

        echo json_encode(['success' => true]);
    }

    public function deleteItem(): void
    {
        header('Content-Type: application/json');
        if (!$this->requireAdmin()) {
            return;
        }

        $raw = file_get_contents('php://input');
        $data = json_decode($raw ?: '{}', true) ?: [];
        $id = (int)($_GET['id'] ?? $data['id'] ?? 0);
        if ($id <= 0) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Valid feedback ID required.']);
            return;
        }

        $stmt = $this->db->prepare("SELECT screenshots_json FROM beta_feedback WHERE id = ? LIMIT 1");
        $stmt->execute([$id]);
        $shotsJson = $stmt->fetchColumn();
        if ($shotsJson) {
            $shots = json_decode($shotsJson, true);
            if (is_array($shots)) {
                foreach ($shots as $relPath) {
                    $basename = basename((string)$relPath);
                    $fullPath = __DIR__ . '/../../public/images/feedback/' . $basename;
                    if ($basename !== '' && is_file($fullPath)) {
                        @unlink($fullPath);
                    }
                }
            }
        }

        $del = $this->db->prepare("DELETE FROM beta_feedback WHERE id = ?");
        $del->execute([$id]);

        echo json_encode(['success' => true]);
    }
}
