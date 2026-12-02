<?php
/**
 * Web Push & FCM Notification Helper
 * Manajemen-PHP
 */

if (!function_exists('savePushSubscription')) {
    function savePushSubscription(PDO $pdo, int $userId, string $endpoint, string $p256dh = '', string $auth = '', string $userAgent = ''): bool {
        try {
            $hash = hash('sha256', $endpoint);
            $check = $pdo->prepare("SELECT id, user_id FROM push_subscriptions WHERE endpoint_hash = ? LIMIT 1");
            $check->execute([$hash]);
            $existing = $check->fetch(PDO::FETCH_ASSOC);

            $ua = mb_substr($userAgent, 0, 250);
            if ($existing) {
                if ((int)$existing['user_id'] !== $userId) {
                    return false;
                }
                $stmt = $pdo->prepare("UPDATE push_subscriptions SET p256dh_key = ?, auth_key = ?, user_agent = ? WHERE id = ? AND user_id = ?");
                return $stmt->execute([$p256dh, $auth, $ua, (int)$existing['id'], $userId]);
            }

            $stmt = $pdo->prepare("
                INSERT INTO push_subscriptions (user_id, endpoint_hash, endpoint, p256dh_key, auth_key, user_agent, created_at)
                VALUES (?, ?, ?, ?, ?, ?, NOW())
            ");
            return $stmt->execute([$userId, $hash, $endpoint, $p256dh, $auth, $ua]);
        } catch (Throwable $e) {
            return false;
        }
    }
}

if (!function_exists('getUserPushSubscriptionCount')) {
    function getUserPushSubscriptionCount(PDO $pdo, int $userId): int {
        try {
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM push_subscriptions WHERE user_id = ?");
            $stmt->execute([$userId]);
            return (int)$stmt->fetchColumn();
        } catch (Throwable $e) {
            return 0;
        }
    }
}
