<?php

declare(strict_types=1);

namespace Catch\Core;

use Catch\Services\BrowserInfo;
use Catch\Support\CaptureFilter;
use Catch\Support\CaptureProcessing;
use Catch\Support\CaptureTitle;
use DateTimeImmutable;
use DateTimeZone;

final class View
{
    private const DEVICE_TYPE_LABELS = ['laptop' => 'Laptop','phone' => 'Phone','pc' => 'PC','tablet' => 'Tablet'];
    private const CLIENT_LABELS = ['web' => 'Web session','extension' => 'Browser extension','shortcut' => 'Shortcut','api' => 'API client','cli' => 'CLI client'];
    private const CLIENT_APP_LABELS = ['chrome' => 'Chrome','firefox' => 'Firefox','edge' => 'Microsoft Edge','safari' => 'Safari','chrome-extension' => 'Chrome extension','firefox-addon' => 'Firefox add-on','browser-extension' => 'Browser extension','installed-web-app' => 'Installed Catch app','web-app' => 'Other browser','shortcut' => 'iOS Shortcut','cli' => 'CLI','api' => 'API client'];
    private const CLIENT_APP_ICONS = ['chrome' => 'brand-chrome','firefox' => 'brand-firefox','edge' => 'brand-chrome','safari' => 'app','chrome-extension' => 'brand-chrome','firefox-addon' => 'brand-firefox','browser-extension' => 'extension','installed-web-app' => 'app','web-app' => 'app','shortcut' => 'brand-apple','cli' => 'cli','api' => 'app'];
    private const OS_LABELS = ['windows' => 'Windows','macos' => 'macOS','linux' => 'Linux','ios' => 'iOS','ipados' => 'iPadOS','android' => 'Android','unknown' => 'Unknown OS'];
    private const OS_ICONS = ['windows' => 'brand-windows','macos' => 'brand-apple','linux' => 'brand-linux','ios' => 'brand-apple','ipados' => 'brand-apple','android' => 'brand-android','unknown' => 'app'];

    public function __construct(private readonly string $path, private readonly ?Config $config = null)
    {
        $f3 = \Base::instance();
        $f3->set('UI', rtrim($this->path, '/\\') . '/');
        $f3->set('TEMP', dirname($this->path, 2) . '/storage/tmp/');
    }

    public function render(string $template, array $data = [], int $httpStatus = 200): void
    {
        http_response_code($httpStatus);
        $data = $this->prepare($data, $template === 'captures/show');
        $data['content'] = $template . '.html';
        echo $this->withoutAutocomplete(\Template::instance()->render('layout.html', 'text/html', $data));
    }

    public function partial(string $template, array $data = []): string
    {
        return $this->withoutAutocomplete(
            \Template::instance()->render($template . '.html', 'text/html', $this->prepare($data)),
        );
    }

    public function relativeTime(?string $value, ?DateTimeImmutable $now = null): string
    {
        if (!$value) {
            return '<1m';
        }
        $zone = new DateTimeZone('UTC');
        $date = new DateTimeImmutable($value, $zone);
        $now ??= new DateTimeImmutable('now', $zone);
        $seconds = max(0, $now->getTimestamp() - $date->getTimestamp());

        return match (true) {
            $seconds < 60 => '<1m',
            $seconds < 3_600 => intdiv($seconds, 60) . 'm',
            $seconds < 86_400 => intdiv($seconds, 3_600) . 'h',
            $seconds < 2_592_000 => intdiv($seconds, 86_400) . 'd',
            $seconds < 31_536_000 => intdiv($seconds, 2_592_000) . 'mo',
            default => intdiv($seconds, 31_536_000) . 'y',
        };
    }

    private function prepare(array $data, bool $detailCapture = false): array
    {
        $data += [
            'title' => 'Catch','user' => null,'configured' => false,'csrf' => '','status' => '',
            'captures' => [],'capture' => null,'devices' => [],'device' => null,'client' => null,'sessions' => [],
            'unassignedClients' => [],'pairingError' => null,'suggestedDeviceId' => '',
            'currentClientId' => '','unassignedCurrent' => false,
            'availableTags' => [],'emailInboxes' => [],'emailInbox' => null,
            'debugRequests' => [],'debugEnabled' => false,'enableCaptureActionMenu' => false,
            'enableTagDialog' => false,'error' => null,
            'connected' => false,'request' => null,'pairing' => null,'list' => null,
            'tag' => null,'tags' => [],'lists' => [],'settingsTab' => 'general','login' => '','appUrl' => '',
            'bulkFormId' => '','debugRequestHeading' => 'Incoming capture requests','debugRequestCard' => false,
            'isShareTarget' => false,'captureUrl' => '','shareError' => '','enableLaterDialog' => false,
            'enableMoveDialog' => false,'enableActionDialog' => false,
            'capturePoll' => false,'inboxCount' => null,'prsmConnected' => false,
            'targets' => [],'actions' => [],'availableActions' => [],'prsmBaseUrl' => '',
            'webhookMethods' => [],'webhookContentTypes' => [],'webhookVariables' => [],
            'webhookDefaultJson' => '','webhookDefaultText' => '','webhookDefaultMultipart' => '',
            'actionForm' => [],'targetForm' => [],'tagForm' => [],'editingAction' => null,'editingTarget' => null,
        ];
        $data['currentPath'] = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
        $data['isAuthenticated'] = is_array($data['user']);
        $data['isComingSoon'] = $data['currentPath'] === '/coming-soon';
        $data['layoutCsrf'] = (string) ($data['csrf'] ?: ($_SESSION['_csrf'] ?? ''));
        $data['year'] = date('Y');
        $buildFile = dirname($this->path, 2) . '/last-build.json';
        $build = is_readable($buildFile) ? json_decode((string) file_get_contents($buildFile), true) : null;
        $data['buildVersion'] = is_scalar($build['version'] ?? null) ? (string) $build['version'] : '';
        $data['pulseBaseUrl'] = rtrim(trim((string) ($this->config?->get('pulse.base_url', 'https://pulse.sorkos.net') ?? 'https://pulse.sorkos.net')), '/');
        $data['pulseToken'] = trim((string) ($this->config?->get('pulse.widget_token', '') ?? ''));
        $data['flashMessages'] = $this->flashMessages();

        if ($data['isAuthenticated']) {
            $data['displayName'] = trim((string) ($data['user']['display_name'] ?? '')) ?: 'Catch User';
            $data['avatarUrl'] = trim((string) ($data['user']['avatar_url'] ?? ''));
            $data['avatarInitial'] = mb_strtoupper(mb_substr($data['displayName'], 0, 1));
            $data['profileCreatedAt'] = $this->utc((string) ($data['user']['created_at'] ?? ''));
        } else {
            $data['displayName'] = '';
            $data['avatarUrl'] = '';
            $data['avatarInitial'] = 'C';
            $data['profileCreatedAt'] = '';
        }

        $data['devices'] = array_map(function (array $device): array {
            if (array_key_exists('clients', $device)) {
                $device['clients'] = array_map(function (array $client) use ($device): array {
                    $client['physical_device_type'] = $device['device_type'] ?? 'pc';
                    $client['physical_device_name'] = $device['name'] ?? '';

                    return $this->prepareDevice($client);
                }, $device['clients']);
                $device['view'] = [
                    'deviceType' => (string) ($device['device_type'] ?? 'pc'),
                    'utcLastSeenAt' => $this->utc((string) ($device['last_seen_at'] ?? '')),
                    'relativeLastSeenAt' => $this->relativeTime($device['last_seen_at'] ?? null),
                ];

                return $device;
            }

            return $this->prepareDevice($device);
        }, $data['devices']);
        $data['unassignedClients'] = array_map($this->prepareDevice(...), $data['unassignedClients']);
        $data['deviceTypes'] = self::DEVICE_TYPE_LABELS;
        $data['clientApps'] = self::CLIENT_APP_LABELS;
        $data['operatingSystems'] = self::OS_LABELS;
        $data['osIcons'] = self::OS_ICONS;
        if (is_array($data['device'])) {
            $data['device'] = $this->prepareDevice($data['device']);
        }
        if (is_array($data['client'])) {
            $data['client'] = $this->prepareDevice($data['client']);
        }
        $data['sessions'] = array_map(function (array $session): array {
            $session['view'] = [
                'utcCreatedAt' => $this->utc((string) ($session['created_at'] ?? '')),
                'utcUpdatedAt' => $this->utc((string) ($session['updated_at'] ?? '')),
                'utcExpiresAt' => $this->utc((string) ($session['expires_at'] ?? '')),
            ];

            return $session;
        }, $data['sessions']);
        $data['emailInboxes'] = array_map($this->prepareEmailInbox(...), $data['emailInboxes']);
        if (is_array($data['emailInbox'])) {
            $data['emailInbox'] = $this->prepareEmailInbox($data['emailInbox']);
        }

        $data['captures'] = array_map($this->prepareCapture(...), $data['captures']);
        if (is_array($data['capture'])) {
            $data['capture'] = $this->prepareCapture($data['capture'], $detailCapture);
            $data += $data['capture']['view'];
        }
        foreach ($data['debugRequests'] as &$request) {
            $request['utcCreatedAt'] = $this->utc((string) $request['created_at']);
            $request['verdictLabel'] = str_replace('_', ' ', (string) $request['verdict']);
            $request['contentLengthLabel'] = $request['content_length'] === null ? 'not sent' : number_format((int) $request['content_length']) . ' bytes';
        }
        unset($request);

        $data['captureCollectionVariant'] ??= 'switchable';
        $data['captureShowActions'] ??= true;
        $data['captureShowViewToggle'] ??= $data['captureCollectionVariant'] === 'switchable';
        $data['captureEmptyTitle'] ??= $data['status'] === 'trash' ? 'Trash is empty' : 'Nothing here yet';
        $data['captureEmptyText'] ??= $data['status'] === 'trash' ? 'Captures you move to Trash will appear here for 30 days.' : 'Captures matching this view will appear here.';
        $data['capturePollAfter'] = $data['captures']
            ? max(array_map(static fn (array $capture): int => (int) ($capture['catch_number'] ?? 0), $data['captures']))
            : 0;
        $data['heading'] = match ($data['status']) {
            'archived' => 'Archived','trash' => 'Trash',default => 'Inbox'
        };
        $data['permanent'] = $data['status'] === 'trash';

        return $data;
    }

    private function withoutAutocomplete(string $html): string
    {
        return (string) preg_replace_callback(
            '/<(?:form|input|textarea|select)\b[^>]*>/i',
            static function (array $match): string {
                $tag = $match[0];
                if (preg_match('/\sautocomplete\s*=/i', $tag)) {
                    return (string) preg_replace(
                        "/\sautocomplete\s*=\s*(?:\"[^\"]*\"|'[^']*'|[^\s>]+)/i",
                        ' autocomplete="off"',
                        $tag,
                    );
                }

                return (string) preg_replace('/^<([a-z]+)/i', '<$1 autocomplete="off"', $tag, 1);
            },
            $html,
        );
    }

    private function prepareDevice(array $device): array
    {
        $info = BrowserInfo::fromUserAgent((string) ($device['user_agent'] ?? ''));
        $platform = (string) ($device['platform'] ?? '');
        $platformLabel = ['ios' => 'iOS','ipados' => 'iPadOS'][$platform] ?? ucfirst($platform);
        $os = array_key_exists((string) ($device['os'] ?? ''), self::OS_LABELS) ? (string) $device['os'] : 'unknown';
        $clientApp = $this->clientApp($device);
        $physicalDeviceType = array_key_exists((string) ($device['physical_device_type'] ?? ''), self::DEVICE_TYPE_LABELS) ? (string) $device['physical_device_type'] : 'pc';
        $device['view'] = [
            'typeLabel' => self::CLIENT_LABELS[$device['client_type'] ?? 'shortcut'] ?? 'Device',
            'platformLabel' => !empty($device['user_agent']) ? $info['browser'] . ' on ' . $info['os'] : $platformLabel,
            'physicalDeviceType' => $physicalDeviceType,
            'os' => $os,
            'osLabel' => self::OS_LABELS[$os],
            'osIcon' => self::OS_ICONS[$os],
            'clientApp' => $clientApp,
            'clientAppLabel' => self::CLIENT_APP_LABELS[$clientApp],
            'clientIcon' => self::CLIENT_APP_ICONS[$clientApp],
            'browserVersion' => $info['version'] !== '' ? $info['browser'] . ' ' . $info['version'] : 'Not reported',
            'statusLabel' => match ((string) ($device['status'] ?? 'setup')) {
                'connected' => 'Connected','revoked' => 'Access removed',default => 'Setup pending'
            },
            'utcConnectedAt' => $this->utc((string) ($device['connected_at'] ?? '')),
            'utcLastSeenAt' => $this->utc((string) ($device['last_seen_at'] ?? '')),
            'relativeLastSeenAt' => $this->relativeTime($device['last_seen_at'] ?? null),
        ];
        return $device;
    }

    private function clientApp(array $client): string
    {
        $value = (string) ($client['client_icon'] ?? '');
        if (array_key_exists($value, self::CLIENT_APP_LABELS)) {
            return $value;
        }

        return match ($value) {
            'brand-chrome' => ($client['client_type'] ?? '') === 'extension' ? 'chrome-extension' : 'chrome',
            'brand-firefox' => ($client['client_type'] ?? '') === 'extension' ? 'firefox-addon' : 'firefox',
            'extension' => 'browser-extension',
            'cli' => 'cli',
            default => match ((string) ($client['client_type'] ?? 'web')) {
                'shortcut' => 'shortcut','api' => 'api','cli' => 'cli',default => 'web-app',
            },
        };
    }

    private function prepareEmailInbox(array $inbox): array
    {
        $inbox['active'] = empty($inbox['revoked_at']);
        $inbox['view'] = [
            'utcLastUsedAt' => $this->utc((string) ($inbox['last_used_at'] ?? '')),
            'relativeLastUsedAt' => $this->relativeTime($inbox['last_used_at'] ?? null),
        ];

        return $inbox;
    }

    private function prepareCapture(array $capture, bool $detail = false): array
    {
        $capture += [
            'title' => null,'text' => null,'url' => null,'extracted_text' => null,'deleted_at' => null,
            'status' => 'inbox','created_at' => '','type' => 'text','tags' => [],
            'attachments' => [],'visual_attachment_id' => null,
        ];
        $metadata = is_array($capture['metadata'] ?? null) ? $capture['metadata'] : [];
        $status = !empty($capture['deleted_at']) ? 'trash' : (string) ($capture['status'] ?? 'inbox');
        $timeValue = (string) ($status === 'trash' ? $capture['deleted_at'] : $capture['created_at']);
        $title = (string) ($capture['title'] ?: mb_strimwidth((string) ($capture['text'] ?: $capture['url'] ?: CaptureTitle::audioTranscript($capture) ?: 'Attachment'), 0, 90, '…'));
        $excerpt = trim((string) ($capture['text'] ?: ($capture['extracted_text'] ?? '')));
        $host = !empty($capture['url']) ? (string) parse_url((string) $capture['url'], PHP_URL_HOST) : '';
        $host = preg_replace('/^www\./i', '', $host) ?: $host;
        $processingAt = CaptureProcessing::nextAt(trim((string) $capture['url']), $metadata);
        $capture['view'] = [
            'icon' => match ((string) $capture['type']) {
                'url' => 'link','image' => 'image','audio' => 'voice',default => 'text'
            },
            'title' => $title,'url' => '/captures/' . urlencode((string) $capture['id']),'status' => $status,
            'statusLabel' => $status === 'trash' ? 'Trash' : ucfirst($status),'timeValue' => $timeValue,
            'utcTimeValue' => $this->utc($timeValue),'relativeTime' => $this->relativeTime($timeValue),
            'excerpt' => $excerpt ?: $title,
            'excerptHtml' => nl2br(htmlspecialchars($excerpt ?: $title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')),
            'host' => $host ?: 'Link',
            'previewFetchDue' => $status !== 'trash' && $processingAt !== null && $processingAt <= time(),
        ];
        return $detail ? $this->prepareCaptureDetail($capture, $metadata) : $capture;
    }

    private function prepareCaptureDetail(array $capture, array $metadata): array
    {
        $safeHttp = static fn (mixed $value): ?string => is_string($value) && preg_match('~^https?://~i', $value) ? $value : null;
        $sourceUrl = $safeHttp($metadata['source_url'] ?? null) ?? $safeHttp($metadata['referring_page_url'] ?? null) ?? $safeHttp($capture['url'] ?? null);
        $sourceTitle = trim((string) ($metadata['source_title'] ?? $metadata['referring_page_title'] ?? $metadata['page_title'] ?? ''));
        if ($sourceTitle === '' && $sourceUrl && $sourceUrl === $capture['url']) {
            $sourceTitle = trim((string) ($capture['title'] ?? ''));
        }
        $sourceDomain = trim((string) ($metadata['source_domain'] ?? ''));
        if ($sourceDomain === '' && $sourceUrl) {
            $sourceDomain = (string) (parse_url($sourceUrl, PHP_URL_HOST) ?? '');
        }
        $context = (string) ($metadata['browser_context'] ?? '');
        $method = (string) ($metadata['capture_method'] ?? '');
        if ($method === '') {
            $method = $capture['source'] === 'browser-extension' ? (str_contains($context, 'context-menu') ? 'browser-extension-context-menu' : 'browser-extension') : (string) $capture['source'];
        }

        $primaryImage = $primaryAudio = $previewAttachment = null;
        foreach ($capture['attachments'] as &$attachment) {
            $attachment['viewUrl'] = '/attachments/' . urlencode((string) $attachment['id']);
            $attachment['sizeKb'] = number_format((int) $attachment['size_bytes'] / 1024, 1, '.', ',');
            $kind = $attachment['kind'] ?? 'source';
            $mime = (string) $attachment['mime_type'];
            if ($kind === 'source' && !$primaryImage && $capture['type'] === 'image' && str_starts_with($mime, 'image/')) {
                $primaryImage = $attachment;
            }
            if ($kind === 'source' && !$primaryAudio && $capture['type'] === 'audio' && str_starts_with($mime, 'audio/')) {
                $primaryAudio = $attachment;
            }
            if ($kind === 'preview' && !$previewAttachment && !empty($attachment['available'])) {
                $previewAttachment = $attachment;
            }
        }
        unset($attachment);
        $remaining = array_values(array_filter(
            $capture['attachments'],
            static fn (array $attachment): bool =>
            ($attachment['kind'] ?? 'source') === 'source'
            && (!$primaryImage || $attachment['id'] !== $primaryImage['id'])
            && (!$primaryAudio || $attachment['id'] !== $primaryAudio['id']),
        ));
        $isTrashed = $capture['view']['status'] === 'trash';
        $linkPreview = is_array($metadata['link_preview'] ?? null) ? $metadata['link_preview'] : [];
        $captionText = (string) ($metadata['tiktok_captions']['text'] ?? '');
        $textMatchesTitle = !empty($capture['text']) && trim((string) $capture['text']) === trim((string) $capture['title']);
        $deviceLabel = trim((string) ($capture['device_name'] ?? '')) ?: match ((string) $capture['source']) {
            'web' => 'Catch Web','browser-extension' => 'Browser Extension','ios-shortcut' => 'iOS Shortcut',default => ucwords(str_replace(['-', '_'], ' ', (string) $capture['source']))
        };
        $previewTitle = trim((string) ($linkPreview['title'] ?? $capture['title'] ?? ''));
        $previewProvider = trim((string) ($linkPreview['provider_name'] ?? $sourceDomain));
        $previewAuthor = trim((string) ($linkPreview['author_name'] ?? ''));
        $trashExpires = $isTrashed ? date('Y-m-d H:i:s', strtotime((string) $capture['deleted_at'] . ' UTC +30 days')) : '';

        $filterMetadata = [];
        foreach (CaptureFilter::fieldValues($capture) as $field => $values) {
            $entries = [];
            foreach ($values as $label => $value) {
                if ($value !== '') {
                    $entries[] = [
                        'label' => is_string($label) ? $label : '',
                        'value' => $field === 'content' && mb_strlen($value) > 160 ? mb_substr($value, 0, 160) . "\u{2026}" : $value,
                    ];
                }
            }
            $filterMetadata[] = ['field' => CaptureFilter::FIELDS[$field], 'entries' => $entries];
        }

        $capture['view'] += [
            'filterMetadata' => $filterMetadata,
            'metadata' => $metadata,'utcCreatedAt' => $this->utc((string) $capture['created_at']),'isTrashed' => $isTrashed,
            'textHtml' => nl2br(htmlspecialchars((string) $capture['text'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')),
            'extractedTextHtml' => nl2br(htmlspecialchars((string) $capture['extracted_text'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')),
            'primaryImage' => $primaryImage,'primaryAudio' => $primaryAudio,'previewAttachment' => $previewAttachment,
            'tiktokCaptionsHtml' => nl2br(htmlspecialchars($captionText, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')),
            'urlIsPrimary' => !$primaryImage && !empty($capture['url']) && ($capture['type'] === 'url' || empty($capture['text']) || $textMatchesTitle),
            'remainingAttachments' => $remaining,'trashExpires' => $trashExpires,'utcTrashExpires' => $this->utc($trashExpires),
            'backRoute' => $isTrashed ? '/trash' : ($capture['status'] === 'archived' ? '/archive' : '/inbox'),
            'backLabel' => $isTrashed ? 'Trash' : ($capture['status'] === 'archived' ? 'Archived' : 'Inbox'),
            'deviceLabel' => $deviceLabel,'sourceUrl' => $sourceUrl,'sourceTitle' => $sourceTitle ?: $sourceDomain ?: $sourceUrl,
            'emailInboxId' => (string) ($capture['email_inbox_id'] ?? ''),
            'emailInboxName' => trim((string) ($capture['email_inbox_name'] ?? '')) ?: 'Email inbox',
            'emailInboxAddress' => trim((string) ($capture['email_inbox_address'] ?? '')),
            'emailFromAddress' => (string) ($capture['source'] ?? '') === 'email'
                ? trim((string) ($metadata['from'] ?? ''))
                : '',
            'linkedUrl' => $safeHttp($metadata['linked_url'] ?? null),
            'methodLabel' => match ($method) {
                'browser-extension-context-menu' => 'Browser Extension, Context Menu','browser-extension' => 'Browser Extension','ios-shortcut' => 'iOS Shortcut','web' => 'Catch Web',default => ucwords(str_replace(['-', '_'], ' ', $method))
            },
            'linkPreview' => ['title' => $previewTitle ?: (string) $capture['url'],'ariaTitle' => $previewTitle ?: 'captured link',
                'description' => trim((string) ($linkPreview['description'] ?? '')),'provider' => $previewProvider,
                'author' => $previewAuthor,'hasByline' => $previewProvider !== '' || $previewAuthor !== ''],
        ];
        return $capture;
    }

    private function flashMessages(): array
    {
        $messages = [];
        foreach (['error', 'success'] as $type) {
            $key = 'flash_' . $type;
            if (!empty($_SESSION[$key])) {
                $messages[] = ['type' => $type,'message' => (string) $_SESSION[$key]];
                unset($_SESSION[$key]);
            }
        }
        return $messages;
    }

    private function utc(?string $value): string
    {
        return $value ? str_replace(' ', 'T', substr($value, 0, 19)) . 'Z' : '';
    }
}
