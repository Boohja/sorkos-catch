<?php

declare(strict_types=1);

namespace Catch\Support;

use InvalidArgumentException;

final class CaptureFilter
{
    public const FIELDS = [
        'content' => 'Content',
        'title' => 'Title',
        'url' => 'URL',
        'domain' => 'Domain',
        'source' => 'Source',
        'device' => 'Device',
        'attachment' => 'Attachment',
    ];
    public const OPERATORS = [
        'contains' => 'contains',
        'starts_with' => 'starts with',
        'ends_with' => 'ends with',
        'not_contains' => 'does not contain',
        'is' => 'is',
        'is_not' => 'is not',
        'is_image' => 'is image',
        'is_audio' => 'is audio',
        'is_file' => 'is file',
        'is_empty' => 'is empty',
        'is_not_empty' => 'is not empty',
    ];

    private const TEXT_OPERATORS = ['contains', 'starts_with', 'ends_with', 'not_contains'];
    public const DEVICE_OPERATORS = ['is', 'is_not'];
    private const ATTACHMENT_TYPES = ['is_image' => 'image', 'is_audio' => 'audio', 'is_file' => 'file'];
    private const EMPTY_OPERATORS = ['is_empty', 'is_not_empty'];
    private const LEGACY_EXCLUSIONS = ['not_contains' => 'contains', 'is_not' => 'is'];

    public static function upgradeCondition(array $condition): array
    {
        $operator = self::value($condition['operator'] ?? '');
        if (!array_key_exists('exclude', $condition) && isset(self::LEGACY_EXCLUSIONS[$operator])
            && in_array($condition['weight'] ?? null, [0, '0'], true)) {
            // Previous versions vetoed the inverse of these comparisons.
            $condition['operator'] = self::LEGACY_EXCLUSIONS[$operator];
            $condition['exclude'] = true;
        }
        return $condition;
    }

    public static function operatorsForField(string $field): array
    {
        if (!isset(self::FIELDS[$field])) {
            return [];
        }
        $operators = match ($field) {
            'device' => [...self::TEXT_OPERATORS, ...self::DEVICE_OPERATORS],
            'attachment' => array_keys(self::ATTACHMENT_TYPES),
            default => self::TEXT_OPERATORS,
        };
        return [...$operators, ...self::EMPTY_OPERATORS];
    }

    public static function requiresValue(string $operator): bool
    {
        return !in_array($operator, self::EMPTY_OPERATORS, true) && !isset(self::ATTACHMENT_TYPES[$operator]);
    }

    public static function incomplete(array $condition): bool
    {
        return self::requiresValue($condition['operator']) && $condition['term'] === '';
    }

    public static function draft(array $input, bool $saving = false): array
    {
        $name = self::value($input['name'] ?? '');
        $threshold = filter_var($input['threshold'] ?? null, FILTER_VALIDATE_INT);
        if ($threshold === false || $threshold < 1 || $threshold > 60) {
            throw new InvalidArgumentException('Choose a threshold from 1 to 60 points.');
        }
        if ($saving && ($name === '' || mb_strlen($name) > 120)) {
            throw new InvalidArgumentException('Enter a filter name of up to 120 characters.');
        }
        $rows = $input['conditions'] ?? [];
        if (!is_array($rows) || count($rows) > 20) {
            throw new InvalidArgumentException('Add up to 20 conditions.');
        }
        $conditions = $seen = [];
        foreach ($rows as $condition) {
            if (!is_array($condition)) {
                throw new InvalidArgumentException('Choose a field, comparison, and strength for each condition.');
            }
            $condition = self::upgradeCondition($condition);
            $field = self::value($condition['field'] ?? '');
            $operator = self::value($condition['operator'] ?? '');
            $term = self::requiresValue($operator) ? self::value($condition['term'] ?? '') : '';
            $exclude = ($condition['exclude'] ?? false) === true;
            $weight = $exclude ? 0 : filter_var($condition['weight'] ?? null, FILTER_VALIDATE_INT);
            if (!in_array($operator, self::operatorsForField($field), true) || mb_strlen($term) > 250
                || $weight === false || (!$exclude && ($weight < 1 || $weight > 3))) {
                throw new InvalidArgumentException('Choose a valid field, comparison, and strength. Search text can be up to 250 characters.');
            }
            $deviceIdentity = in_array($operator, self::DEVICE_OPERATORS, true);
            if ($deviceIdentity && $term !== '') {
                if (!preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/i', $term)) {
                    throw new InvalidArgumentException('Choose a device from your account.');
                }
                $term = strtolower($term);
            }
            $row = compact('field', 'operator', 'term', 'weight', 'exclude');
            if (self::incomplete($row)) {
                if ($saving) {
                    throw new InvalidArgumentException($deviceIdentity ? 'Choose a device for each device comparison.'
                        : 'Enter search text for each text comparison.');
                }
            } else {
                $key = $field . ':' . $operator . ':' . (int) $exclude . ':' . mb_convert_case($term, MB_CASE_FOLD, 'UTF-8');
                if (isset($seen[$key])) {
                    throw new InvalidArgumentException('Each condition can only be used once.');
                }
                $seen[$key] = true;
            }
            $conditions[] = $row;
        }
        if (($saving || ($conditions && !array_filter($conditions, self::incomplete(...))))
            && $threshold > array_sum(array_column($conditions, 'weight'))) {
            throw new InvalidArgumentException('Set a threshold that the positive conditions can reach.');
        }
        $tags = self::tags($input['tags'] ?? []);
        $actionId = self::value($input['action_id'] ?? '');
        $stopProcessing = ($input['stop_processing'] ?? false) === true;
        if ($saving && !$tags && $actionId === '' && !$stopProcessing) {
            throw new InvalidArgumentException('Choose at least one effect.');
        }
        return [
            'name' => $name, 'enabled' => ($input['enabled'] ?? false) === true,
            'threshold' => $threshold, 'conditions' => $conditions,
            'tags' => $tags, 'action_id' => $actionId ?: null, 'stop_processing' => $stopProcessing,
        ];
    }

    /** The named values are also displayed in the capture's metadata section. */
    public static function fieldValues(array $capture): array
    {
        $url = trim((string) ($capture['url'] ?? ''));
        $metadata = $capture['metadata'] ?? [];
        $fields = [
            'content' => [
                'Captured text' => $capture['text'] ?? null,
                'Extracted text' => $capture['extracted_text'] ?? null,
                'Preview description' => $metadata['link_preview']['description'] ?? null,
                'Captions' => $metadata['tiktok_captions']['text'] ?? null,
            ],
            'title' => [
                'Capture title' => $capture['title'] ?? null,
                'Preview title' => $metadata['link_preview']['title'] ?? null,
            ],
            'url' => [$url],
            'domain' => [parse_url($url, PHP_URL_HOST) ?: ($metadata['source_domain'] ?? null)],
            'source' => [$capture['source'] ?? null],
            'device' => [$capture['physical_device_name'] ?? null],
            'attachment' => self::attachmentTypes($capture['attachments'] ?? []),
        ];

        return array_map(
            static fn (array $values): array => array_map(
                static fn ($value): string => is_string($value) ? trim($value) : '',
                $values,
            ),
            $fields,
        );
    }

    public static function evaluate(array $filter, array $capture): array
    {
        $fields = self::fieldValues($capture);
        $score = 0;
        $excluded = false;
        $complete = true;
        $conditions = [];
        $normalized = [];
        foreach ($filter['conditions'] as $condition) {
            ['field' => $field, 'operator' => $operator, 'term' => $term, 'weight' => $weight] = $condition;
            if (self::incomplete($condition)) {
                $complete = false;
                continue;
            }
            $normalized[$field] ??= array_map(
                static fn (string $value): string => mb_convert_case($value, MB_CASE_FOLD, 'UTF-8'),
                array_filter($fields[$field], static fn (string $value): bool => $value !== ''),
            );
            $values = $normalized[$field];
            $found = match ($operator) {
                'is' => strtolower((string) ($capture['physical_device_id'] ?? '')) === $term,
                'is_not' => strtolower((string) ($capture['physical_device_id'] ?? '')) !== $term,
                'is_empty' => $values === [],
                'is_not_empty' => $values !== [],
                'is_image', 'is_audio', 'is_file' => in_array(self::ATTACHMENT_TYPES[$operator], $values, true),
                'not_contains' => !self::textMatches($values, $operator, mb_convert_case($term, MB_CASE_FOLD, 'UTF-8')),
                default => self::textMatches($values, $operator, mb_convert_case($term, MB_CASE_FOLD, 'UTF-8')),
            };
            $exclude = ($condition['exclude'] ?? false) === true;
            $violated = $exclude && $found;
            $matched = $found;
            $points = $matched && !$exclude ? $weight : 0;
            $score += $points;
            $excluded = $excluded || $violated;
            $conditions[] = $condition + compact('matched', 'violated', 'points');
        }
        $applies = $complete && !$excluded && $score >= $filter['threshold'];
        return compact('conditions', 'score', 'excluded', 'complete', 'applies');
    }

    /** Equal scores retain the supplied creation order. */
    public static function rankedMatches(array $rules, array $capture): array
    {
        $matches = [];
        foreach ($rules as $rule) {
            $result = self::evaluate($rule, $capture);
            if ($result['applies']) {
                $matches[] = ['rule' => $rule, 'score' => $result['score']];
            }
        }
        usort($matches, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);
        return array_column($matches, 'rule');
    }

    private static function textMatches(array $values, string $operator, string $needle): bool
    {
        foreach ($values as $value) {
            if (match ($operator) {
                'starts_with' => str_starts_with($value, $needle),
                'ends_with' => str_ends_with($value, $needle),
                default => str_contains($value, $needle),
            }) {
                return true;
            }
        }
        return false;
    }

    private static function attachmentTypes(array $attachments): array
    {
        $types = [];
        foreach ($attachments as $attachment) {
            if (($attachment['kind'] ?? 'source') !== 'source') {
                continue;
            }
            $mime = strtolower((string) ($attachment['mime_type'] ?? ''));
            $type = match (true) {
                str_starts_with($mime, 'image/') => 'image',
                str_starts_with($mime, 'audio/') => 'audio',
                default => 'file',
            };
            $types[$type] = true;
        }
        return array_keys($types);
    }

    private static function tags(mixed $value): array
    {
        $labels = [];
        $entries = is_array($value) ? $value : explode(',', self::value($value));
        foreach ($entries as $label) {
            $name = self::value($label);
            // Older clients submit a comma-separated string and may leave a trailing comma.
            if (!is_array($value) && $name === '') {
                continue;
            }
            $key = mb_strtolower(TagName::validate($name));
            $labels[$key] = $key;
            if (count($labels) > 20) {
                throw new InvalidArgumentException('Use up to 20 tags.');
            }
        }
        return array_values($labels);
    }

    private static function value(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }
}
