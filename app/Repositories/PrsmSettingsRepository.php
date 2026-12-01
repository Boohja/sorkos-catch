<?php

declare(strict_types=1);

namespace Catch\Repositories;

use Catch\Services\SecretBox;
use InvalidArgumentException;
use PDO;

final class PrsmSettingsRepository
{
    public function __construct(private readonly PDO $db, private readonly SecretBox $secrets)
    {
    }

    public function hasToken(string $userId): bool
    {
        $query = $this->db->prepare('SELECT 1 FROM catch_prsm_settings WHERE user_id = :user AND token_encrypted IS NOT NULL');
        $query->execute(['user' => $userId]);
        return (bool) $query->fetchColumn();
    }

    public function token(string $userId): string
    {
        $query = $this->db->prepare('SELECT token_encrypted FROM catch_prsm_settings WHERE user_id = :user');
        $query->execute(['user' => $userId]);
        $encrypted = $query->fetchColumn();
        return is_string($encrypted) ? $this->secrets->decrypt($encrypted) : '';
    }

    public function saveToken(string $userId, string $token): void
    {
        $encrypted = self::encryptToken($this->secrets, $token);
        $query = $this->db->prepare(<<<'SQL'
            INSERT INTO catch_prsm_settings (user_id, token_encrypted, changed_at, retry_at)
            VALUES (:user, :token, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))
            ON DUPLICATE KEY UPDATE
                token_encrypted = VALUES(token_encrypted),
                changed_at = GREATEST(UTC_TIMESTAMP(6), changed_at + INTERVAL 1 MICROSECOND),
                retry_at = UTC_TIMESTAMP(6)
            SQL);
        $query->execute(['user' => $userId, 'token' => $encrypted]);
    }

    public function removeToken(string $userId): void
    {
        $query = $this->db->prepare('UPDATE catch_prsm_settings SET token_encrypted = NULL, retry_at = NULL WHERE user_id = :user');
        $query->execute(['user' => $userId]);
    }

    public static function encryptToken(SecretBox $secrets, string $token): string
    {
        $token = trim($token);
        if ($token === '' || strlen($token) > 4096 || preg_match('/[\x00-\x20\x7f]/', $token)) {
            throw new InvalidArgumentException('Enter a valid PRSM API token.');
        }
        return $secrets->encrypt($token);
    }

    public function markPending(string $userId): bool
    {
        $query = $this->db->prepare(<<<'SQL'
            UPDATE catch_prsm_settings
            SET changed_at = GREATEST(UTC_TIMESTAMP(6), changed_at + INTERVAL 1 MICROSECOND),
                retry_at = UTC_TIMESTAMP(6)
            WHERE user_id = :user AND token_encrypted IS NOT NULL
            SQL);
        $query->execute(['user' => $userId]);
        return $query->rowCount() > 0;
    }

    public function pendingUsers(): array
    {
        return $this->db->query(<<<'SQL'
            SELECT user_id FROM catch_prsm_settings
            WHERE retry_at <= UTC_TIMESTAMP(6)
            ORDER BY retry_at LIMIT 50
            SQL)->fetchAll(PDO::FETCH_COLUMN);
    }

    public function usersWithDueCaptures(): array
    {
        return $this->db->query(<<<'SQL'
            SELECT s.user_id FROM catch_prsm_settings s
            WHERE s.token_encrypted IS NOT NULL AND EXISTS (
                SELECT 1 FROM catch_captures
                WHERE user_id = s.user_id AND status = 'later'
                    AND deleted_at IS NULL AND later_until <= UTC_TIMESTAMP(6)
            )
            LIMIT 200
            SQL)->fetchAll(PDO::FETCH_COLUMN);
    }

    public function pendingMetric(string $userId): ?array
    {
        $inbox = CaptureRepository::INBOX_CONDITION;
        $query = $this->db->prepare(<<<SQL
            SELECT token_encrypted, changed_at,
                (SELECT COUNT(*) FROM catch_captures WHERE user_id = s.user_id AND {$inbox}) AS inbox_count
            FROM catch_prsm_settings s
            WHERE user_id = :user AND retry_at <= UTC_TIMESTAMP(6) AND token_encrypted IS NOT NULL
            SQL);
        $query->execute(['user' => $userId]);
        $metric = $query->fetch();
        if (!$metric) {
            return null;
        }
        $metric['token'] = $this->secrets->decrypt($metric['token_encrypted']);
        unset($metric['token_encrypted']);
        return $metric;
    }

    public function settle(string $userId, string $changedAt, bool $sent): void
    {
        $retry = $sent ? 'NULL' : 'UTC_TIMESTAMP(6) + INTERVAL 1 MINUTE';
        $query = $this->db->prepare(<<<SQL
            UPDATE catch_prsm_settings SET retry_at = {$retry}
            WHERE user_id = :user AND changed_at = :changed AND retry_at IS NOT NULL
            SQL);
        $query->execute(['user' => $userId, 'changed' => $changedAt]);
    }
}
