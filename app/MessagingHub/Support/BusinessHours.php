<?php

namespace App\MessagingHub\Support;

use Carbon\CarbonImmutable;

/**
 * Horario de atención configurable (system_settings: hours.schedule).
 */
final class BusinessHours
{
    private const DAYS = ['mon' => 'Lun', 'tue' => 'Mar', 'wed' => 'Mié', 'thu' => 'Jue', 'fri' => 'Vie', 'sat' => 'Sáb', 'sun' => 'Dom'];

    public static function isOpen(?CarbonImmutable $at = null): bool
    {
        $at ??= CarbonImmutable::now((string) setting('hours.timezone', config('app.timezone')));
        $schedule = (array) setting('hours.schedule', []);
        $day = strtolower($at->format('D'));
        $range = $schedule[$day] ?? null;

        if (! is_array($range) || count($range) !== 2 || ! $range[0] || ! $range[1]) {
            return false;
        }

        $time = $at->format('H:i');

        return $time >= $range[0] && $time < $range[1];
    }

    /** Texto legible: "Lun–Vie 08:00–17:00 · Sáb 08:00–12:00" */
    public static function describe(): string
    {
        $schedule = (array) setting('hours.schedule', []);
        $groups = [];

        foreach (self::DAYS as $key => $label) {
            $range = $schedule[$key] ?? null;
            $text = is_array($range) && ($range[0] ?? null) && ($range[1] ?? null) ? $range[0].'–'.$range[1] : null;
            if ($text === null) {
                continue;
            }
            $last = array_key_last($groups);
            if ($last !== null && $groups[$last]['text'] === $text && $groups[$last]['end_index'] === array_search($key, array_keys(self::DAYS)) - 1) {
                $groups[$last]['end'] = $label;
                $groups[$last]['end_index']++;
            } else {
                $groups[] = ['start' => $label, 'end' => $label, 'text' => $text, 'end_index' => array_search($key, array_keys(self::DAYS))];
            }
        }

        return collect($groups)
            ->map(fn ($g) => ($g['start'] === $g['end'] ? $g['start'] : $g['start'].'–'.$g['end']).' '.$g['text'])
            ->implode(' · ') ?: 'No definido';
    }
}
