# Patch brief: SystemClock skew (launchr-php image)

For the main LAUNCHR repo that builds `ghcr.io/springboardph/launchr-php`. Synctalents (`hris.synctalents.com`) hit this in production after cutover. Attendance clock-in/out uses `SystemClock`, not `Carbon::now()`, so a bad virtual clock writes wrong punch times.

## Symptom

- Host / Laravel `APP_TIMEZONE` = `Asia/Manila`, wall clock correct.
- `SystemClock::now()` ~8 hours ahead of Manila (e.g. real 11:56, clock 19:55).
- Employees see the wrong time on the clock page; punches store that skewed time.

## Immediate mitigation (already done on Synctalents)

Do not wait for a new image if punches are live.

```bash
docker exec synctalents-launchr-php-1 php artisan tinker --execute='
use App\Models\SystemSettings;
foreach (["system_date", "system_time"] as $key) {
    $row = SystemSettings::where("key", $key)->first();
    if ($row) { $row->value = ""; $row->save(); }
}
'
docker compose -f /home/dev/synctalents-launchr/compose.yaml restart php queue scheduler
```

Notes:

- `system_settings.value` is `NOT NULL` — use `""`, not `null`.
- Empty `system_date` / `system_time` makes `SystemClock` fall back to `Carbon::now()`.
- Long-lived PHP processes cache settings in `SystemClock::$settingsCache`. Clearing the DB alone is not enough; restart `php`, `queue`, and `scheduler`.

Verified after fix: `SystemClock::now()` matches Manila wall time; `https://hris.synctalents.com/up` = 200.

## Root cause

File: `backend/app/Helpers/SystemClock.php`

When both `system_date` and `system_time` are set, the helper treats them as a baseline and advances by real elapsed seconds since Eloquent `updated_at`:

```php
$base = Carbon::parse("{$date} {$time}");
$elapsedSeconds = max(0, $anchorUpdatedAt->diffInSeconds(Carbon::now()));
return $base->copy()->addSeconds($elapsedSeconds);
```

On Synctalents the rows were:

| key | value | updated_at (read as Asia/Manila) |
| --- | --- | --- |
| `system_date` | `2026-07-27` | `2026-07-27 05:49:37` |
| `system_time` | `13:49:42` | `2026-07-27 05:50:00` |

Baseline `13:49:42` vs anchor `05:50:00` is ~8 hours. That delta is added on every `now()` forever, so the virtual clock stays ~8h fast.

How it gets into that state:

1. Admin System Settings always persists `system_date` + `system_time` on save (`SystemSettingsPage.jsx`), as two separate `updateAdminSetting` calls, so anchors are not one atomic write.
2. `updated_at` is a poor anchor if it was written under a different timezone interpretation than `Carbon::parse($date.' '.$time)` (container OS is UTC; app timezone is `Asia/Manila`; migrated DBs can carry old timestamp conventions).
3. There is no production guard: a leftover demo/test virtual clock survives cutover and silently owns attendance.
4. Process-static cache means ops cannot clear the skew with a DB update alone.

## Required image patch

### 1. Make the virtual-clock anchor timezone-safe and atomic

Prefer an explicit UTC anchor stored with the override, not Eloquent `updated_at`.

Suggested shape:

- On set: write `system_date`, `system_time`, and `system_clock_anchored_at` (ISO-8601 **UTC**, same request / same second as the intended baseline).
- On `SystemClock::now()`:  
  `base = Carbon::parse("$date $time", config('app.timezone'))`  
  `elapsed = abs(Carbon::now('UTC')->diffInSeconds(Carbon::parse($anchoredAt)->utc()))`  
  return `base->addSeconds($elapsed)`.
- If date/time set but anchor missing: fall back to real `Carbon::now()` and log once (do not invent elapsed from `updated_at`).

Reject using `updated_at` for elapsed math in the image going forward.

### 2. Clear path and production guard

- Treat empty/`null` date **or** time as “real clock” (already mostly true; keep it).
- Admin UI: add **Reset to real time** that writes empty `system_date` and `system_time` (and clears the anchor). Do not re-seed empties from live clock on every unrelated settings save unless the admin opted into virtual time.
- When `APP_ENV=production`, either disable virtual clock entirely or require an explicit `ALLOW_VIRTUAL_SYSTEM_CLOCK=true`. Default off for production images.

### 3. Bust the process cache on settings change

Add `SystemClock::clearCache(): void` and call it from the admin settings update path (and any artisan command that mutates these keys). Document that queue/scheduler still need a restart only if an old buggy build is in place without `clearCache`.

### 4. Cutover / migrate checklist

After importing a customer DB into a new deploy:

```text
Clear system_date and system_time (and system_clock_anchored_at once it exists).
Restart php, queue, scheduler (or rely on clearCache on the new image).
Confirm SystemClock::now() ≈ Asia/Manila wall clock within 1s.
```

## Tests to add in main repo

- Virtual clock with UTC anchor advances correctly across timezone boundaries.
- Missing/invalid anchor → real wall clock (no multi-hour skew).
- Empty date/time → `Carbon::now()` in `config('app.timezone')`.
- Production env without allow-flag ignores virtual overrides.
- Settings update calls `clearCache()` so the same PHP process sees the new clock.
- Regression: fixture with `system_time` several hours ahead of `updated_at` must **not** produce a permanent offset once the new anchor design ships (old rows without anchor → real clock).

## Out of scope for the image (ops only)

Synctalents was unblocked by clearing the two settings and restarting workers. No image rebuild was required for the stop-gap. Ship the patch so the next customer cutover cannot inherit a demo virtual clock or an `updated_at`-based 8-hour skew.
