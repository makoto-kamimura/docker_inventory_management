<?php

namespace App\Mcp;

/**
 * ツールの入力の JSON Schema の検査。ツールの inputSchema で使う範囲だけを扱う
 * (type・enum・const・minLength・maxLength・minimum・maximum・pattern・format (date / date-time / time / uuid)・
 * properties・required・additionalProperties: false・items・minItems・maxItems・uniqueItems)。
 * 依存を増やさないために自前で持つ (README の決定事項)
 */
class Schema
{
    /**
     * @return list<array{path: string, message: string}> 合わない箇所 (空なら合う)
     */
    public static function validate(mixed $value, array $schema, string $path = ''): array
    {
        $errors = [];
        $where = $path === '' ? '(引数)' : $path;

        if (isset($schema['type'])) {
            $types = (array) $schema['type'];
            $ok = false;
            foreach ($types as $t) {
                if (self::isType($value, $t)) {
                    $ok = true;
                    break;
                }
            }
            if (! $ok) {
                return [['path' => $where, 'message' => implode(' か ', $types).' で指定してください']];
            }
        }
        if ($value === null) {
            return [];
        }

        if (array_key_exists('const', $schema) && $value !== $schema['const']) {
            $errors[] = ['path' => $where, 'message' => json_encode($schema['const']).' だけを指定できます'];
        }
        if (isset($schema['enum']) && ! in_array($value, $schema['enum'], true)) {
            $errors[] = ['path' => $where, 'message' => '次のどれかにしてください: '.implode(', ', array_map(fn ($v) => json_encode($v, JSON_UNESCAPED_UNICODE), $schema['enum']))];
        }

        if (is_string($value)) {
            $len = mb_strlen($value);
            if (isset($schema['minLength']) && $len < $schema['minLength']) {
                $errors[] = ['path' => $where, 'message' => "{$schema['minLength']} 文字以上にしてください"];
            }
            if (isset($schema['maxLength']) && $len > $schema['maxLength']) {
                $errors[] = ['path' => $where, 'message' => "{$schema['maxLength']} 文字以内にしてください"];
            }
            if (isset($schema['pattern']) && ! preg_match('/'.str_replace('/', '\/', $schema['pattern']).'/u', $value)) {
                $errors[] = ['path' => $where, 'message' => '形式が正しくありません'];
            }
            if (isset($schema['format']) && ! self::matchesFormat($value, $schema['format'])) {
                $errors[] = ['path' => $where, 'message' => self::formatHint($schema['format'])];
            }
        }

        if (is_int($value) || is_float($value)) {
            if (isset($schema['minimum']) && $value < $schema['minimum']) {
                $errors[] = ['path' => $where, 'message' => "{$schema['minimum']} 以上にしてください"];
            }
            if (isset($schema['maximum']) && $value > $schema['maximum']) {
                $errors[] = ['path' => $where, 'message' => "{$schema['maximum']} 以下にしてください"];
            }
        }

        if (is_array($value) && array_is_list($value) && self::declares($schema, 'array')) {
            if (isset($schema['minItems']) && count($value) < $schema['minItems']) {
                $errors[] = ['path' => $where, 'message' => "{$schema['minItems']} 個以上にしてください"];
            }
            if (isset($schema['maxItems']) && count($value) > $schema['maxItems']) {
                $errors[] = ['path' => $where, 'message' => "{$schema['maxItems']} 個以内にしてください"];
            }
            if (! empty($schema['uniqueItems']) && count($value) !== count(array_unique(array_map('serialize', $value)))) {
                $errors[] = ['path' => $where, 'message' => '同じ値を重ねないでください'];
            }
            if (isset($schema['items']) && is_array($schema['items'])) {
                foreach ($value as $i => $v) {
                    array_push($errors, ...self::validate($v, $schema['items'], "{$path}[{$i}]"));
                }
            }
        } elseif (is_array($value) && self::declares($schema, 'object')) {
            $props = (array) ($schema['properties'] ?? []);
            foreach ((array) ($schema['required'] ?? []) as $name) {
                if (! array_key_exists($name, $value)) {
                    $errors[] = ['path' => self::join($path, $name), 'message' => '必須です'];
                }
            }
            foreach ($value as $name => $v) {
                $name = (string) $name;
                if (isset($props[$name])) {
                    array_push($errors, ...self::validate($v, (array) $props[$name], self::join($path, $name)));
                } elseif (($schema['additionalProperties'] ?? true) === false) {
                    $errors[] = ['path' => self::join($path, $name), 'message' => '知らない引数です'];
                }
            }
        }

        return $errors;
    }

    private static function declares(array $schema, string $type): bool
    {
        return in_array($type, (array) ($schema['type'] ?? []), true);
    }

    private static function join(string $path, string $name): string
    {
        return $path === '' ? $name : "{$path}.{$name}";
    }

    private static function isType(mixed $v, string $t): bool
    {
        return match ($t) {
            'string' => is_string($v),
            'integer' => is_int($v),
            'number' => is_int($v) || is_float($v),
            'boolean' => is_bool($v),
            'null' => $v === null,
            // JSON のオブジェクトは連想配列 (空のオブジェクト {} は空の配列) として読む
            'object' => is_array($v) && ($v === [] || ! array_is_list($v)),
            'array' => is_array($v) && array_is_list($v),
            default => false,
        };
    }

    public static function matchesFormat(string $v, string $format): bool
    {
        return match ($format) {
            'date' => (bool) preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1]),
            'date-time' => (bool) preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:\d{2})$/', $v)
                && strtotime($v) !== false && checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4)),
            'time' => (bool) preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v),
            'uuid' => (bool) preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', $v),
            default => true,
        };
    }

    private static function formatHint(string $format): string
    {
        return match ($format) {
            'date' => 'YYYY-MM-DD の日付にしてください',
            'date-time' => 'オフセット付きの ISO 8601 の日時にしてください (例 2026-12-01T09:00:00+09:00)',
            'time' => 'HH:MM の時刻にしてください',
            'uuid' => 'UUID にしてください',
            default => '形式が正しくありません',
        };
    }
}
