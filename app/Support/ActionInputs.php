<?php

declare(strict_types=1);

namespace Catch\Support;

use InvalidArgumentException;
use JsonException;

final class ActionInputs
{
    private const MAX_STEPS = 20;
    private const MAX_OPTIONS = 50;
    private const MAX_TEXT = 4000;

    public static function decode(string $json): array
    {
        if (strlen($json) > 1024 * 1024) {
            throw new InvalidArgumentException('The custom inputs are too large.');
        }
        try {
            $value = json_decode($json, true, 12, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidArgumentException('The custom inputs could not be read.');
        }
        if (!is_array($value)) {
            throw new InvalidArgumentException('The custom inputs could not be read.');
        }
        return $value;
    }

    public static function definition(array $draft): array
    {
        if (!array_is_list($draft) || count($draft) > self::MAX_STEPS) {
            throw new InvalidArgumentException('An action can have up to 20 custom inputs.');
        }

        $inputs = [];
        foreach ($draft as $step) {
            $id = $step['id'] ?? null;
            $type = $step['type'] ?? null;
            if (!is_int($id) || $id < 1 || $id > 1000000 || isset($inputs[$id])
                || !in_array($type, ['text', 'number', 'select', 'multiselect'], true)) {
                throw new InvalidArgumentException('Each custom input needs a unique positive ID and a supported type.');
            }

            $options = [];
            if (in_array($type, ['select', 'multiselect'], true)) {
                $choices = $step['options'] ?? null;
                if (!is_array($choices) || !array_is_list($choices) || !$choices || count($choices) > self::MAX_OPTIONS) {
                    throw new InvalidArgumentException("Input {$id} needs between 1 and 50 choices.");
                }
                $seen = [];
                foreach ($choices as $choice) {
                    $value = self::field($choice['value'] ?? null, 200);
                    $label = self::field($choice['label'] ?? null, 200);
                    if ($value === '' || $label === '' || isset($seen[$value])) {
                        throw new InvalidArgumentException("Enter a unique value and a label for each choice in input {$id}.");
                    }
                    $seen[$value] = true;
                    $options[] = ['value' => $value, 'label' => $label];
                }
            }

            $inputs[$id] = [
                'id' => $id,
                'title' => self::field($step['title'] ?? '', 120),
                'description' => self::field($step['description'] ?? '', 1000),
                'type' => $type,
                'options' => $options,
            ];
        }

        return array_values($inputs);
    }

    public static function values(array $inputs, array $submitted): array
    {
        if (count($submitted) !== count($inputs)) {
            throw new InvalidArgumentException('The action inputs changed or are incomplete. Reopen the action and try again.');
        }
        $values = [];
        foreach ($inputs as $step) {
            $id = $step['id'];
            $value = $submitted[$id] ?? null;
            $options = array_column($step['options'], 'value');
            $values[$id] = match ($step['type']) {
                'text' => is_string($value) && trim($value) !== '' && mb_strlen($value) <= self::MAX_TEXT ? $value : null,
                'number' => (is_int($value) || is_float($value)) && is_finite((float) $value) ? $value : null,
                'select' => in_array($value, $options, true) ? $value : null,
                'multiselect' => self::selectedOptions($value, $options),
                default => null,
            };
            if ($values[$id] === null) {
                throw new InvalidArgumentException("Enter a valid value for input {$id} and try again.");
            }
        }
        return $values;
    }

    private static function selectedOptions(mixed $value, array $options): ?array
    {
        if (!is_array($value) || !array_is_list($value) || !$value || count($value) > count($options)) {
            return null;
        }
        $selected = [];
        foreach ($value as $item) {
            if (!in_array($item, $options, true) || in_array($item, $selected, true)) {
                return null;
            }
            $selected[] = $item;
        }
        return $selected;
    }

    private static function field(mixed $value, int $maxLength): string
    {
        if (!is_string($value) || mb_strlen($value) > $maxLength) {
            throw new InvalidArgumentException("Custom input fields may contain up to {$maxLength} characters.");
        }
        return trim($value);
    }
}
