<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Services\ContractScopeService;
use App\Services\KeetaPerformanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * «أداء سائقي كيتا»: Keeta's daily report per courier, uploaded by the team and read per period,
 * per courier and per driver. Viewing follows the operations board (operations.view); uploading
 * follows the daily-log clerk (daily_logs.create). A user restricted to his contracts sees only the
 * couriers linked to the drivers of those contracts.
 */
class KeetaPerformanceController extends Controller
{
    /**
     * GET /api/keeta-performance?from=&to=&partner=
     * Without a period: the month of the last day stored.
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'from' => 'nullable|date',
            'to' => 'nullable|date',
            'partner' => 'nullable|string|max:255',
        ]);
        $companyId = $this->currentCompanyId();
        $overview = KeetaPerformanceService::overview($companyId);
        [$from, $to] = $this->period($request, $overview['last']);
        $summary = KeetaPerformanceService::summary(
            $companyId, $from, $to, $request->input('partner'), $this->allowedDriverIds($request),
        );

        return response()->json(['from' => $from, 'to' => $to, ...$overview, ...$summary]);
    }

    /**
     * GET /api/keeta-performance/couriers/{courierId}?from=&to=
     */
    public function courier(Request $request, string $courierId): JsonResponse
    {
        $request->validate(['from' => 'nullable|date', 'to' => 'nullable|date']);
        $companyId = $this->currentCompanyId();
        $employee = KeetaPerformanceService::courierLinks($companyId)[$courierId] ?? null;
        $allowed = $this->allowedDriverIds($request);
        abort_if($allowed !== null && ($employee === null || ! in_array($employee['id'], $allowed, true)), 404);

        [$from, $to] = $this->period($request, KeetaPerformanceService::lastDay($companyId, [$courierId]));

        return response()->json([
            'courier_id' => $courierId,
            'employee' => $employee,
            'from' => $from,
            'to' => $to,
            'days' => KeetaPerformanceService::days($companyId, [$courierId], $from, $to),
        ]);
    }

    /**
     * GET /api/employees/{employee}/keeta-performance?from=&to=
     * The driver's days under every Keeta id linked to him.
     */
    public function employee(Request $request, Employee $employee): JsonResponse
    {
        $request->validate(['from' => 'nullable|date', 'to' => 'nullable|date']);
        $allowed = $this->allowedDriverIds($request);
        abort_if($allowed !== null && ! in_array((int) $employee->id, $allowed, true), 404);

        $companyId = $this->currentCompanyId();
        $courierIds = array_map('strval', array_keys(array_filter(
            KeetaPerformanceService::courierLinks($companyId),
            fn (array $link) => $link['id'] === $employee->id,
        )));
        $last = KeetaPerformanceService::lastDay($companyId, $courierIds);
        [$from, $to] = $this->period($request, $last);

        return response()->json([
            'employee_id' => $employee->id,
            'courier_ids' => $courierIds,
            'last' => $last,
            'from' => $from,
            'to' => $to,
            'days' => KeetaPerformanceService::days($companyId, $courierIds, $from, $to),
        ]);
    }

    /**
     * POST /api/keeta-performance/import
     */
    public function import(Request $request): JsonResponse
    {
        $request->validate(['file' => 'required|file|mimes:xlsx,xls,csv,txt|max:20480'], [
            'file.required' => 'اختر ملف تقرير كيتا اليومي.',
            'file.mimes' => 'تقرير كيتا اليومي يجب أن يكون ملف Excel أو CSV.',
            'file.max' => 'ملف تقرير كيتا أكبر من 20 ميغابايت.',
        ]);

        return response()->json([
            'summary' => KeetaPerformanceService::import(
                $request->file('file')->getRealPath(),
                $this->currentCompanyId(),
                $request->user()?->id,
            ),
        ]);
    }

    /**
     * The drivers a user restricted to his contracts may see; null when he is not restricted.
     *
     * @return list<int>|null
     */
    private function allowedDriverIds(Request $request): ?array
    {
        $allowed = ContractScopeService::getAllocatedDriverIds($request->user());

        return $allowed === null ? null : array_map('intval', $allowed);
    }

    /**
     * The period asked for, or the month of `$last` up to `$last`.
     *
     * @return array{0: string, 1: string}
     */
    private function period(Request $request, ?string $last): array
    {
        $to = $request->filled('to')
            ? Carbon::parse($request->input('to'))->toDateString()
            : ($last ?? now()->toDateString());
        $from = $request->filled('from')
            ? Carbon::parse($request->input('from'))->toDateString()
            : Carbon::parse($to)->startOfMonth()->toDateString();

        return $from <= $to ? [$from, $to] : [$to, $from];
    }
}
