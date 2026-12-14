<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Re-signs an RBIM SQL backup after its data lines were corrected by hand.
 *
 * The signature is an HMAC of the schema line and body keyed with the APP_KEY
 * of the system that will restore the file, exactly as
 * DatabaseBackupService writes it. Only someone holding that key can sign.
 */
class BackupSigner
{
    public const VERSION_LINE = '-- RBIM-BACKUP 1';

    public static function sign(string $sql, string $key): string
    {
        if (trim($key) === '') {
            throw new InvalidArgumentException('The application key is empty.');
        }

        [$schema, , $body] = self::split($sql);
        $signature = hash_hmac('sha256', $schema."\n".$body, $key);

        return self::VERSION_LINE."\n-- Schema: {$schema}\n-- Signature: {$signature}\n{$body}";
    }

    public static function isValid(string $sql, string $key): bool
    {
        [$schema, $signature, $body] = self::split($sql);

        return hash_equals(hash_hmac('sha256', $schema."\n".$body, $key), $signature);
    }

    /**
     * @return array{0: string, 1: string, 2: string}
     */
    private static function split(string $sql): array
    {
        $sql = preg_replace("/^\xEF\xBB\xBF/", '', $sql) ?? $sql;
        $sql = str_replace(["\r\n", "\r"], "\n", $sql);
        $lines = explode("\n", $sql);

        if (str_ends_with($sql, "\n")) {
            array_pop($lines);
        }

        if (($lines[0] ?? '') !== self::VERSION_LINE
            || preg_match('/^-- Schema: ([a-f0-9]{64})$/', $lines[1] ?? '', $schema) !== 1
            || preg_match('/^-- Signature: ([a-f0-9]{64})$/', $lines[2] ?? '', $signature) !== 1) {
            throw new InvalidArgumentException('This is not an RBIM SQL backup file.');
        }

        $body = implode("\n", array_slice($lines, 3))."\n";

        return [$schema[1], $signature[1], $body];
    }
}
