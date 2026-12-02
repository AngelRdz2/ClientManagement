<?php

namespace App\Services\Messaging;

use Carbon\CarbonImmutable;

/**
 * Ventana horaria en la que se permite enviar mensajes de cobranza (system_settings: communication.collection_send_*).
 */
final class CollectionWindow
{
    /** ¿La hora actual está dentro de la ventana permitida para mensajes de cobranza? */
    public static function isOpen(?CarbonImmutable $at = null): bool
    {
        $at ??= CarbonImmutable::now((string) setting('hours.timezone', config('app.timezone')));
        $from = (string) setting('communication.collection_send_from', '08:00');
        $until = (string) setting('communication.collection_send_until', '19:00');
        $time = $at->format('H:i');

        return $time >= $from && $time < $until;
    }

    /** Segundos hasta que abra la ventana de cobranza. */
    public static function secondsUntilOpen(): int
    {
        $tz = (string) setting('hours.timezone', config('app.timezone'));
        $now = CarbonImmutable::now($tz);
        [$h, $m] = array_map('intval', explode(':', (string) setting('communication.collection_send_from', '08:00')));
        $open = $now->setTime($h, $m);
        if ($open->lte($now)) {
            $open = $open->addDay();
        }

        return max(60, (int) $now->diffInSeconds($open));
    }
}
