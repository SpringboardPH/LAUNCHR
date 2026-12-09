<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Helpers\BrandingAsset;
use App\Helpers\SystemClock;
use App\Models\SystemSettings;
use Illuminate\Http\Request;

class AdminSettingsController extends Controller
{
    public function index()
    {
        $settings = SystemSettings::all();
        
        return response()->json([
            'success' => true,
            'data' => $settings,
            'message' => 'System settings retrieved',
        ]);
    }

    /**
     * Return the virtual system clock (date + time) so the frontend
     * can display and validate against the admin-configured time.
     *
     * We intentionally return datetime WITHOUT a timezone offset so the
     * browser treats it as local time — matching what the admin typed in.
     * (If we returned an ISO string with +00:00, the browser would shift it
     * by the user's UTC offset, showing the wrong time.)
     */
    public function systemClock()
    {
        $now = SystemClock::now();
        return response()->json([
            'success' => true,
            'data' => [
                // No timezone suffix — browser will parse as local time
                'datetime'  => $now->format('Y-m-d\TH:i:s'),
                'date'      => $now->toDateString(),
                'time'      => $now->format('H:i:s'),
                'time_hhmm' => $now->format('H:i'),
                'day_of_week' => $now->dayOfWeek,  // 0 = Sunday
                'minutes_since_midnight' => $now->hour * 60 + $now->minute,
                'virtual_clock_allowed' => SystemClock::virtualClockAllowed(),
                'override_active' => SystemClock::overrideActive(),
            ],
        ]);
    }

    /**
     * Atomically set the virtual system clock (date + time + UTC anchor).
     */
    public function setSystemClock(Request $request)
    {
        if (! SystemClock::virtualClockAllowed()) {
            return response()->json([
                'success' => false,
                'message' => 'Virtual system clock is disabled in this environment. Set ALLOW_VIRTUAL_SYSTEM_CLOCK=true to enable.',
            ], 403);
        }

        $request->validate([
            'date' => 'required|date_format:Y-m-d',
            'time' => ['required', 'regex:/^\d{2}:\d{2}(:\d{2})?$/'],
        ]);

        $time = $request->input('time');
        if (strlen($time) === 5) {
            $time .= ':00';
        }

        SystemClock::applyOverride($request->input('date'), $time);

        $now = SystemClock::now();

        return response()->json([
            'success' => true,
            'data' => [
                'datetime' => $now->format('Y-m-d\TH:i:s'),
                'date' => $now->toDateString(),
                'time' => $now->format('H:i:s'),
                'virtual_clock_allowed' => SystemClock::virtualClockAllowed(),
                'override_active' => SystemClock::overrideActive(),
            ],
            'message' => 'Virtual system clock updated',
        ]);
    }

    /**
     * Clear virtual clock overrides and return to wall clock.
     * Always allowed so production cutovers can clear leftover demo settings.
     */
    public function resetSystemClock()
    {
        SystemClock::applyOverride(null, null);

        $now = SystemClock::now();

        return response()->json([
            'success' => true,
            'data' => [
                'datetime' => $now->format('Y-m-d\TH:i:s'),
                'date' => $now->toDateString(),
                'time' => $now->format('H:i:s'),
                'virtual_clock_allowed' => SystemClock::virtualClockAllowed(),
                'override_active' => SystemClock::overrideActive(),
            ],
            'message' => 'Virtual system clock cleared; using wall clock',
        ]);
    }

    public function getPayrollConfig()
    {
        $keys = [
            'payroll_frequency',
            'payroll_period1_start_day',
            'payroll_period1_end_day',
            'payroll_period2_start_day',
            'payroll_period2_end_day',
            'payroll_monthly_start_day',
            'payroll_monthly_end_day',
        ];
        $settings = SystemSettings::whereIn('key', $keys)->get();
        return response()->json(['success' => true, 'data' => $settings]);
    }

    // Geofence config — needed by the employee clock-in page, not admin-restricted.
    public function getGeofenceConfig()
    {
        return response()->json([
            'success' => true,
            'data' => [
                'capture_enabled' => (bool) SystemSettings::get('geo_capture_enabled', true),
                'enabled' => (bool) SystemSettings::get('geofence_enabled', false),
                'mode' => SystemSettings::get('geofence_mode', 'enforce'),
                'offices' => SystemSettings::get('office_locations', []),
                'capture_days' => SystemSettings::get('geo_capture_days', [1, 2, 3, 4, 5, 6, 7]),
            ],
        ]);
    }

    public function show(string $key)
    {
        $setting = SystemSettings::where('key', $key)->first();
        
        if (!$setting) {
            return response()->json([
                'success' => false,
                'message' => 'Setting not found',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $setting,
        ]);
    }

    public function update(Request $request, string $key)
    {
        if (in_array($key, ['system_date', 'system_time', 'system_clock_anchored_at'], true)) {
            return response()->json([
                'success' => false,
                'message' => 'Use PUT/DELETE /api/admin/settings/system-clock to change the virtual clock.',
            ], 400);
        }

        $request->validate([
            'value' => 'required',
            'description' => 'nullable|string',
            'type' => 'nullable|in:string,integer,decimal,boolean,array,json',
        ]);

        $type = $request->input('type', 'string');
        $setting = SystemSettings::set(
            $key,
            $request->input('value'),
            $request->input('description'),
            $type
        );

        return response()->json([
            'success' => true,
            'data' => $setting,
            'message' => 'Setting updated successfully',
        ]);
    }

    public function getDefaults()
    {
        return response()->json([
            'success' => true,
            'data' => [
                'clock_in_start' => '08:45:00',
                'clock_in_end' => '18:15:00',
                'clock_out_start' => '18:00:00',
                'clock_out_end' => '18:15:00',
                'work_start_time' => '09:00:00',
                'work_end_time' => '18:00:00',
                'late_threshold_minutes' => 0,
                'required_hours_per_day' => 9,
                'work_days' => json_encode([1, 2, 3, 4, 5]), // Monday to Friday
                'overtime_threshold_hours' => 9,
                'leave_include_weekends' => false,
            ],
            'message' => 'Default work hour settings',
        ]);
    }

    public function initializeDefaults()
    {
        $defaults = [
            [
                'key' => 'clock_in_start',
                'value' => '08:45:00',
                'description' => 'Time when employees can start clocking in',
                'type' => 'string',
            ],
            [
                'key' => 'clock_in_end',
                'value' => '18:15:00',
                'description' => 'Time when clock in window closes',
                'type' => 'string',
            ],
            [
                'key' => 'clock_out_start',
                'value' => '18:00:00',
                'description' => 'Time when employees can start clocking out',
                'type' => 'string',
            ],
            [
                'key' => 'clock_out_end',
                'value' => '18:15:00',
                'description' => 'Time when clock out window closes',
                'type' => 'string',
            ],
            [
                'key' => 'work_start_time',
                'value' => '09:00:00',
                'description' => 'Official work day start time (used for late calculation)',
                'type' => 'string',
            ],
            [
                'key' => 'work_end_time',
                'value' => '18:00:00',
                'description' => 'Official work day end time',
                'type' => 'string',
            ],
            [
                'key' => 'late_threshold_minutes',
                'value' => '0',
                'description' => 'Minutes after work start time that marks an arrival as late',
                'type' => 'integer',
            ],
            [
                'key' => 'required_hours_per_day',
                'value' => '9',
                'description' => 'Minimum hours required per day',
                'type' => 'integer',
            ],
            [
                'key' => 'work_days',
                'value' => json_encode([1, 2, 3, 4, 5]),
                'description' => 'Work days (1=Mon, 2=Tue, ..., 7=Sun)',
                'type' => 'json',
            ],
            [
                'key' => 'overtime_threshold_hours',
                'value' => '9',
                'description' => 'Hours worked that counts as overtime',
                'type' => 'integer',
            ],
            [
                'key' => 'absent_marking_time',
                'value' => '00:00',
                'description' => 'Time when the system automatically marks employees as absent (HH:MM)',
                'type' => 'string',
            ],
            [
                'key' => 'leave_include_weekends',
                'value' => 'false',
                'description' => 'Whether leave date ranges count Saturdays and Sundays',
                'type' => 'boolean',
            ],
            [
                'key' => 'theme_color',
                'value' => 'sienna',
                'description' => 'System theme color preset (green, blue, purple, sienna, rose)',
                'type' => 'string',
            ],
            [
                'key' => 'system_name',
                'value' => 'LAUNCHR',
                'description' => 'The name of the system displayed in the sidebar',
                'type' => 'string',
            ],
            [
                'key' => 'system_logo',
                'value' => 'launchr_black.svg',
                'description' => 'The logo used by the system',
                'type' => 'string',
            ],
        ];

        foreach ($defaults as $default) {
            SystemSettings::set(
                $default['key'],
                $default['value'],
                $default['description'],
                $default['type']
            );
        }

        return response()->json([
            'success' => true,
            'message' => 'Default settings initialized',
        ]);
    }

    public function uploadLogo(Request $request)
    {
        $request->validate([
            'logo' => 'required|file|mimes:jpeg,png,jpg,gif,svg|max:2048',
        ]);

        if ($request->hasFile('logo')) {
            $image = $request->file('logo');
            $name = 'system_logo_' . time() . '.' . strtolower($image->getClientOriginalExtension());
            BrandingAsset::storeUploaded($image, $name);

            SystemSettings::set('system_logo', $name, 'The logo used by the system', 'string');

            return response()->json([
                'success' => true,
                'data' => $name,
                'message' => 'Logo uploaded successfully',
            ]);
        }

        return response()->json([
            'success' => false,
            'message' => 'No logo file provided',
        ], 400);
    }

    public function uploadPayrollTemplate(Request $request)
    {
        $request->validate([
            'template' => 'required|file|mimes:xlsx,xls|max:5120',
        ]);

        if ($request->hasFile('template')) {
            $file = $request->file('template');
            $name = 'payroll_template_' . time() . '.' . $file->getClientOriginalExtension();
            BrandingAsset::storeUploaded($file, $name);

            SystemSettings::set('payroll_template', $name, 'The Excel template used for payroll generation', 'string');

            return response()->json([
                'success' => true,
                'data' => $name,
                'message' => 'Payroll template uploaded successfully',
            ]);
        }

        return response()->json([
            'success' => false,
            'message' => 'No template file provided',
        ], 400);
    }

    public function getLogo(string $filename)
    {
        $filename = basename($filename);
        $path = BrandingAsset::resolve($filename);
        if (!$path) {
            abort(404, 'Logo not found');
        }
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $mimeTypes = [
            'svg'  => 'image/svg+xml',
            'png'  => 'image/png',
            'jpg'  => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'gif'  => 'image/gif',
        ];
        $mime = $mimeTypes[$ext] ?? 'application/octet-stream';
        return response()->file($path, ['Content-Type' => $mime, 'Cache-Control' => 'public, max-age=86400']);
    }

    public function getTemplate()
    {
        $filename = basename((string) SystemSettings::get('payroll_template', 'payrolltemplate.xlsx'));
        $path = BrandingAsset::resolve($filename);
        if (!$path) {
            abort(404, 'Template not found');
        }

        $mimeType = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
        if (str_ends_with($filename, '.xls')) {
            $mimeType = 'application/vnd.ms-excel';
        }

        return response()->download($path, $filename, [
            'Content-Type' => $mimeType,
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
            'Expires' => '0',
        ]);
    }

    public function listLogos()
    {
        return response()->json([
            'success' => true,
            'data' => BrandingAsset::listLogos(),
            'message' => 'Available logos retrieved',
        ]);
    }

    public function deleteLogo(string $filename)
    {
        $filename = basename($filename);

        if (BrandingAsset::isProtected($filename)) {
            return response()->json(['success' => false, 'message' => 'Cannot delete default logos'], 403);
        }

        if (!BrandingAsset::resolve($filename)) {
            return response()->json(['success' => false, 'message' => 'Logo not found'], 404);
        }

        if (SystemSettings::get('system_logo') === $filename) {
            SystemSettings::set('system_logo', 'launchr_black.svg', 'The logo used by the system', 'string');
        }

        BrandingAsset::delete($filename);

        return response()->json(['success' => true, 'message' => 'Logo deleted']);
    }

    public function getSystemConfig()
    {
        return response()->json([
            'success' => true,
            'data' => [
                'theme_color'              => SystemSettings::get('theme_color', 'sienna'),
                'system_name'              => SystemSettings::get('system_name', 'LAUNCHR'),
                'system_logo'              => SystemSettings::get('system_logo', 'launchr_black.svg'),
                'dtr_page_enabled'         => (bool) SystemSettings::get('dtr_page_enabled', false),
                'dtr_upload_frequency'     => SystemSettings::get('dtr_upload_frequency', 'semi_monthly'),
            ],
            'message' => 'System configuration retrieved',
        ]);
    }

    public function getThemeColor()
    {
        $themeColor = SystemSettings::get('theme_color', 'sienna');
        
        return response()->json([
            'success' => true,
            'data' => [
                'theme_color' => $themeColor,
            ],
            'message' => 'System theme color retrieved',
        ]);
    }
}
