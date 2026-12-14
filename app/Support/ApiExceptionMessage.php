<?php

namespace App\Support;

use Throwable;

class ApiExceptionMessage
{
    public static function from(Throwable $exception): string
    {
        $message = trim($exception->getMessage());
        $message = preg_replace('/\s*\(Connection:.*$/s', '', $message) ?? $message;

        if (preg_match("/Out of range value for column 'pwd_id_number'/i", $message) === 1) {
            return 'PWD ID number must be exactly 16 digits.';
        }

        if (preg_match("/Out of range value for column '([^']+)'/i", $message, $match) === 1) {
            return ucfirst(str_replace('_', ' ', $match[1])).' is outside the range this field can store.';
        }

        if (preg_match("/Data too long for column '([^']+)'/i", $message, $match) === 1) {
            return ucfirst(str_replace('_', ' ', $match[1])).' is too long.';
        }

        return $message !== '' ? $message : 'Server Error';
    }
}
