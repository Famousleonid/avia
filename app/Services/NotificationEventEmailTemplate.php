<?php

namespace App\Services;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class NotificationEventEmailTemplate
{
    public const SIZES = [10, 13, 16, 18, 24, 32, 48];

    public const VARIABLE_PATTERN = '/\{([a-zA-Z0-9_.]+)\}/';

    public static function validated(array $data): array
    {
        $json = $data['email_body_rich_template'] ?? null;
        if ($json === null) {
            return $data;
        }

        $runs = json_decode($json, true);
        $field = 'email_body_rich_template';
        if (! is_array($runs) || ! array_is_list($runs)) {
            throw ValidationException::withMessages([$field => 'The email formatting is invalid.']);
        }

        Validator::make([$field => $runs], [
            $field => ['array', 'max:1000'],
            "$field.*" => ['array:text,color,size,bold'],
            "$field.*.text" => ['present', 'string', 'max:10000'],
            "$field.*.color" => ['nullable', 'string', 'regex:/^#[a-f0-9]{6}$/iD'],
            "$field.*.size" => ['nullable', 'integer', Rule::in(self::SIZES)],
            "$field.*.bold" => ['nullable', 'boolean'],
        ])->validate();

        $body = implode('', array_column($runs, 'text'));
        if (mb_strlen($body) > 10000) {
            throw ValidationException::withMessages([$field => 'The email message may not exceed 10000 characters.']);
        }

        $data['email_body_template'] = trim($body) === '' ? null : $body;
        $data[$field] = $data['email_body_template'] === null ? null : $runs;

        return $data;
    }

    public static function render(string $template, array $runs, array $variables): string
    {
        preg_match_all(self::VARIABLE_PATTERN, $template, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $html = '';
        $offset = 0;
        $cursor = 0;
        $matchIndex = 0;

        foreach ($runs as $run) {
            $end = $offset + strlen($run['text']);
            $text = '';
            // If a field spans runs, give its value the style of the opening brace.
            while (isset($matches[$matchIndex]) && $matches[$matchIndex][0][1] < $end) {
                [[$token, $start], [$key]] = $matches[$matchIndex++];
                $text .= substr($template, $cursor, $start - $cursor).($variables[$key] ?? '');
                $cursor = $start + strlen($token);
            }
            if ($cursor < $end) {
                $text .= substr($template, $cursor, $end - $cursor);
                $cursor = $end;
            }
            $offset = $end;
            if ($text !== '') {
                $html .= self::formatText($text, $run);
            }
        }

        return self::wrap($html);
    }

    public static function plainPreview(string $body): string
    {
        return self::wrap(self::formatText($body, []));
    }

    private static function formatText(string $text, array $run): string
    {
        $styles = [];
        if (preg_match('/^#[a-f0-9]{6}$/iD', (string) ($run['color'] ?? ''))) {
            $styles[] = 'color:'.$run['color'];
        }
        if (in_array((int) ($run['size'] ?? 0), self::SIZES, true)) {
            $styles[] = 'font-size:'.(int) $run['size'].'px';
        }
        if (! empty($run['bold'])) {
            $styles[] = 'font-weight:700';
        }
        $text = nl2br(e($text), false);

        return $styles ? '<span style="'.implode(';', $styles).'">'.$text.'</span>' : $text;
    }

    private static function wrap(string $html): string
    {
        return '<div style="font-family:Arial,sans-serif;font-size:16px;line-height:1.5;color:#212529;white-space:pre-wrap;overflow-wrap:anywhere">'
            .str_replace(["\r", "\n"], '', $html).'</div>';
    }
}
