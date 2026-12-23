<?php

declare(strict_types=1);

namespace KalimeroMK\EmailCheck\Data;

/**
 * Reads KEY=value pairs from a .env file.
 */
final class EnvFile
{
    /**
     * @return array<string, string> Empty when the file is missing or unreadable
     */
    public static function load(string $path): array
    {
        if (!is_file($path)) {
            return [];
        }

        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $env = [];

        foreach ($lines === false ? [] : $lines as $line) {
            if (str_starts_with(trim($line), '#') || !str_contains($line, '=')) {
                continue;
            }

            [$key, $value] = explode('=', $line, 2);
            $env[trim($key)] = self::parseValue($value);
        }

        return $env;
    }

    /**
     * Strips quotes and inline comments. In an unquoted value a comment starts at
     * a "#" that follows whitespace, so "pass#word" is kept whole.
     */
    private static function parseValue(string $value): string
    {
        if (preg_match('/^\s*(["\'])(.*?)\1\s*(?:\s#.*)?$/', $value, $matches) === 1) {
            return $matches[2];
        }

        return trim((string) preg_replace('/\s#.*$/', '', $value));
    }
}
