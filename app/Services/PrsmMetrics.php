<?php

declare(strict_types=1);

namespace Catch\Services;

use Catch\Repositories\CaptureRepository;
use Catch\Repositories\PrsmSettingsRepository;
use Throwable;

final class PrsmMetrics
{
    private array $scheduled = [];
    private bool $flushing = false;

    public function __construct(private readonly PrsmSettingsRepository $settings, private readonly PrsmTaskClient $client)
    {
    }

    public function markPending(string $userId): void
    {
        if ($this->settings->markPending($userId) && !$this->flushing) {
            $this->sendAfterResponse($userId);
        }
    }

    public function sendAfterResponse(string $userId): void
    {
        if (isset($this->scheduled[$userId])) {
            return;
        }
        $this->scheduled[$userId] = true;
        register_shutdown_function(function () use ($userId): void {
            if (isset($this->scheduled[$userId])) {
                $this->send($userId);
            }
        });
    }

    public function flushPending(CaptureRepository $captures): void
    {
        $this->flushing = true;
        try {
            foreach ($this->settings->usersWithDueCaptures() as $userId) {
                $captures->releaseDueLater($userId);
            }
        } finally {
            $this->flushing = false;
        }
        $deadline = microtime(true) + 10;
        foreach ($this->settings->pendingUsers() as $userId) {
            if (microtime(true) >= $deadline) {
                break;
            }
            $this->send($userId);
        }
    }

    private function send(string $userId): void
    {
        unset($this->scheduled[$userId]);
        $metric = null;
        try {
            $metric = $this->settings->pendingMetric($userId);
            if (!$metric) {
                return;
            }
            $this->client->publishInboxMetric(
                $metric['token'],
                (int) $metric['inbox_count'],
                str_replace(' ', 'T', $metric['changed_at']) . 'Z',
            );
            $this->settings->settle($userId, $metric['changed_at'], true);
        } catch (Throwable $error) {
            error_log('PRSM metric publication failed: ' . $error::class);
            if ($metric) {
                try {
                    $this->settings->settle($userId, $metric['changed_at'], false);
                } catch (Throwable $retryError) {
                    error_log('PRSM metric retry could not be scheduled: ' . $retryError::class);
                }
            }
        }
    }
}
