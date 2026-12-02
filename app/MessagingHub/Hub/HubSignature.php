<?php

namespace App\MessagingHub\Hub;

use Illuminate\Http\Request;

/**
 * Valida las peticiones que hace el hub (webhooks y herramientas del bot):
 * X-Hub-Signature = "sha256=" + HMAC-SHA256("{X-Hub-Timestamp}.{cuerpo}", secreto de la empresa en el hub).
 */
final class HubSignature
{
    public const TOLERANCE_SECONDS = 300;

    public static function isValid(Request $request): bool
    {
        $secret = (string) setting('whatsapp.hub_webhook_secret');
        $timestamp = (int) $request->header('X-Hub-Timestamp');
        $signature = (string) $request->header('X-Hub-Signature');

        if ($secret === '' || $timestamp === 0 || $signature === '' || abs(time() - $timestamp) > self::TOLERANCE_SECONDS) {
            return false;
        }

        return hash_equals(self::sign($request->getContent(), $secret, $timestamp), $signature);
    }

    public static function sign(string $body, string $secret, int $timestamp): string
    {
        return 'sha256='.hash_hmac('sha256', $timestamp.'.'.$body, $secret);
    }
}
