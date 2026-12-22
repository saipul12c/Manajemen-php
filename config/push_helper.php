<?php
/**
 * Web Push Notification Helper
 * Manajemen-PHP
 */

require_once __DIR__ . '/fcm_helper.php';

if (!function_exists('getWebPushConfig')) {
    /**
     * Konfigurasi VAPID: Pengaturan Sekolah (vapid_public_key/private_key/subject)
     * diutamakan, lalu fallback ke env server VAPID_*.
     */
    function getWebPushConfig(?PDO $pdo = null): array {
        $readEnv = static function (string $key): string {
            return trim((string)($_ENV[$key] ?? getenv($key) ?: ''));
        };
        $publicKey = $readEnv('VAPID_PUBLIC_KEY');
        $privateKey = $readEnv('VAPID_PRIVATE_KEY');
        $subject = $readEnv('VAPID_SUBJECT');

        if ($pdo !== null) {
            try {
                $publicKey = trim(getSetting($pdo, 'vapid_public_key', $publicKey));
                $privateKey = trim(getSetting($pdo, 'vapid_private_key', $privateKey));
                $subject = trim(getSetting($pdo, 'vapid_subject', $subject));
                if ($subject === '') {
                    $subject = 'mailto:' . trim(getSetting($pdo, 'school_email', 'admin@sekolah.id'));
                }
            } catch (Throwable $e) {
                // Tetap gunakan nilai env.
            }
        }

        return [
            'publicKey' => $publicKey,
            'privateKey' => $privateKey,
            'subject' => $subject,
        ];
    }
}

if (!function_exists('isWebPushConfigured')) {
    function isWebPushConfigured(?PDO $pdo = null): bool {
        $autoload = dirname(__DIR__) . '/vendor/autoload.php';
        if (is_file($autoload)) {
            require_once $autoload;
        }

        $config = getWebPushConfig($pdo);
        return class_exists(\Minishlink\WebPush\WebPush::class)
            && $config['publicKey'] !== ''
            && $config['privateKey'] !== ''
            && $config['subject'] !== '';
    }
}

if (!function_exists('isAllowedWebPushEndpoint')) {
    function isAllowedWebPushEndpoint(string $endpoint): bool {
        $parts = parse_url($endpoint);
        if (
            !is_array($parts)
            || strtolower((string)($parts['scheme'] ?? '')) !== 'https'
            || empty($parts['host'])
            || isset($parts['user'])
            || isset($parts['pass'])
            || (isset($parts['port']) && (int)$parts['port'] !== 443)
            || !filter_var($endpoint, FILTER_VALIDATE_URL)
        ) {
            return false;
        }

        $host = strtolower(rtrim((string)$parts['host'], '.'));
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return false;
        }

        return $host === 'fcm.googleapis.com'
            || $host === 'push.services.mozilla.com'
            || str_ends_with($host, '.push.services.mozilla.com')
            || str_ends_with($host, '.push.apple.com')
            || $host === 'notify.windows.com'
            || str_ends_with($host, '.notify.windows.com');
    }
}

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

if (!function_exists('getAnnouncementPushRecipientIds')) {
    function getAnnouncementPushRecipientIds(PDO $pdo, string $targetRole, ?int $classId = null, int $excludeUserId = 0): array {
        $validRoles = ['semua', 'guru', 'siswa', 'orang_tua', 'staf'];
        if (!in_array($targetRole, $validRoles, true)) {
            throw new InvalidArgumentException('Invalid announcement target role.');
        }

        $sql = "SELECT DISTINCT u.id FROM users u WHERE u.id <> ?";
        $params = [$excludeUserId];
        if ($targetRole !== 'semua') {
            $sql .= " AND u.role = ?";
            $params[] = $targetRole;
        }
        if ($classId !== null && $classId > 0) {
            $sql .= " AND (
                u.role NOT IN ('siswa', 'orang_tua')
                OR (u.role = 'siswa' AND u.class_id = ?)
                OR (
                    u.role = 'orang_tua'
                    AND EXISTS (
                        SELECT 1
                        FROM parent_students ps
                        JOIN users child ON child.id = ps.student_id
                        WHERE ps.parent_id = u.id AND child.class_id = ?
                    )
                )
            )";
            $params[] = $classId;
            $params[] = $classId;
        }

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }
}

if (!function_exists('getStudentFamilyPushRecipientIds')) {
    function getStudentFamilyPushRecipientIds(PDO $pdo, int $studentId): array {
        $stmt = $pdo->prepare("
            SELECT id FROM users WHERE id = ? AND role = 'siswa'
            UNION
            SELECT p.id
            FROM parent_students ps
            JOIN users p ON p.id = ps.parent_id AND p.role = 'orang_tua'
            WHERE ps.student_id = ?
        ");
        $stmt->execute([$studentId, $studentId]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }
}

if (!function_exists('sanitizePushTargetUrl')) {
    /**
     * Hanya URL relatif internal yang diizinkan sebagai target notifikasi.
     * URL absolut/eksternal, skema berbahaya (javascript:), protocol-relative,
     * path absolut, dan traversal ".." ditolak agar payload push tidak dapat
     * menjadi open-redirect/phishing saat service worker membukanya.
     */
    function sanitizePushTargetUrl(string $url): string {
        $url = trim($url);
        if ($url === '' || preg_match('/[\s\x00-\x1F\x7F\\\\]/', $url)) {
            return '';
        }
        if (preg_match('#^([a-z][a-z0-9+.-]*:)?//#i', $url) || preg_match('#^[a-z][a-z0-9+.-]*:#i', $url)) {
            return '';
        }
        $path = (string)(parse_url($url, PHP_URL_PATH) ?? '');
        if (str_starts_with($path, '/')) {
            return '';
        }
        foreach (explode('/', $path) as $segment) {
            if ($segment === '..') {
                return '';
            }
        }
        return $url;
    }
}

if (!function_exists('deliverPushNotificationToUsers')) {
    function deliverPushNotificationToUsers(PDO $pdo, array $userIds, string $title, string $body, string $url = ''): array {
        $userIds = array_values(array_unique(array_filter(array_map('intval', $userIds), static function (int $id): bool {
            return $id > 0;
        })));
        if (empty($userIds)) {
            return [];
        }
        $url = sanitizePushTargetUrl($url);

        $delivery = [];
        foreach ($userIds as $userId) {
            $delivery[$userId] = ['sent' => 0, 'failed' => 0, 'subscribed' => false];
        }

        $placeholders = implode(',', array_fill(0, count($userIds), '?'));
        try {
            $stmt = $pdo->prepare("
                SELECT user_id, endpoint, p256dh_key, auth_key
                FROM push_subscriptions
                WHERE user_id IN ($placeholders)
            ");
            $stmt->execute($userIds);
            $subscriptions = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if (empty($subscriptions)) {
                return $delivery;
            }

            if (!isWebPushConfigured($pdo)) {
                error_log('Web Push is unavailable: install Composer dependencies and configure VAPID credentials.');
                foreach ($subscriptions as $subscription) {
                    $userId = (int)$subscription['user_id'];
                    $delivery[$userId]['subscribed'] = true;
                    $delivery[$userId]['failed']++;
                }
                return $delivery;
            }

            $config = getWebPushConfig($pdo);
            $webPush = new \Minishlink\WebPush\WebPush([
                'VAPID' => [
                    'subject' => $config['subject'],
                    'publicKey' => $config['publicKey'],
                    'privateKey' => $config['privateKey'],
                ],
            ]);
            $payload = json_encode([
                'title' => $title,
                'body' => $body,
                'url' => $url,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($payload === false) {
                throw new RuntimeException('Unable to encode Web Push payload.');
            }

            $subscriptionOwners = [];
            foreach ($subscriptions as $subscription) {
                $userId = (int)$subscription['user_id'];
                $delivery[$userId]['subscribed'] = true;
                if (!isAllowedWebPushEndpoint((string)$subscription['endpoint'])) {
                    error_log('Skipping untrusted Web Push endpoint for user ' . $userId . '.');
                    $delivery[$userId]['failed']++;
                    continue;
                }
                if ($subscription['p256dh_key'] === '' || $subscription['auth_key'] === '') {
                    error_log('Skipping incomplete Web Push subscription for user ' . $userId . '.');
                    $delivery[$userId]['failed']++;
                    continue;
                }

                $webPush->queueNotification(
                    \Minishlink\WebPush\Subscription::create([
                        'endpoint' => $subscription['endpoint'],
                        'publicKey' => $subscription['p256dh_key'],
                        'authToken' => $subscription['auth_key'],
                    ]),
                    $payload
                );
                $subscriptionOwners[(string)$subscription['endpoint']] = $userId;
            }

            foreach ($webPush->flush() as $report) {
                $userId = $subscriptionOwners[$report->getEndpoint()] ?? null;
                if ($userId === null) {
                    error_log('Web Push returned a report for an unknown subscription endpoint.');
                    continue;
                }
                if ($report->isSuccess()) {
                    $delivery[$userId]['sent']++;
                } else {
                    $delivery[$userId]['failed']++;
                    error_log('Web Push delivery failed: ' . $report->getReason());
                }
            }

            return $delivery;
        } catch (Throwable $e) {
            error_log('Web Push delivery error: ' . $e->getMessage());
            foreach ($subscriptions ?? [] as $subscription) {
                $userId = (int)$subscription['user_id'];
                if (isset($delivery[$userId])) {
                    $delivery[$userId]['subscribed'] = true;
                    if ($delivery[$userId]['sent'] === 0) {
                        $delivery[$userId]['failed']++;
                    }
                }
            }
            return $delivery;
        }
    }
}

if (!function_exists('queuePushNotificationToUsers')) {
    function queuePushNotificationToUsers(PDO $pdo, array $userIds, string $title, string $body, string $url = ''): int {
        $delivery = deliverPushNotificationToUsers($pdo, $userIds, $title, $body, $url);
        $sent = 0;
        foreach ($delivery as $result) {
            $sent += (int)$result['sent'];
        }
        return $sent;
    }
}

if (!function_exists('sendUserNotification')) {
    function sendUserNotification(PDO $pdo, array $userIds, string $category, string $title, string $body, string $url = ''): int {
        $userIds = array_values(array_unique(array_filter(array_map('intval', $userIds), static function (int $id): bool {
            return $id > 0;
        })));
        if (empty($userIds)) {
            return 0;
        }
        $url = sanitizePushTargetUrl($url);

        try {
            $placeholders = implode(',', array_fill(0, count($userIds), '?'));
            $stmtPreferences = $pdo->prepare("
                SELECT user_id, in_app_enabled, push_enabled
                FROM notification_preferences
                WHERE category = ? AND user_id IN ($placeholders)
            ");
            $stmtPreferences->execute(array_merge([$category], $userIds));
            $preferences = [];
            foreach ($stmtPreferences->fetchAll(PDO::FETCH_ASSOC) as $preference) {
                $preferences[(int)$preference['user_id']] = [
                    'in_app' => (int)$preference['in_app_enabled'] === 1,
                    'push' => (int)$preference['push_enabled'] === 1,
                ];
            }

            $pushRecipients = [];
            $notificationIds = [];
            $stmtInsert = $pdo->prepare("
                INSERT INTO user_notifications (user_id, category, title, body, target_url, push_status)
                VALUES (?, ?, ?, ?, ?, ?)
            ");
            foreach ($userIds as $userId) {
                $preference = $preferences[$userId] ?? ['in_app' => true, 'push' => true];
                if ($preference['in_app'] || $preference['push']) {
                    $stmtInsert->execute([
                        $userId,
                        $category,
                        $title,
                        $body,
                        $url !== '' ? $url : null,
                        $preference['push'] ? 'pending' : 'skipped',
                    ]);
                    $notificationIds[$userId] = (int)$pdo->lastInsertId();
                }
                if ($preference['push']) {
                    $pushRecipients[] = $userId;
                }
            }

            $delivery = deliverPushNotificationToUsers($pdo, $pushRecipients, $title, $body, $url);
            // Push aplikasi mobile (FCM) berjalan berdampingan dengan Web Push browser;
            // nonaktif otomatis bila kredensial Firebase belum dikonfigurasi.
            if (!empty($pushRecipients) && function_exists('sendFcmToUsers')) {
                try {
                    sendFcmToUsers($pdo, $pushRecipients, $title, $body, $url);
                } catch (Throwable $e_fcm) {
                    error_log('FCM dispatch failed: ' . $e_fcm->getMessage());
                }
            }
            $stmtUpdate = $pdo->prepare("
                UPDATE user_notifications
                SET push_status = ?, push_attempted_at = ?, push_error = ?
                WHERE id = ? AND user_id = ?
            ");
            foreach ($notificationIds as $userId => $notificationId) {
                $preference = $preferences[$userId] ?? ['in_app' => true, 'push' => true];
                if (!$preference['push']) {
                    continue;
                }
                $result = $delivery[$userId] ?? ['sent' => 0, 'failed' => 0, 'subscribed' => false];
                if (!$result['subscribed']) {
                    $status = 'skipped';
                    $attemptedAt = null;
                    $error = null;
                } elseif ($result['sent'] > 0) {
                    $status = 'sent';
                    $attemptedAt = date('Y-m-d H:i:s');
                    $error = null;
                } else {
                    $status = 'failed';
                    $attemptedAt = date('Y-m-d H:i:s');
                    $error = 'Push delivery failed; see server log for details.';
                }
                $stmtUpdate->execute([$status, $attemptedAt, $error, $notificationId, $userId]);
            }

            $sent = 0;
            foreach ($delivery as $result) {
                $sent += (int)$result['sent'];
            }
            return $sent;
        } catch (Throwable $e) {
            error_log('Unable to persist or send user notification: ' . $e->getMessage());
            return 0;
        }
    }
}

if (!function_exists('queueAnnouncementPushNotification')) {
    function queueAnnouncementPushNotification(
        PDO $pdo,
        string $targetRole,
        ?int $classId,
        int $excludeUserId,
        string $title,
        string $body,
        string $url = ''
    ): int {
        try {
            $recipientIds = getAnnouncementPushRecipientIds($pdo, $targetRole, $classId, $excludeUserId);
            return sendUserNotification($pdo, $recipientIds, 'announcement', $title, $body, $url);
        } catch (Throwable $e) {
            error_log('Unable to notify announcement recipients: ' . $e->getMessage());
            return 0;
        }
    }
}

if (!function_exists('queueStudentFamilyPushNotification')) {
    function queueStudentFamilyPushNotification(PDO $pdo, int $studentId, string $title, string $body, string $url = ''): int {
        try {
            $recipientIds = getStudentFamilyPushRecipientIds($pdo, $studentId);
            return sendUserNotification($pdo, $recipientIds, 'payment', $title, $body, $url);
        } catch (Throwable $e) {
            error_log('Unable to notify student family: ' . $e->getMessage());
            return 0;
        }
    }
}

if (!function_exists('queueUserPushNotification')) {
    function queueUserPushNotification(PDO $pdo, int $userId, string $title, string $body, string $url = ''): int {
        return queuePushNotificationToUsers($pdo, [$userId], $title, $body, $url);
    }
}
