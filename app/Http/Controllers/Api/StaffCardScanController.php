<?php

namespace App\Http\Controllers\Api;

use App\Helpers\Helper;
use App\Http\Controllers\Controller;
use App\Models\SelfService\Employee;
use App\Services\SettingService;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Throwable;

/**
 * GET /api/scan/{token}: the page a staff ID card's QR code opens. Public: anyone holding the card can scan it.
 * Shows enough to check the card: photo to compare with the holder, whether they still work here, staff number,
 * department and job title, and a live clock so a screenshot stands out. Looked up by the card code only, never the
 * record's uuid (which every HRMS screen shows).
 */
class StaffCardScanController extends Controller
{
    public function __invoke(string $token, SettingService $settings): Response
    {
        $employee = Str::isUuid($token)
            ? Employee::withTrashed()->with(['department', 'rank', 'jobDetail.position'])->where('card_token', Str::lower($token))->first()
            : null;

        // As the SRMS sync decides it (SrmsStaffSync): not archived and no termination date.
        $current = $employee !== null && ! $employee->trashed() && $employee->termination_date === null;

        return response()->view('scan.staff', [
            'employee' => $employee,
            'current' => $current,
            'name' => $employee === null ? null : trim(implode(' ', array_filter([
                $employee->title, $employee->first_name, $employee->middle_name, $employee->last_name,
            ]))),
            // The job position, else the rank.
            'jobTitle' => $employee?->jobDetail?->position?->name ?: $employee?->rank?->name,
            'photo' => $employee === null ? null : $this->photo($employee->photo),
            'company' => $settings->get('company.name', config('app.name')),
            'logo' => $this->logo($settings->get('company.logo_url')),
        ], $employee === null ? 404 : 200)->header('Cache-Control', 'no-store');
    }

    private function photo(?string $fileName): ?string
    {
        try {
            return Helper::getTempPhoto($fileName);
        } catch (Throwable) {
            return null; // storage unreachable: the page shows initials
        }
    }

    private function logo(?string $key): ?string
    {
        try {
            return Helper::getTempUrl($key, 'common');
        } catch (Throwable) {
            return null;
        }
    }
}
