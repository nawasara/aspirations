<?php

namespace Nawasara\Aspirations\Http\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Nawasara\Aspirations\Services\Dashboard\ExecutiveDashboard;
use Nawasara\Aspirations\Services\Dashboard\ExecutiveMetrics;

/**
 * Dashboard eksekutif: tiga laporan baca-saja untuk pimpinan.
 *
 * Di belakang `api.staff` seperti seluruh panel staf. Cakupan datanya diatur
 * global scope OPD: peran lintas-OPD (admin kabupaten, pengawas SLA,
 * inspektorat) melihat semua PD, petugas OPD hanya PD-nya sendiri. Karena itu
 * tidak perlu peran "eksekutif" tersendiri untuk menjaga datanya.
 *
 * Status dikirim sebagai nilai basis data (`dispatched`, dll.); label tampilan
 * menjadi urusan panel.
 */
class StaffExecutiveDashboardController
{
    public function __construct(
        protected ExecutiveDashboard $dashboard,
    ) {}

    /** GET /api/v1/staff/aspirations/dashboard/overview?days=15 */
    public function overview(Request $request): JsonResponse
    {
        $data = $request->validate([
            'days' => ['nullable', 'integer', 'min:1', 'max:90'],
        ]);

        return response()->json([
            'data' => $this->dashboard->overview((int) ($data['days'] ?? 15)),
        ]);
    }

    /** GET /api/v1/staff/aspirations/dashboard/monthly?month=2026-12 */
    public function monthly(Request $request): JsonResponse
    {
        $data = $request->validate([
            'month' => ['nullable', 'string', 'regex:/^20\d{2}-(0[1-9]|1[0-2])$/'],
        ]);

        $month = $data['month'] ?? now(ExecutiveMetrics::TIMEZONE)->format('Y-m');

        return response()->json(['data' => $this->dashboard->monthly($month)]);
    }

    /** GET /api/v1/staff/aspirations/dashboard/yearly?year=2026 */
    public function yearly(Request $request): JsonResponse
    {
        $data = $request->validate([
            'year' => ['nullable', 'integer', 'min:2020', 'max:2100'],
        ]);

        $year = (int) ($data['year'] ?? now(ExecutiveMetrics::TIMEZONE)->year);

        return response()->json(['data' => $this->dashboard->yearly($year)]);
    }
}
