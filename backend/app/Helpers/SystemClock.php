<?php

namespace App\Helpers;

use App\Models\SystemSettings;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * SystemClock – resolves "now" and "today" using the admin-configured
 * system_date / system_time settings with an explicit UTC anchor.
 * Falls back to real wall-clock time when no override is set, the
 * anchor is missing, or production disallows virtual clock.
 */
class SystemClock
{
    private static $settingsCache = null;

    private static bool $missingAnchorLogged = false;

    public static function clearCache(): void
    {
        self::$settingsCache = null;
    }

    /**
     * Virtual overrides are off in production unless explicitly allowed.
     */
    public static function virtualClockAllowed(): bool
    {
        if (! app()->environment('production')) {
            return true;
        }

        return filter_var(env('ALLOW_VIRTUAL_SYSTEM_CLOCK', false), FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Whether a non-empty date+time override is stored (regardless of allow-flag).
     */
    public static function overrideActive(): bool
    {
        $settings = self::loadSettings();
        $date = self::stringValue($settings['date'] ?? null);
        $time = self::stringValue($settings['time'] ?? null);

        return $date !== '' && $time !== '';
    }

    /**
     * Atomically set or clear the virtual clock.
     * Pass null/empty date or time to clear all three keys.
     */
    public static function applyOverride(?string $date, ?string $time): void
    {
        $date = $date !== null ? trim($date) : '';
        $time = $time !== null ? trim($time) : '';

        DB::transaction(function () use ($date, $time) {
            if ($date === '' || $time === '') {
                SystemSettings::set('system_date', '', 'Virtual system date for simulation', 'string');
                SystemSettings::set('system_time', '', 'Virtual system time for simulation', 'string');
                SystemSettings::set('system_clock_anchored_at', '', 'UTC ISO-8601 anchor for virtual system clock', 'string');

                return;
            }

            $anchoredAt = Carbon::now('UTC')->toIso8601String();

            SystemSettings::set('system_date', $date, 'Virtual system date for simulation', 'string');
            SystemSettings::set('system_time', $time, 'Virtual system time for simulation', 'string');
            SystemSettings::set(
                'system_clock_anchored_at',
                $anchoredAt,
                'UTC ISO-8601 anchor for virtual system clock',
                'string'
            );
        });

        self::clearCache();
    }

    /**
     * Return the virtual "now" as a Carbon instance.
     */
    public static function now(): Carbon
    {
        if (! self::virtualClockAllowed()) {
            return Carbon::now();
        }

        $settings = self::loadSettings();
        $date = self::stringValue($settings['date'] ?? null);
        $time = self::stringValue($settings['time'] ?? null);
        $anchoredAt = self::stringValue($settings['anchor'] ?? null);

        if ($date === '' || $time === '') {
            return Carbon::now();
        }

        if ($anchoredAt === '') {
            self::logMissingAnchorOnce();

            return Carbon::now();
        }

        try {
            $anchor = Carbon::parse($anchoredAt)->utc();
        } catch (\Throwable) {
            self::logMissingAnchorOnce();

            return Carbon::now();
        }

        $base = Carbon::parse("{$date} {$time}", config('app.timezone'));
        $elapsedSeconds = abs(Carbon::now('UTC')->diffInSeconds($anchor));

        return $base->copy()->addSeconds($elapsedSeconds);
    }

    /**
     * Return the virtual "today" (start of day) as a Carbon instance.
     */
    public static function today(): Carbon
    {
        return static::now()->startOfDay();
    }

    /**
     * Return just the virtual current time string (HH:MM:SS).
     */
    public static function timeString(): string
    {
        return static::now()->toTimeString();
    }

    /**
     * Return just the virtual current date string (YYYY-MM-DD).
     */
    public static function dateString(): string
    {
        return static::today()->toDateString();
    }

    private static function loadSettings(): array
    {
        if (self::$settingsCache === null) {
            $settings = SystemSettings::whereIn('key', [
                'system_date',
                'system_time',
                'system_clock_anchored_at',
            ])->get();

            self::$settingsCache = [
                'date' => $settings->where('key', 'system_date')->first(),
                'time' => $settings->where('key', 'system_time')->first(),
                'anchor' => $settings->where('key', 'system_clock_anchored_at')->first(),
            ];
        }

        return self::$settingsCache;
    }

    private static function stringValue(?SystemSettings $setting): string
    {
        if ($setting === null) {
            return '';
        }

        $value = $setting->getRawOriginal('value') ?? $setting->getAttributes()['value'] ?? '';

        if (! is_string($value)) {
            $value = is_scalar($value) ? (string) $value : '';
        }

        return trim($value);
    }

    private static function logMissingAnchorOnce(): void
    {
        if (self::$missingAnchorLogged) {
            return;
        }

        self::$missingAnchorLogged = true;
        Log::warning('SystemClock: system_date/system_time set without valid system_clock_anchored_at; using wall clock.');
    }
}
