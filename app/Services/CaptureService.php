<?php

declare(strict_types=1);

namespace Catch\Services;

use Catch\Core\Database;
use Catch\Core\Id;
use Catch\Repositories\CaptureJobRepository;
use Catch\Repositories\CaptureRepository;
use Catch\Support\CaptureProcessing;
use Catch\Support\CaptureTitle;
use Catch\Validation\CaptureValidator;
use InvalidArgumentException;

final class CaptureService
{
    public function __construct(private readonly Database $database, private readonly CaptureValidator $validator, private readonly UploadService $uploads, private readonly ?RemoteContentService $remote = null, private readonly ?FilterService $filters = null, private readonly ?CaptureRepository $captures = null)
    {
    }
    public function create(string $userId, array $input, array $files = [], ?string $clientId = null): array
    {
        if (($input['type'] ?? '') === 'unknown') {
            $input = $this->normalizeUnknownInput($input, $files);
        }
        $errors = $this->validator->validate($input);
        if ($errors) {
            throw new InvalidArgumentException(json_encode($errors));
        }
        $metadata = is_array($input['metadata'] ?? null) ? $input['metadata'] : [];
        unset($metadata[CaptureProcessing::CAPTIONS], $metadata['tiktok_captions']);
        $source = (string)($input['source'] ?? 'web');
        $url = trim((string)($input['url'] ?? ''));
        $repo = $this->captures ?? new CaptureRepository($this->database->connection());
        if ($existing = $repo->findByClientId((string) $input['client_capture_id'], $userId)) {
            return ['capture' => $existing, 'created' => false];
        }

        if ($url !== '' && $this->isHttpUrl($url) && $this->remote) {
            $metadata['link_preview_fetch'] = [
                'status' => 'pending',
                'attempts' => 0,
            ];
        }
        if (empty(trim((string)($input['title'] ?? ''))) && $url !== '') {
            $input['title'] = CaptureTitle::shorten($metadata['link_text'] ?? null);
        }
        if ($url !== '' && empty($metadata['source_url'])) {
            $metadata['source_url'] = $url;
        }
        if (!empty($metadata['source_url']) && empty($metadata['source_domain'])) {
            $metadata['source_domain'] = (string)(parse_url((string)$metadata['source_url'], PHP_URL_HOST) ?? '');
        }
        if (!empty($metadata['source_url']) && $metadata['source_url'] === $url && empty($metadata['source_title']) && !empty($input['title'])) {
            $metadata['source_title'] = (string)$input['title'];
        }
        if (empty($metadata['capture_method'])) {
            $metadata['capture_method'] = $source === 'browser-extension' ? (str_contains((string)($metadata['browser_context'] ?? ''), 'context-menu') ? 'browser-extension-context-menu' : 'browser-extension') : $source;
        }
        $input['metadata'] = $metadata;
        $remoteImage = !empty($input['remote_attachment_url']) && $this->remote ? $this->remote->image((string)$input['remote_attachment_url']) : null;
        if (!empty($input['remote_attachment_url']) && !$remoteImage) {
            throw new InvalidArgumentException(json_encode(['attachment' => $this->remote?->lastError() ?: 'The image could not be retrieved from the source page.']));
        }
        if ($remoteImage && empty(trim((string)($input['title'] ?? '')))) {
            $input['title'] = $remoteImage['name'];
        }
        $id = Id::uuid();
        $title = $this->nullable($input['title'] ?? null);
        if (in_array($source, ['browser-extension', 'ios-shortcut'], true)) {
            $title = CaptureTitle::shorten($title);
        }
        $data = [
            'id' => $id,
            'user_id' => $userId,
            'client_id' => $clientId,
            'client_capture_id' => (string) $input['client_capture_id'],
            'type' => (string) $input['type'],
            'title' => $title,
            'text' => $this->nullable($input['text'] ?? null),
            'url' => $this->nullable($input['url'] ?? null),
            'extracted_text' => $this->nullable($input['extracted_text'] ?? null),
            'source' => $source,
            'metadata_json' => json_encode(
                $input['metadata'],
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            ),
        ];
        $stored = [];
        try {
            $this->database->transaction(function () use ($repo, &$data, $files, $id, &$stored, $remoteImage, $url) {
                $data['catch_number'] = $repo->nextCatchNumber($data['user_id']);
                $repo->insert($data);
                $jobs = new CaptureJobRepository($this->database->connection());
                if ($this->remote && $this->isHttpUrl($url)) {
                    $jobs->enqueueLink($id);
                }
                $jobs->enqueueFilter($id);
                foreach ($this->normalizeFiles($files) as $file) {
                    $attachment = $this->uploads->store($file, $id);
                    $stored[] = $attachment['storage_name'];
                    $repo->addAttachment($attachment);
                }
                if ($remoteImage) {
                    $attachment = $this->uploads->storeContents($remoteImage['contents'], $remoteImage['name'], $remoteImage['type'], $id);
                    $stored[] = $attachment['storage_name'];
                    $repo->addAttachment($attachment);
                }
            });
        } catch (UnsupportedAttachmentException $error) {
            foreach ($stored as $storageName) {
                $this->uploads->remove($storageName);
            }
            throw new InvalidArgumentException(json_encode(['attachment' => $error->getMessage()]));
        } catch (\Throwable $error) {
            foreach ($stored as $storageName) {
                $this->uploads->remove($storageName);
            }
            throw $error;
        }
        return ['capture' => $repo->find($id, $userId),'created' => true];
    }

    public function updateUrl(string $captureId, string $userId, string $value): ?array
    {
        $pdo = $this->database->connection();
        $repo = new CaptureRepository($pdo);
        $jobs = new CaptureJobRepository($pdo);
        $oldStorageNames = [];

        $result = $this->database->transaction(function () use ($repo, $jobs, $captureId, $userId, $value, &$oldStorageNames): ?array {
            $capture = $repo->processingCapture($captureId, $userId, true);
            if (!$capture) {
                return null;
            }
            $result = $repo->updateEditableField($captureId, $userId, 'url', $value);
            if ($result['value'] === (string) $capture['url']) {
                return $result;
            }

            $metadata = $capture['metadata'];
            unset($metadata['link_preview'], $metadata[CaptureProcessing::PREVIEW], $metadata['tiktok_captions'], $metadata[CaptureProcessing::CAPTIONS]);
            $oldStorageNames = $repo->previewStorageNames($captureId, $userId);
            $repo->deletePreviewAttachments($captureId, $userId);
            $repo->updateMetadata($captureId, $userId, $metadata);
            $jobs->deleteLink($captureId);
            if ($this->remote && $result['value'] !== '') {
                $jobs->enqueueLink($captureId);
            }
            return $result;
        });

        foreach ($oldStorageNames as $storageName) {
            $this->uploads->remove($storageName);
        }
        return $result;
    }

    public function processPendingCaptures(): array
    {
        $jobs = new CaptureJobRepository($this->database->connection());
        $counts = ['processed' => 0, 'updated' => 0, 'failed' => 0];
        $deadline = microtime(true) + 15;
        foreach ($jobs->dueLinks() as $item) {
            if (microtime(true) >= $deadline) {
                break;
            }
            try {
                $updated = $this->processCapture($item['capture_id'], $item['user_id']);
                $counts['processed'] += (int) ($updated !== null);
                $counts['updated'] += (int) ($updated === true);
            } catch (\Throwable $error) {
                ++$counts['failed'];
                error_log('Capture processing failed for ' . $item['capture_id'] . ': ' . $error::class);
            }
        }
        if ($this->filters) {
            foreach ($jobs->dueFilters() as $item) {
                if (microtime(true) >= $deadline) {
                    break;
                }
                try {
                    $processed = $this->filters->process($jobs, $item['capture_id'], $item['user_id']);
                    $counts['processed'] += (int) ($processed !== null);
                    $counts['updated'] += (int) ($processed === true);
                } catch (\Throwable $error) {
                    ++$counts['failed'];
                    error_log('Capture filters failed for ' . $item['capture_id'] . ': ' . $error::class);
                }
            }
        }
        return $counts;
    }

    public function processCapture(string $captureId, string $userId): ?bool
    {
        if (!$this->remote) {
            return null;
        }
        $pdo = $this->database->connection();
        $repo = new CaptureRepository($pdo);
        $jobs = new CaptureJobRepository($pdo);
        if (!$repo->processingCapture($captureId, $userId) || !($job = $jobs->claimLink($captureId))) {
            return null;
        }

        try {
            $capture = $repo->processingCapture($captureId, $userId);
            if (!$capture) {
                $jobs->settle($job, time() + 60);
                return false;
            }
            return $this->processLink($repo, $jobs, $job, $capture, $userId);
        } catch (\Throwable $error) {
            $jobs->settle($job, (int) $job['attempts'] < 6 ? time() + 300 : null, true);
            throw $error;
        }
    }

    private function processLink(
        CaptureRepository $repo,
        CaptureJobRepository $jobs,
        array $job,
        array $capture,
        string $userId,
    ): bool {
        $captureId = $capture['id'];
        $url = trim((string) $capture['url']);
        $metadata = $capture['metadata'];
        $now = time();
        $linkPreview = null;
        $captions = null;
        if ($this->isHttpUrl($url)) {
            if ((CaptureProcessing::stageAt($metadata[CaptureProcessing::PREVIEW] ?? null) ?? PHP_INT_MAX) <= $now) {
                $linkPreview = $this->refreshLinkPreview($url, $metadata);
            }
            if (CaptureProcessing::isTikTokVideo($url)
                && (CaptureProcessing::stageAt($metadata[CaptureProcessing::CAPTIONS] ?? null) ?? PHP_INT_MAX) <= $now) {
                $captions = $this->remote->tiktokCaptions($url);
                $metadata[CaptureProcessing::CAPTIONS] = $this->fetchState($metadata, CaptureProcessing::CAPTIONS, $captions !== null);
                if ($captions) {
                    $metadata['tiktok_captions'] = $captions;
                }
            }
        }

        $newPreview = null;
        if (!empty($linkPreview['image']['contents'])) {
            try {
                $newPreview = $this->uploads->storePreview($linkPreview['image']['contents'], $captureId);
            } catch (\Throwable) {
                $newPreview = null;
            }
        }

        $oldStorageNames = [];
        $saved = false;
        try {
            $saved = $this->database->transaction(function () use (
                $repo, $jobs, $job, $capture, $captureId, $userId, $url, $metadata, $newPreview, $linkPreview, &$oldStorageNames,
            ): bool {
                $current = $repo->processingCapture($captureId, $userId, true);
                if (!$jobs->owns($job)) {
                    return false;
                }
                if (!$current || $current['url'] !== $capture['url']) {
                    $jobs->settle($job, time() + 60);
                    return false;
                }
                if ($linkPreview) {
                    $oldStorageNames = $repo->previewStorageNames($captureId, $userId);
                    $repo->deletePreviewAttachments($captureId, $userId);
                    if ($newPreview) {
                        $repo->addAttachment($newPreview);
                    }
                }
                $repo->updateMetadata($captureId, $userId, $metadata, CaptureTitle::shorten($linkPreview['metadata']['title'] ?? null));
                $jobs->settle($job, $this->isHttpUrl($url) ? CaptureProcessing::nextAt($url, $metadata) : null);
                return true;
            });
        } finally {
            if (!$saved && $newPreview) {
                $this->uploads->remove($newPreview['storage_name']);
            }
        }

        foreach ($oldStorageNames as $storageName) {
            $this->uploads->remove($storageName);
        }
        return $saved && ($linkPreview !== null || $captions !== null);
    }

    private function refreshLinkPreview(string $url, array &$metadata): ?array
    {
        $preview = $this->remote->linkPreview($url);
        $metadata[CaptureProcessing::PREVIEW] = $this->fetchState($metadata, CaptureProcessing::PREVIEW, $preview !== null);
        if ($preview) {
            $metadata['link_preview'] = $preview['metadata'];
        }
        return $preview;
    }

    private function fetchState(array $metadata, string $key, bool $success): array
    {
        $attempts = min(3, max(0, (int) ($metadata[$key]['attempts'] ?? 0)) + 1);
        if ($success) {
            return ['status' => 'complete', 'attempts' => $attempts, 'attempted_at' => gmdate(DATE_ATOM)];
        }

        $error = $this->remote?->lastError();
        $retryable = $error !== null && (
            str_contains($error, 'request failed')
            || str_contains($error, 'could not be resolved')
            || preg_match('/HTTP (429|5\d\d)\b/', $error) === 1
        );

        $state = [
            'status' => $retryable && $attempts < 3 ? 'retry' : 'unavailable',
            'attempts' => $attempts,
            'attempted_at' => gmdate(DATE_ATOM),
            'error' => $error ?? 'No supported content was found.',
        ];
        if ($state['status'] === 'retry') {
            $delays = [900, 21600, 86400];
            $state['retry_at'] = gmdate(DATE_ATOM, time() + $delays[$attempts - 1]);
        }

        return $state;
    }
    private function nullable(mixed $value): ?string
    {
        $value = trim((string)$value);
        return $value === '' ? null : $value;
    }
    private function normalizeFiles(array $files): array
    {
        $field = $files['attachments'] ?? $files['attachment'] ?? null;
        if (!$field || !isset($field['name'])) {
            return [];
        }
        if (!is_array($field['name'])) {
            return [$field];
        } $result = [];
        foreach ($field['name'] as $i => $name) {
            if (($field['error'][$i] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                $result[] = ['name' => $name,'type' => $field['type'][$i] ?? '','tmp_name' => $field['tmp_name'][$i],'error' => $field['error'][$i],'size' => $field['size'][$i]];
            }
        }
        return $result;
    }

    private function normalizeUnknownInput(array $input, array $files): array
    {
        $nonFileAttachment = $input['attachments'] ?? $input['attachment'] ?? null;
        if ($this->hasValue($nonFileAttachment)) {
            throw new InvalidArgumentException(json_encode(['attachment' => 'Unknown captures accept attachments only as image or PDF file uploads.']));
        }

        $attachments = $this->normalizeFiles($files);
        $hasImage = false;
        $hasAudio = false;
        $hasPdf = false;
        $hasFile = false;
        $totalSize = 0;
        foreach ($attachments as $file) {
            try {
                $info = $this->uploads->inspectUnknownAttachment($file);
            } catch (\RuntimeException $error) {
                throw new InvalidArgumentException(json_encode(['attachment' => $error->getMessage()]));
            }
            $totalSize += $info['size'];
            if ($totalSize > $this->uploads->maxBytes()) {
                throw new InvalidArgumentException(json_encode(['attachment' => 'The combined attachments exceed the upload limit.']));
            }
            if ($info['mime'] === 'application/pdf') {
                $hasPdf = true;
            } elseif ($info['mime'] === 'text/plain') {
                $hasFile = true;
            } elseif (str_starts_with($info['mime'], 'audio/')) {
                $hasAudio = true;
            } else {
                $hasImage = true;
            }
        }

        $text = trim((string)($input['text'] ?? ''));
        $url = trim((string)($input['url'] ?? ''));
        $extracted = trim((string)($input['extracted_text'] ?? ''));
        if ($url === '' && $this->isHttpUrl($text)) {
            $url = $text;
            $text = '';
            $input['url'] = $url;
            $input['text'] = null;
        }
        if ($text === '' && $url === '' && !$attachments && $extracted !== '') {
            $text = $extracted;
            $input['text'] = $text;
        }

        $kinds = [];
        if ($text !== '') {
            $kinds[] = 'text';
        }if ($url !== '') {
            $kinds[] = 'url';
        }if ($hasImage) {
            $kinds[] = 'image';
        }if ($hasAudio) {
            $kinds[] = 'audio';
        }if ($hasPdf || $hasFile) {
            $kinds[] = 'file';
        }
        $input['type'] = count($kinds) > 1 ? 'mixed' : ($kinds[0] ?? 'text');

        if (empty(trim((string)($input['title'] ?? '')))) {
            if ($text !== '') {
                $input['title'] = $this->textTitle($text);
            }
            if (empty(trim((string)($input['title'] ?? ''))) && count($attachments) === 1) {
                $input['title'] = mb_substr(basename((string)($attachments[0]['name'] ?? '')), 0, 500);
            }
        }
        return $input;
    }

    private function isHttpUrl(string $value): bool
    {
        if (filter_var($value, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        return in_array(strtolower((string)(parse_url($value, PHP_URL_SCHEME) ?? '')), ['http','https'], true);
    }

    private function textTitle(string $text): string
    {
        $line = trim((string)(preg_split('/\R/u', $text, 2)[0] ?? $text));
        return CaptureTitle::shorten($line) ?? '';
    }

    private function hasValue(mixed $value): bool
    {
        if (is_array($value)) {
            return array_filter($value, fn (mixed $item): bool => $this->hasValue($item)) !== [];
        }
        return trim((string)$value) !== '';
    }
}
