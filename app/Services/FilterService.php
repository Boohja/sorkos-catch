<?php

declare(strict_types=1);

namespace Catch\Services;

use Catch\Core\Database;
use Catch\Repositories\CaptureJobRepository;
use Catch\Repositories\CaptureRepository;
use Catch\Repositories\FilterRepository;
use Catch\Repositories\TagRepository;
use Catch\Repositories\UserRepository;
use Catch\Support\CaptureFilter;
use Catch\Support\CaptureTitle;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class FilterService
{
    public function __construct(
        private readonly Database $database,
        private readonly FilterRepository $filters,
        private readonly CaptureRepository $captures,
        private readonly TagRepository $tags,
        private readonly ActionExecutor $actions,
        private readonly UserRepository $users,
    ) {
    }

    public function process(CaptureJobRepository $jobs, string $captureId, string $userId): ?bool
    {
        $job = $jobs->claimFilter($captureId);
        if (!$job) {
            return null;
        }
        try {
            [$changed, $actionIds] = $this->database->transaction(function () use ($jobs, $job, $captureId, $userId): array {
                if (!$this->captures->processingCapture($captureId, $userId, true) || !$jobs->owns($job)) {
                    return [false, []];
                }
                $rules = $this->filters->all($userId, true);
                if (!$rules) {
                    return [false, []];
                }
                $capture = $this->captures->find($captureId, $userId);
                $changed = false;
                $actionIds = [];
                foreach (CaptureFilter::rankedMatches($rules, $capture) as $rule) {
                    foreach ($rule['tags'] as $tag) {
                        if ($this->tags->canAssignName($tag, $userId)) {
                            $this->tags->assignByName($captureId, $tag, $userId);
                        }
                    }
                    if ($rule['action_id'] !== null) {
                        $actionIds[$rule['action_id']] = true;
                    }
                    $changed = true;
                    if ($rule['stop_processing']) {
                        break;
                    }
                }
                return [$changed, array_keys($actionIds)];
            });

            $failed = false;
            $user = $actionIds ? $this->users->find($userId) : null;
            foreach ($actionIds as $actionId) {
                $capture = $this->captures->find($captureId, $userId);
                if (!$user || !$capture || $capture['deleted_at'] || $this->filters->actionStarted($captureId, $actionId)) {
                    continue;
                }
                try {
                    $prepared = $this->actions->prepareAutomatic($actionId, $capture, $user);
                } catch (RuntimeException | InvalidArgumentException) {
                    continue;
                }
                if (!$this->filters->reserveAction($captureId, $actionId)) {
                    continue;
                }
                try {
                    $this->actions->runAutomatic($prepared, $capture, $user);
                } catch (Throwable $error) {
                    $failed = true;
                    error_log('Automatic action ' . $actionId . ' failed for ' . $captureId . ': ' . $error::class);
                }
            }

            // After reserving an external action its outcome may be unknown. Never retry that action automatically.
            $jobs->settle($job, failed: $failed);
            return $changed;
        } catch (Throwable $error) {
            $jobs->settle($job, (int) $job['attempts'] < 6 ? time() + 300 : null, true);
            throw $error;
        }
    }

    public function preview(array $filter, array $user, ?string $filterId = null): array
    {
        $matches = $other = [];
        $maximum = array_sum(array_column($filter['conditions'], 'weight'));
        if (!$filter['conditions'] || array_filter($filter['conditions'], CaptureFilter::incomplete(...))) {
            return compact('matches', 'other', 'maximum');
        }
        $rules = $this->previewRules($filter, $user['id'], $filterId);
        $includeAttachments = false;
        foreach ($rules as $rule) {
            if (in_array('attachment', array_column($rule['conditions'], 'field'), true)) {
                $includeAttachments = true;
                break;
            }
        }
        foreach ($this->captures->latestFilterCandidates($user['id'], $includeAttachments) as $capture) {
            $result = CaptureFilter::evaluate($filter, $capture);
            if (!$result['applies'] && (count($other) >= 3 || ($result['score'] === 0 && !$result['excluded']))) {
                continue;
            }

            $result['stopped_by'] = null;
            if ($result['applies'] && count($rules) > 1) {
                $first = CaptureFilter::rankedMatches($rules, $capture)[0];
                if (!$first['is_draft']) {
                    $result['applies'] = false;
                    $result['stopped_by'] = $first['name'];
                    if (count($other) >= 3) {
                        continue;
                    }
                }
            }

            $effect = ['tags' => [], 'action' => null, 'blocked' => ''];
            if ($result['applies']) {
                $effect['tags'] = $filter['tags'];
                if ($filter['action_id'] !== null) {
                    $effect['action'] = $this->previewAction($filter, $capture['id'], $user, $effect['blocked']);
                }
            }
            $result += [
                'url' => '/captures/' . rawurlencode($capture['id']),
                'number' => $capture['catch_number'],
                'title' => CaptureTitle::shorten($capture['title'] ?: $capture['text'] ?: $capture['url']) ?: 'Untitled capture',
                'effect' => $effect,
            ];
            if ($result['applies']) {
                $matches[] = $result;
                if (count($matches) === 3) {
                    break;
                }
            } else {
                $other[] = $result;
            }
        }
        return compact('matches', 'other', 'maximum');
    }

    private function previewRules(array $draft, string $userId, ?string $filterId): array
    {
        $rules = [];
        $draft['is_draft'] = true;
        $inserted = false;
        foreach ($this->filters->all($userId) as $rule) {
            if ($rule['id'] === $filterId) {
                $rules[] = $draft;
                $inserted = true;
            } elseif ($rule['enabled'] && $rule['stop_processing']) {
                $rule['is_draft'] = false;
                $rules[] = $rule;
            }
        }
        if (!$inserted) {
            $rules[] = $draft;
        }
        return $rules;
    }

    private function previewAction(array $filter, string $captureId, array $user, string &$blocked): ?string
    {
        if ($this->filters->actionStarted($captureId, $filter['action_id'])) {
            $blocked = 'This action has already been attempted for this capture.';
            return null;
        }
        $capture = $this->captures->find($captureId, $user['id']);
        if (!$capture || $capture['deleted_at']) {
            $blocked = 'Capture unavailable.';
            return null;
        }
        foreach ($filter['tags'] as $tag) {
            $capture['tags'][] = ['name' => $tag];
        }
        try {
            return $this->actions->prepareAutomatic($filter['action_id'], $capture, $user)['name'];
        } catch (RuntimeException | InvalidArgumentException $error) {
            $blocked = $error->getMessage();
            return null;
        }
    }
}
