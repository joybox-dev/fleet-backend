<?php

namespace App\Services;

use App\Models\ContractAssignment;
use App\Models\KeetaPerformanceDay;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Keeta's daily report per courier, stored and read back: the import, the period per courier, and
 * a courier's days. It is there to be seen (client, 2026-11-22) — nothing here touches the daily
 * log, pay or revenue.
 *
 * A courier is our driver when his Keeta id is the courier id on one of that driver's contract
 * assignments — the same link Keeta's monthly statement uses. It is made when the page is read,
 * so a driver linked after the upload finds his past days.
 */
class KeetaPerformanceService
{
    /**
     * Stores the file's days. A courier's day already stored is replaced by the file's.
     *
     * @return array{rows: int, couriers: int, from: string, to: string, created: int, replaced: int, skipped: list<array{row: int, reason: string}>, skipped_count: int, linked: int, unlinked: list<array{courier_id: string, name: ?string, partner: ?string}>}
     */
    public static function import(string $path, int $companyId, ?int $userId): array
    {
        $read = KeetaDailyPerformanceReader::read($path);
        $rows = $read['rows'];
        if ($rows === []) {
            throw ValidationException::withMessages(['file' => 'لا يوجد في الملف سطر فيه تاريخ ورقم سائق كيتا.']);
        }

        $dates = array_column($rows, 'work_date');
        $from = min($dates);
        $to = max($dates);
        $couriers = array_values(array_unique(array_column($rows, 'courier_id')));

        $stored = [];
        foreach (array_chunk($couriers, 500) as $chunk) {
            self::daysBetween($companyId, $from, $to)->whereIn('courier_id', $chunk)
                ->get(['courier_id', 'work_date'])
                ->each(function (KeetaPerformanceDay $day) use (&$stored) {
                    $stored[$day->courier_id.'|'.$day->work_date->toDateString()] = true;
                });
        }
        $replaced = count(array_filter($rows, fn (array $r) => isset($stored[$r['courier_id'].'|'.$r['work_date']])));

        $payload = array_map(fn (array $r) => [
            'company_id' => $companyId,
            ...$r,
            'shifts' => json_encode($r['shifts'], JSON_UNESCAPED_UNICODE),
            'imported_by' => $userId,
        ], $rows);
        DB::transaction(function () use ($payload) {
            foreach (array_chunk($payload, 300) as $chunk) {
                KeetaPerformanceDay::withoutGlobalScopes()->upsert(
                    $chunk,
                    ['company_id', 'courier_id', 'work_date'],
                    [...KeetaPerformanceDay::FIELDS, 'imported_by'],
                );
            }
        });

        $links = self::courierLinks($companyId);
        $unlinked = [];
        foreach ($rows as $r) {
            if (! isset($links[$r['courier_id']])) {
                $unlinked[$r['courier_id']] ??= ['courier_id' => $r['courier_id'], 'name' => $r['courier_name'] ?: null, 'partner' => $r['partner']];
            }
        }

        return [
            'rows' => count($rows),
            'couriers' => count($couriers),
            'from' => $from,
            'to' => $to,
            'created' => count($rows) - $replaced,
            'replaced' => $replaced,
            'skipped' => array_slice($read['skipped'], 0, 50),
            'skipped_count' => count($read['skipped']),
            'linked' => count($couriers) - count($unlinked),
            'unlinked' => array_values($unlinked),
        ];
    }

    /**
     * What is stored: the first and last day, the last upload, and the 3PL partners in the file.
     *
     * @return array{first: ?string, last: ?string, last_import_at: ?string, partners: list<array{name: string, couriers: int}>}
     */
    public static function overview(int $companyId): array
    {
        $base = KeetaPerformanceDay::withoutGlobalScopes()->where('company_id', $companyId);
        $span = (clone $base)->selectRaw('MIN(work_date) as first, MAX(work_date) as last, MAX(updated_at) as last_import_at')->first();
        $partners = (clone $base)->whereNotNull('partner')
            ->groupBy('partner')->selectRaw('partner, COUNT(DISTINCT courier_id) as couriers')
            ->orderByDesc('couriers')->get()
            ->map(fn ($p) => ['name' => $p->partner, 'couriers' => (int) $p->couriers])->all();

        return [
            'first' => $span?->first ? substr((string) $span->first, 0, 10) : null,
            'last' => $span?->last ? substr((string) $span->last, 0, 10) : null,
            // With its offset, so the screen shows it on the user's own clock.
            'last_import_at' => $span?->last_import_at ? Carbon::parse($span->last_import_at)->toIso8601String() : null,
            'partners' => $partners,
        ];
    }

    /**
     * Every courier's period added up, worst first (most rejections).
     *
     * @param  list<int>|null  $allowedEmployeeIds  null: every courier; a list: only couriers linked to these drivers
     * @return array{couriers: list<array<string, mixed>>, totals: array<string, mixed>}
     */
    public static function summary(int $companyId, string $from, string $to, ?string $partner = null, ?array $allowedEmployeeIds = null): array
    {
        $query = self::daysBetween($companyId, $from, $to);
        if ($partner !== null && $partner !== '') {
            $query->where('partner', $partner);
        }
        $grouped = $query->groupBy('courier_id')->selectRaw('courier_id,
            MAX(courier_name) as courier_name, MAX(partner) as partner, COUNT(*) as days,
            SUM(CASE WHEN on_shift = 1 THEN 1 ELSE 0 END) as scheduled_days,
            SUM(CASE WHEN valid_day = 1 THEN 1 ELSE 0 END) as valid_days,
            SUM(COALESCE(online_minutes, 0)) as online_minutes,
            SUM(accepted) as accepted, SUM(delivered) as delivered,
            SUM(cancelled) as cancelled, SUM(cancelled_by_courier) as cancelled_by_courier,
            SUM(rejected) as rejected, SUM(rejected_by_courier) as rejected_by_courier, SUM(rejected_auto) as rejected_auto,
            SUM(overdue) as overdue, SUM(severely_overdue) as severely_overdue,
            SUM(shifts_scheduled) as shifts_scheduled, SUM(shifts_missed) as shifts_missed, SUM(short_minutes) as short_minutes,
            SUM(CASE WHEN on_time_rate IS NOT NULL THEN on_time_rate * delivered ELSE 0 END) as on_time_weighted,
            SUM(CASE WHEN on_time_rate IS NOT NULL THEN delivered ELSE 0 END) as on_time_base,
            SUM(CASE WHEN avg_delivery_minutes IS NOT NULL THEN avg_delivery_minutes * delivered ELSE 0 END) as time_weighted,
            SUM(CASE WHEN avg_delivery_minutes IS NOT NULL THEN delivered ELSE 0 END) as time_base')
            ->get();

        $links = self::courierLinks($companyId);
        $couriers = [];
        foreach ($grouped as $g) {
            $employee = $links[$g->courier_id] ?? null;
            if ($allowedEmployeeIds !== null && ($employee === null || ! in_array($employee['id'], $allowedEmployeeIds, true))) {
                continue;
            }
            $couriers[] = [
                'courier_id' => (string) $g->courier_id,
                'name' => $g->courier_name,
                'partner' => $g->partner,
                'employee' => $employee,
                'days' => (int) $g->days,
                'scheduled_days' => (int) $g->scheduled_days,
                'valid_days' => (int) $g->valid_days,
                'online_minutes' => round((float) $g->online_minutes, 2),
                'accepted' => (int) $g->accepted,
                'delivered' => (int) $g->delivered,
                'cancelled' => (int) $g->cancelled,
                'cancelled_by_courier' => (int) $g->cancelled_by_courier,
                'rejected' => (int) $g->rejected,
                'rejected_by_courier' => (int) $g->rejected_by_courier,
                'rejected_auto' => (int) $g->rejected_auto,
                'overdue' => (int) $g->overdue,
                'severely_overdue' => (int) $g->severely_overdue,
                'shifts_scheduled' => (int) $g->shifts_scheduled,
                'shifts_missed' => (int) $g->shifts_missed,
                'short_minutes' => round((float) $g->short_minutes, 2),
                // Keeta's rates are per day; the period's is each day's weighed by its deliveries.
                'on_time_rate' => (float) $g->on_time_base > 0 ? round((float) $g->on_time_weighted / (float) $g->on_time_base, 4) : null,
                'avg_delivery_minutes' => (float) $g->time_base > 0 ? round((float) $g->time_weighted / (float) $g->time_base, 2) : null,
                '_on_time_weighted' => (float) $g->on_time_weighted,
                '_on_time_base' => (float) $g->on_time_base,
            ];
        }

        usort($couriers, fn (array $a, array $b) => [$b['rejected'], $b['shifts_missed'], $a['name']] <=> [$a['rejected'], $a['shifts_missed'], $b['name']]);

        $sum = fn (string $field) => array_sum(array_column($couriers, $field));
        $onTimeBase = $sum('_on_time_base');
        $totals = [
            'couriers' => count($couriers),
            'linked' => count(array_filter($couriers, fn (array $c) => $c['employee'] !== null)),
            'days' => $sum('days'),
            'valid_days' => $sum('valid_days'),
            'delivered' => $sum('delivered'),
            'rejected' => $sum('rejected'),
            'rejected_by_courier' => $sum('rejected_by_courier'),
            'rejected_auto' => $sum('rejected_auto'),
            'cancelled' => $sum('cancelled'),
            'overdue' => $sum('overdue'),
            'severely_overdue' => $sum('severely_overdue'),
            'shifts_scheduled' => $sum('shifts_scheduled'),
            'shifts_missed' => $sum('shifts_missed'),
            'short_minutes' => round($sum('short_minutes'), 2),
            'on_time_rate' => $onTimeBase > 0 ? round($sum('_on_time_weighted') / $onTimeBase, 4) : null,
        ];

        return [
            'couriers' => array_map(fn (array $c) => Arr::except($c, ['_on_time_weighted', '_on_time_base']), $couriers),
            'totals' => $totals,
        ];
    }

    /**
     * The couriers' days, newest first, each with its shift slots.
     *
     * @param  list<string>  $courierIds
     * @return list<array<string, mixed>>
     */
    public static function days(int $companyId, array $courierIds, string $from, string $to): array
    {
        if ($courierIds === []) {
            return [];
        }

        return self::daysBetween($companyId, $from, $to)
            ->whereIn('courier_id', $courierIds)
            ->orderByDesc('work_date')->orderBy('courier_id')
            ->get()
            ->map(fn (KeetaPerformanceDay $day) => Arr::only($day->toArray(), ['courier_id', 'work_date', ...KeetaPerformanceDay::FIELDS]))
            ->all();
    }

    /**
     * The last day stored for these couriers.
     *
     * @param  list<string>  $courierIds
     */
    public static function lastDay(int $companyId, array $courierIds): ?string
    {
        if ($courierIds === []) {
            return null;
        }
        $last = KeetaPerformanceDay::withoutGlobalScopes()->where('company_id', $companyId)
            ->whereIn('courier_id', $courierIds)->max('work_date');

        return $last ? substr((string) $last, 0, 10) : null;
    }

    /**
     * Keeta courier id → our driver, from the courier id on his contract assignments. When two
     * drivers ever carried the same id, the latest assignment wins.
     *
     * @return array<string, array{id: int, name: string, name_ar: ?string, employee_number: ?string}>
     */
    public static function courierLinks(int $companyId): array
    {
        $rows = ContractAssignment::withoutGlobalScopes()
            ->join('employees', 'employees.id', '=', 'contract_assignments.employee_id')
            ->where('employees.company_id', $companyId)
            ->whereNull('employees.deleted_at')
            ->whereNotNull('contract_assignments.courier_id')
            ->where('contract_assignments.courier_id', '<>', '')
            ->orderByDesc('contract_assignments.start_date')
            ->orderByDesc('contract_assignments.id')
            ->get([
                'contract_assignments.courier_id', 'employees.id as employee_id', 'employees.name',
                'employees.name_ar', 'employees.employee_number',
            ]);

        $links = [];
        foreach ($rows as $row) {
            $links[trim((string) $row->courier_id)] ??= [
                'id' => (int) $row->employee_id,
                'name' => $row->name,
                'name_ar' => $row->name_ar,
                'employee_number' => $row->employee_number,
            ];
        }

        return $links;
    }

    /**
     * The company's stored days from `$from` through `$to`. The window is half-open on the day after
     * `$to`, so a date stored with a time still falls inside it.
     */
    private static function daysBetween(int $companyId, string $from, string $to): Builder
    {
        return KeetaPerformanceDay::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('work_date', '>=', $from)
            ->where('work_date', '<', Carbon::parse($to)->addDay()->toDateString());
    }
}
