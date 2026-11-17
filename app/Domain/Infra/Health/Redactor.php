<?php

namespace App\Domain\Infra\Health;

/**
 * Masks credentials in log samples before they are stored (spec §5.3).
 */
class Redactor
{
    public function redact(string $text): string
    {
        // Keep the key name and separator (quotes included, e.g. JSON `"jwtSecret":"..."`), drop the value
        // (including a Bearer/Basic scheme word).
        $text = preg_replace(
            '/((?:secret|password|passwd|token|key|authorization|jwt)(["\']?\s*[:=]\s*["\']?))(?:(?:bearer|basic)\s+)?[^"\'\s,}]+/i',
            '$1***',
            $text,
        ) ?? $text;

        // Long base64 / hex runs ("/" excluded so ordinary URI paths survive).
        return preg_replace('/[0-9a-f]{32,}|[A-Za-z0-9+]{32,}={0,2}/i', '***', $text) ?? $text;
    }
}
