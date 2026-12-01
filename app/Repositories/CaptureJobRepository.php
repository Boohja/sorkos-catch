<?php

declare(strict_types=1);

namespace Catch\Repositories;

use Catch\Core\Id;
use PDO;

final class CaptureJobRepository
{
    private const LINK = 'capture.link';
    private const FILTER = 'capture.filter';

    private const DUE = "(
        (j.status = 'pending' AND j.available_at <= UTC_TIMESTAMP(6))
        OR (j.status = 'processing' AND j.locked_at < DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 5 MINUTE))
    )";

    public function __construct(private readonly PDO $db)
    {
    }

    public function enqueueLink(string $captureId): void
    {
        $this->enqueue($captureId, self::LINK);
    }

    public function enqueueFilter(string $captureId): void
    {
        $this->enqueue($captureId, self::FILTER);
    }

    private function enqueue(string $captureId, string $type): void
    {
        $query = $this->db->prepare(<<<'SQL'
            INSERT INTO catch_jobs (id, capture_id, type, payload_json, available_at, created_at)
            VALUES (:id, :capture, :type, JSON_OBJECT(), UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))
            ON DUPLICATE KEY UPDATE capture_id = capture_id
            SQL);
        $query->execute(['id' => Id::uuid(), 'capture' => $captureId, 'type' => $type]);
    }

    public function deleteLink(string $captureId): void
    {
        $query = $this->db->prepare('DELETE FROM catch_jobs WHERE capture_id = :capture AND type = :type');
        $query->execute(['capture' => $captureId, 'type' => self::LINK]);
    }

    public function dueLinks(): array
    {
        $query = $this->db->prepare(
            'SELECT j.capture_id, c.user_id FROM catch_jobs j JOIN catch_captures c ON c.id = j.capture_id
             WHERE j.type = :type AND c.deleted_at IS NULL AND ' . self::DUE . '
             ORDER BY j.available_at, j.created_at LIMIT 5',
        );
        $query->execute(['type' => self::LINK]);
        return $query->fetchAll();
    }

    public function dueFilters(): array
    {
        $query = $this->db->query(
            "SELECT j.capture_id, c.user_id FROM catch_jobs j JOIN catch_captures c ON c.id = j.capture_id
             WHERE j.type = 'capture.filter' AND c.deleted_at IS NULL AND " . self::DUE . "
               AND NOT EXISTS (SELECT 1 FROM catch_jobs link
                   WHERE link.capture_id = j.capture_id AND link.type = 'capture.link'
                     AND link.status IN ('pending', 'processing'))
             ORDER BY j.available_at, j.created_at LIMIT 5",
        );
        return $query->fetchAll();
    }

    public function claimLink(string $captureId): ?array
    {
        return $this->claim($captureId, self::LINK);
    }

    public function claimFilter(string $captureId): ?array
    {
        return $this->claim($captureId, self::FILTER);
    }

    private function claim(string $captureId, string $type): ?array
    {
        $token = Id::uuid();
        $query = $this->db->prepare(
            "UPDATE catch_jobs j SET j.status = 'processing', j.lock_token = :token,
                j.locked_at = UTC_TIMESTAMP(6), j.attempts = j.attempts + 1
             WHERE j.capture_id = :capture AND j.type = :type AND " . self::DUE,
        );
        $query->execute(['token' => $token, 'capture' => $captureId, 'type' => $type]);
        if ($query->rowCount() === 0) {
            return null;
        }
        $query = $this->db->prepare('SELECT id, lock_token, attempts FROM catch_jobs WHERE capture_id = :capture AND lock_token = :token');
        $query->execute(['capture' => $captureId, 'token' => $token]);
        return $query->fetch() ?: null;
    }

    public function owns(array $job): bool
    {
        $query = $this->db->prepare('SELECT 1 FROM catch_jobs WHERE id = :id AND lock_token = :token FOR UPDATE');
        $query->execute(['id' => $job['id'], 'token' => $job['lock_token']]);
        return (bool) $query->fetchColumn();
    }

    public function settle(array $job, ?int $retryAt = null, bool $failed = false): void
    {
        $query = $this->db->prepare(<<<'SQL'
            UPDATE catch_jobs
            SET status = :status, available_at = COALESCE(:available, available_at), locked_at = NULL,
                lock_token = NULL, finished_at = IF(:retry, NULL, UTC_TIMESTAMP(6))
            WHERE id = :id AND lock_token = :token
            SQL);
        $query->execute([
            'id' => $job['id'],
            'token' => $job['lock_token'],
            'status' => $retryAt !== null ? 'pending' : ($failed ? 'failed' : 'completed'),
            'available' => $retryAt !== null ? gmdate('Y-m-d H:i:s', $retryAt) : null,
            'retry' => $retryAt !== null ? 1 : 0,
        ]);
    }
}
