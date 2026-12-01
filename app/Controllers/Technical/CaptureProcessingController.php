<?php

declare(strict_types=1);

namespace Catch\Controllers\Technical;

use Catch\Core\Config;
use Catch\Http\Response;
use Catch\Repositories\CaptureRepository;
use Catch\Services\CaptureService;
use Catch\Services\PrsmMetrics;
use Throwable;

final class CaptureProcessingController
{
    public function __construct(
        private readonly Config $config,
        private readonly CaptureService $captures,
        private readonly CaptureRepository $captureRepository,
        private readonly PrsmMetrics $prsmMetrics,
    ) {
    }

    public function run(): never
    {
        $expected = trim((string) $this->config->get('mail.cron_secret', ''));
        if ($expected === '') {
            Response::json(['error' => ['code' => 'cron_disabled', 'message' => 'Capture processing is not configured.']], 404);
        }

        $provided = $_GET['secret'] ?? null;
        if (!is_string($provided) || !hash_equals($expected, $provided)) {
            Response::json(['error' => ['code' => 'unauthorized', 'message' => 'A valid cron secret is required.']], 401);
        }

        try {
            $this->prsmMetrics->flushPending($this->captureRepository);
            $counts = $this->captures->processPendingCaptures();
        } catch (Throwable $error) {
            error_log('Capture processing cron failed: ' . $error::class);
            Response::json(['error' => ['code' => 'processing_failed', 'message' => 'The capture queue could not be processed.']], 500);
        }

        Response::json(['status' => 'ok'] + $counts);
    }
}
