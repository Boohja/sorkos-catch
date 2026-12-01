<?php

declare(strict_types=1);

namespace Catch\Repositories;

use Catch\Core\Id;
use Catch\Support\CaptureFilter;
use PDO;

final class FilterRepository
{
    public function __construct(private readonly PDO $db)
    {
    }

    public function all(string $userId, bool $enabledOnly = false): array
    {
        $sql = 'SELECT f.*, a.name action_name FROM catch_filters f
                LEFT JOIN catch_actions a ON a.id = f.action_id AND a.user_id = f.user_id
                WHERE f.user_id = :user';
        $query = $this->db->prepare($sql . ($enabledOnly ? ' AND f.enabled = 1' : '') . ' ORDER BY f.created_at, f.id');
        $query->execute(['user' => $userId]);
        return array_map($this->hydrate(...), $query->fetchAll());
    }

    public function find(string $id, string $userId): ?array
    {
        $query = $this->db->prepare('SELECT * FROM catch_filters WHERE id = :id AND user_id = :user');
        $query->execute(['id' => $id, 'user' => $userId]);
        $row = $query->fetch();
        return $row ? $this->hydrate($row) : null;
    }

    public function save(?string $id, string $userId, array $filter): string
    {
        $data = [
            'id' => $id ?? Id::uuid(), 'user' => $userId, 'name' => $filter['name'],
            'enabled' => (int) $filter['enabled'], 'threshold' => $filter['threshold'], 'action' => $filter['action_id'],
            'stop' => (int) ($filter['stop_processing'] ?? false),
        ];
        foreach (['conditions', 'tags'] as $key) {
            $data[$key] = json_encode($filter[$key], JSON_THROW_ON_ERROR);
        }
        $sql = $id === null
            ? 'INSERT INTO catch_filters (id, user_id, name, enabled, threshold, conditions_json, categories_json, tags_json, action_id, stop_processing)
               VALUES (:id, :user, :name, :enabled, :threshold, :conditions, JSON_ARRAY(), :tags, :action, :stop)'
            : 'UPDATE catch_filters SET name = :name, enabled = :enabled, threshold = :threshold, conditions_json = :conditions,
                tags_json = :tags, action_id = :action, stop_processing = :stop WHERE id = :id AND user_id = :user';
        $this->db->prepare($sql)->execute($data);
        return $data['id'];
    }

    public function setEnabled(string $id, string $userId, bool $enabled): void
    {
        $this->db->prepare('UPDATE catch_filters SET enabled = :enabled WHERE id = :id AND user_id = :user')
            ->execute(['id' => $id, 'user' => $userId, 'enabled' => (int) $enabled]);
    }

    public function delete(string $id, string $userId): void
    {
        $this->db->prepare('DELETE FROM catch_filters WHERE id = :id AND user_id = :user')
            ->execute(['id' => $id, 'user' => $userId]);
    }

    public function actionStarted(string $captureId, string $actionId): bool
    {
        $query = $this->db->prepare('SELECT 1 FROM catch_filter_action_runs WHERE capture_id = :capture AND action_id = :action');
        $query->execute(['capture' => $captureId, 'action' => $actionId]);
        return (bool) $query->fetchColumn();
    }

    public function reserveAction(string $captureId, string $actionId): bool
    {
        $query = $this->db->prepare('INSERT INTO catch_filter_action_runs (capture_id, action_id) VALUES (:capture, :action)');
        try {
            $query->execute(['capture' => $captureId, 'action' => $actionId]);
            return true;
        } catch (\PDOException $error) {
            if ((int) ($error->errorInfo[1] ?? 0) === 1062) {
                return false;
            }
            throw $error;
        }
    }

    private function hydrate(array $row): array
    {
        foreach (['conditions', 'tags'] as $key) {
            $row[$key] = json_decode($row[$key . '_json'], true, 512, JSON_THROW_ON_ERROR);
            unset($row[$key . '_json']);
        }
        $row['conditions'] = array_map(CaptureFilter::upgradeCondition(...), $row['conditions']);
        $row['enabled'] = (bool) $row['enabled'];
        $row['stop_processing'] = (bool) $row['stop_processing'];
        $row['threshold'] = (int) $row['threshold'];
        return $row;
    }
}
