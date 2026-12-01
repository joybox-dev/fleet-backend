<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

/**
 * Reads Keeta's daily report per courier, the Excel the client prints from Keeta's partner site:
 * one row per courier per day, with headers such as «Date», «Courier ID», «Shift_Valid Day?»,
 * «Task volumes_Rejected Tasks (Auto)», «Delivery experience_On-time rate (D)».
 *
 * Columns are found by the END of their normalised header, so a moved column or a renamed group
 * prefix («Shift_», «Task volumes_») still reads. Keeta writes «-» where a figure does not apply
 * (no orders, no shift): a count reads it as 0, a rate as unknown.
 *
 * «Shift_Attendance summary…» holds the day's shift slots, each «12:00-14:00,On-Shift,1 hr, 45
 * min,unqualified»: whether he was scheduled, how long he was online in it, and whether Keeta
 * counted it (online at least 90% of the slot). There is no login or logout time in the file.
 */
class KeetaDailyPerformanceReader
{
    /**
     * Field => normalised header endings. Most specific fields come first, and a header is taken by
     * the first field it matches, so «Rejected Tasks (Courier)» never lands on «Rejected Tasks».
     *
     * @var array<string, list<string>>
     */
    private const COLUMNS = [
        'date' => ['date'],
        'courier_id' => ['courierid'],
        'first_name' => ['courierfirstname', 'firstname'],
        'last_name' => ['courierlastname', 'lastname'],
        'partner' => ['supervisor'],
        'vehicle_type' => ['vehicletype'],
        'shifts' => ['attendancesummarybasedonvalidonlineduration', 'attendancesummary'],
        'on_shift' => ['onshift'],
        'valid_day' => ['validday'],
        'online_minutes' => ['courierapponlinetime'],
        'valid_online_minutes' => ['validonlinetime'],
        'accepted' => ['acceptedtasks'],
        'arrived' => ['taskswithrestaurantarrivals'],
        'large_delivered' => ['largeordertaskscompleted'],
        'delivered' => ['deliveredtasks'],
        'cancelled_by_courier' => ['dliabletaskordercancellationvolume'],
        'cancelled' => ['cancelledtasks'],
        'rejected_by_courier' => ['rejectedtaskscourier'],
        'rejected_auto' => ['rejectedtasksauto'],
        'rejected' => ['rejectedtasks'],
        'delivered_rate' => ['deliveredorderrate'],
        'on_time_rate' => ['ontimerated'],
        'avg_delivery_minutes' => ['avgdeliverytimeofdeliveredorders'],
        'over_55_rate' => ['over55min'],
        'severely_overdue' => ['severelyoverdueordertasks'],
        'overdue' => ['overdueordertasks'],
    ];

    private const COUNTS = [
        'accepted', 'arrived', 'delivered', 'large_delivered', 'cancelled', 'cancelled_by_courier',
        'rejected', 'rejected_by_courier', 'rejected_auto', 'overdue', 'severely_overdue',
    ];

    private const RATES = ['delivered_rate', 'on_time_rate', 'over_55_rate'];

    /**
     * @return array{rows: list<array<string, mixed>>, skipped: list<array{row: int, reason: string}>}
     */
    public static function read(string $path): array
    {
        $sheet = self::rows($path);
        [$headerIndex, $col] = self::locate($sheet);

        $rows = [];
        $skipped = [];
        foreach (array_slice($sheet, $headerIndex + 1, null, true) as $index => $row) {
            if (count(array_filter($row, fn ($v) => trim((string) $v) !== '')) === 0) {
                continue;
            }
            $get = fn (string $field) => isset($col[$field]) ? ($row[$col[$field]] ?? null) : null;

            $courierId = self::courierId($get('courier_id'));
            if ($courierId === null) {
                $skipped[] = ['row' => $index + 1, 'reason' => 'no_courier'];

                continue;
            }
            $date = self::date($get('date'));
            if ($date === null) {
                $skipped[] = ['row' => $index + 1, 'reason' => 'bad_date'];

                continue;
            }

            $shifts = self::shifts((string) ($get('shifts') ?? ''));
            $scheduled = array_values(array_filter($shifts, fn (array $s) => $s['on_shift']));
            $record = [
                'courier_id' => $courierId,
                'work_date' => $date,
                'courier_name' => self::text(trim(self::text($get('first_name')).' '.self::text($get('last_name')))),
                'partner' => self::text($get('partner')) ?: null,
                'vehicle_type' => mb_substr(self::text($get('vehicle_type')), 0, 40) ?: null,
                'on_shift' => self::yesNo($get('on_shift')),
                'valid_day' => self::yesNo($get('valid_day')),
                'online_minutes' => self::duration($get('online_minutes')),
                'valid_online_minutes' => self::duration($get('valid_online_minutes')),
            ];
            foreach (self::COUNTS as $field) {
                $record[$field] = self::count($get($field));
            }
            foreach (self::RATES as $field) {
                $record[$field] = self::rate($get($field));
            }
            $avg = self::number($get('avg_delivery_minutes'));
            $record['avg_delivery_minutes'] = $avg === null ? null : round($avg, 2);
            $record['shifts'] = $shifts;
            $record['shifts_scheduled'] = count($scheduled);
            $record['shifts_missed'] = count(array_filter($scheduled, fn (array $s) => $s['qualified'] === false));
            $record['short_minutes'] = round(array_sum(array_map(fn (array $s) => max(0, $s['minutes'] - $s['online_minutes']), $scheduled)), 2);

            // The same courier and day twice in one file: the later row is the one kept.
            $rows[$courierId.'|'.$date] = $record;
        }

        return ['rows' => array_values($rows), 'skipped' => $skipped];
    }

    /**
     * The day's shift slots from «12:00-14:00,On-Shift,1 hr, 45 min,unqualified|…».
     *
     * @return list<array{from: string, to: string, minutes: int, on_shift: bool, online_minutes: float, qualified: ?bool}>
     */
    public static function shifts(string $summary): array
    {
        $slots = [];
        foreach (explode('|', $summary) as $part) {
            if (! preg_match('/^\s*(\d{1,2}:\d{2})\s*-\s*(\d{1,2}:\d{2})\s*,\s*(On|Off)-Shift\s*,?(.*)$/i', $part, $m)) {
                continue;
            }
            $minutes = self::clock($m[2]) - self::clock($m[1]);
            if ($minutes <= 0) {
                $minutes += 1440;
            }
            $onShift = strcasecmp($m[3], 'On') === 0;
            $qualified = null;
            if ($onShift) {
                $qualified = preg_match('/unqualified/i', $m[4]) ? false : (preg_match('/qualified/i', $m[4]) ? true : null);
            }
            $slots[] = [
                'from' => $m[1],
                'to' => $m[2],
                'minutes' => $minutes,
                'on_shift' => $onShift,
                'online_minutes' => self::duration($m[4]) ?? 0.0,
                'qualified' => $qualified,
            ];
        }

        return $slots;
    }

    /**
     * Minutes from Keeta's «10 hr, 49 min» / «7 min, 48 sec» / «0 sec»; null for «-» or a blank.
     */
    public static function duration(mixed $value): ?float
    {
        $text = mb_strtolower(trim((string) $value));
        if ($text === '' || $text === '-') {
            return null;
        }
        $units = [
            '/(\d+(?:\.\d+)?)\s*(?:hours|hour|hrs|hr|h)\b/' => 60,
            '/(\d+(?:\.\d+)?)\s*(?:minutes|minute|mins|min|m)\b/' => 1,
            '/(\d+(?:\.\d+)?)\s*(?:seconds|second|secs|sec|s)\b/' => 1 / 60,
        ];
        $found = false;
        $minutes = 0.0;
        foreach ($units as $pattern => $factor) {
            if (preg_match_all($pattern, $text, $m)) {
                $found = true;
                $minutes += array_sum(array_map('floatval', $m[1])) * $factor;
            }
        }

        return $found ? round($minutes, 2) : null;
    }

    /**
     * The «Date» column: Keeta writes 20261121; a typed «2026-11-21» or an Excel date also reads.
     */
    public static function date(mixed $value): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }
        $text = trim((string) $value);
        if (preg_match('/^(\d{4})(\d{2})(\d{2})$/', $text, $m) || preg_match('/^(\d{4})[-\/.](\d{1,2})[-\/.](\d{1,2})/', $text, $m)) {
            return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? sprintf('%04d-%02d-%02d', $m[1], $m[2], $m[3]) : null;
        }
        if (is_numeric($text) && (float) $text > 20000 && (float) $text < 80000) {
            return ExcelDate::excelToDateTimeObject((float) $text)->format('Y-m-d');
        }

        return null;
    }

    /**
     * @param  list<list<mixed>>  $sheet
     * @return array{0: int, 1: array<string, int>}
     */
    private static function locate(array $sheet): array
    {
        foreach (array_slice($sheet, 0, 20, true) as $index => $row) {
            $headers = array_map([self::class, 'normalise'], $row);
            if (! in_array('courierid', $headers, true)) {
                continue;
            }
            $col = [];
            $taken = [];
            foreach (self::COLUMNS as $field => $endings) {
                foreach ($headers as $at => $header) {
                    if ($header === '' || isset($taken[$at])) {
                        continue;
                    }
                    foreach ($endings as $ending) {
                        if ($header === $ending || str_ends_with($header, $ending)) {
                            $col[$field] = $at;
                            $taken[$at] = true;

                            continue 3;
                        }
                    }
                }
            }
            if (isset($col['date'], $col['courier_id'], $col['delivered'])) {
                return [$index, $col];
            }
        }

        throw ValidationException::withMessages(['file' => 'هذا ليس تقرير كيتا اليومي: لم نجد أعمدة «Date» و«Courier ID» و«Delivered tasks».']);
    }

    /** @return list<list<mixed>> */
    private static function rows(string $path): array
    {
        try {
            $book = IOFactory::load($path);
        } catch (\Throwable $e) {
            report($e);
            throw ValidationException::withMessages(['file' => 'تعذّرت قراءة الملف — ارفع تقرير كيتا كما نزل (Excel أو CSV).']);
        }

        return $book->getActiveSheet()->toArray(null, true, false, false);
    }

    private static function courierId(mixed $value): ?string
    {
        if (is_float($value)) {
            $value = sprintf('%.0f', $value);
        }
        $text = preg_replace('/\s+/u', '', trim((string) $value, " \t\n\r\0\x0B'\""));
        // A long id typed into a number cell can come back as 1.79E+15: refuse it rather than guess.
        if ($text === '' || $text === '-' || preg_match('/e[+-]?\d+$/i', $text)) {
            return null;
        }

        return mb_substr($text, 0, 40);
    }

    private static function yesNo(mixed $value): ?bool
    {
        $text = mb_strtolower(trim((string) $value));

        return match (true) {
            in_array($text, ['yes', 'y', 'true', '1', 'نعم'], true) => true,
            in_array($text, ['no', 'n', 'false', '0', 'لا'], true) => false,
            default => null,
        };
    }

    private static function count(mixed $value): int
    {
        $number = self::number($value);

        return $number === null ? 0 : max(0, (int) round($number));
    }

    private static function rate(mixed $value): ?float
    {
        $text = trim((string) $value);
        if (str_ends_with($text, '%')) {
            $number = self::number(rtrim($text, '%'));

            return $number === null ? null : round($number / 100, 4);
        }
        $number = self::number($value);

        return $number === null ? null : round($number, 4);
    }

    private static function number(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }
        $text = str_replace([',', ' '], '', trim((string) $value));

        return is_numeric($text) ? (float) $text : null;
    }

    private static function text(mixed $value): string
    {
        return trim(preg_replace('/\s+/u', ' ', (string) $value));
    }

    private static function clock(string $time): int
    {
        [$hours, $minutes] = array_map('intval', explode(':', $time));

        return $hours * 60 + $minutes;
    }

    private static function normalise(mixed $value): string
    {
        return preg_replace('/[^a-z0-9]/', '', mb_strtolower(trim((string) $value)));
    }
}
