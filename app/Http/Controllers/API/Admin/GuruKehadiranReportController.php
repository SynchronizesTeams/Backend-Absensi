<?php

namespace App\Http\Controllers\API\Admin;

use App\Exports\GuruKehadiranTemplateExport;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\GuruKehadiranReportService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Maatwebsite\Excel\Facades\Excel;

class GuruKehadiranReportController extends Controller
{
    public function __construct(private GuruKehadiranReportService $reportService)
    {
    }

    /**
     * Daftar role untuk dropdown filter export.
     */
    public function roles()
    {
        $roles = User::query()
            ->select('role')
            ->whereNotNull('role')
            ->distinct()
            ->orderBy('role')
            ->pluck('role')
            ->values();

        return response()->json([
            'status' => 'success',
            'data' => [
                ['value' => 'all', 'label' => 'Semua Role (Full)', 'total_user' => User::count()],
                ...$roles->map(fn ($role) => [
                    'value' => $role,
                    'label' => ucwords(str_replace('-', ' ', (string) $role)),
                    'total_user' => User::where('role', $role)->count(),
                ])->all(),
            ],
        ]);
    }

    public function preview(Request $request)
    {
        [$start, $end, $role] = $this->filter($request);
        $report = $this->reportService->build($start, $end, $role);

        return response()->json([
            'status' => 'success',
            'periode' => ['mulai' => $start->toDateString(), 'selesai' => $end->toDateString()],
            'role' => $report['role'] ?? 'all',
            'data' => [
                'ringkasan' => $report['summary'],
                'detail' => $report['detail'],
            ],
        ]);
    }

    public function export(Request $request)
    {
        [$start, $end, $role] = $this->filter($request);
        $type = $request->input('type', 'monthly');
        $rolePart = $role ? '-' . $role : '-semua-role';
        $filename = 'rekap-kehadiran-' . $type . $rolePart . '-' . $start->format('Ymd') . '-' . $end->format('Ymd') . '.xlsx';

        return Excel::download(new GuruKehadiranTemplateExport($start, $end, $role), $filename);
    }

    private function filter(Request $request): array
    {
        $type = $request->input('type', 'monthly');
        $roles = User::query()->select('role')->whereNotNull('role')->distinct()->pluck('role')->all();
        $role = $request->input('role', 'all');
        $normalizedRole = $this->reportService->normalizeRole($role);

        $rules = [
            'type' => 'nullable|in:daily,weekly,monthly',
            'role' => 'nullable|string',
        ];

        if ($type === 'daily') {
            $rules['date'] = 'required|date';
        } elseif ($type === 'weekly') {
            $rules['start_date'] = 'required|date';
            $rules['end_date'] = 'required|date|after_or_equal:start_date';
        } else {
            $rules['month'] = 'required|integer|between:1,12';
            $rules['year'] = 'required|integer|min:2000|max:2100';
        }

        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            abort(response()->json(['status' => 'error', 'errors' => $validator->errors()], 422));
        }

        if ($normalizedRole !== null && !in_array($normalizedRole, $roles, true)) {
            abort(response()->json([
                'status' => 'error',
                'message' => 'Role tidak valid.',
                'errors' => ['role' => ['Role yang tersedia: ' . implode(', ', $roles) . ', all']],
            ], 422));
        }

        [$start, $end] = match ($type) {
            'daily' => [Carbon::parse($request->date)->startOfDay(), Carbon::parse($request->date)->startOfDay()],
            'weekly' => [Carbon::parse($request->start_date)->startOfDay(), Carbon::parse($request->end_date)->startOfDay()],
            default => [Carbon::create($request->year, $request->month, 1)->startOfDay(), Carbon::create($request->year, $request->month, 1)->endOfMonth()->startOfDay()],
        };

        return [$start, $end, $normalizedRole];
    }
}
