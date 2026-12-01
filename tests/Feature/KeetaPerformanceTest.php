<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Company;
use App\Models\Contract;
use App\Models\ContractAssignment;
use App\Models\DailyLog;
use App\Models\Employee;
use App\Models\KeetaPerformanceDay;
use App\Models\Role;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\TestCase;

/**
 * «أداء سائقي كيتا»: Keeta's daily report per courier (client, 2026-11-22), uploaded and read back
 * per period, per courier and per driver — only to be seen.
 *
 * The file below, in Keeta's own headers: courier 1001 (our Ahmed, on the Keeta contract) on the
 * 20th and 21st, courier 2002 (another 3PL's, nobody's here) on the 21st, courier 3003 (our Sara,
 * on another contract) on the 21st, and a row with no courier id.
 *
 * Ahmed's 20th: 12 delivered, rejected 3 (1 by him + 2 timed out), on-time 0.5, avg 30 min, shifts
 * 12–14 qualified (2 hr) and 14–16 unqualified (45 min online) → 1 missed, 75 minutes short.
 * Ahmed's 21st: 8 delivered, 1 rejected (auto), on-time 1, avg 20 min, «-» where Keeta writes it.
 */
class KeetaPerformanceTest extends TestCase
{
    use RefreshDatabase;

    /** Keeta's 29 headers, in its order. */
    private const HEADERS = [
        ' Date', 'Courier ID', 'Courier first name', 'Courier last name', 'Supervisor', 'Vehicle type', 'Courier Type',
        'Shift_Attendance summary based on valid online duration', 'Shift_On-Shift?', 'Shift_Valid Day?',
        'Shift_Courier App Online Time', 'Shift_Valid Online Time', 'Shift_Peak Online Hours',
        'Task volumes_Accepted tasks', 'Task volumes_Tasks with restaurant arrivals', 'Task volumes_Delivered tasks',
        'Task volumes_Large order tasks completed', 'Task volumes_Cancelled Tasks', 'Task volumes_Rejected Tasks',
        'Task volumes_Rejected Tasks (Courier)', 'Task volumes_Rejected Tasks (Auto)',
        'Task volumes_Post-order acceptance D-liable task order cancellation volume',
        'Task volumes_Courier assessment task order delivered order rate', 'Delivery experience_On-time rate (D)',
        'Delivery experience_Large order on-time rate', 'Delivery experience_Avg Delivery Time of Delivered Orders',
        'Delivery experience_Delivered Orders Prop. (Over 55min)', 'Delivery experience_Overdue order tasks',
        'Delivery experience_Severely overdue order tasks',
    ];

    private const MERSAL = 'THATBAIQ MERSAL FOR HOME DELIVERY FOR CONSUMER GOODS COMPANY';

    private const OTHER = 'MK DELIVERY FOR CONSUMABLES DELIVERIES CO';

    private Company $company;

    private User $admin;

    private Contract $keeta;

    private Contract $other;

    private Employee $ahmed;

    private Employee $sara;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-25 10:00:00');

        $this->company = Company::create(['name' => 'Perf Co', 'code' => 'perf', 'enabled_modules' => Company::DEFAULT_MODULES, 'is_active' => true]);
        app()->instance('current_company_id', $this->company->id);
        $this->admin = User::create(['name' => 'Admin', 'email' => 'admin@perf.test', 'password' => bcrypt('password'), 'role' => 'admin', 'company_id' => $this->company->id]);

        $client = Client::create(['name' => 'Keeta', 'company_id' => $this->company->id]);
        $this->keeta = $this->contract($client, 'كيتا', 'CON-K');
        $this->other = $this->contract($client, 'سوق', 'CON-S');
        $this->ahmed = $this->driver('Ahmed Ali', $this->keeta, '1001');
        $this->sara = $this->driver('Sara Noor', $this->other, '3003');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_the_daily_report_is_stored_per_courier_and_day(): void
    {
        $response = $this->actingAs($this->admin)
            ->post('/api/keeta-performance/import', ['file' => $this->file($this->rows())], ['Accept' => 'application/json'])
            ->assertOk();

        $summary = $response->json('summary');
        $this->assertSame(4, $summary['rows']);
        $this->assertSame(3, $summary['couriers']);
        $this->assertSame(['2026-11-20', '2026-11-21'], [$summary['from'], $summary['to']]);
        $this->assertSame([4, 0], [$summary['created'], $summary['replaced']]);
        $this->assertSame(1, $summary['skipped_count'], 'the row without a courier id');
        $this->assertSame('no_courier', $summary['skipped'][0]['reason']);
        $this->assertSame(2, $summary['linked']);
        $this->assertSame([['courier_id' => '2002', 'name' => 'Musa Bello', 'partner' => self::OTHER]], $summary['unlinked']);

        $day = KeetaPerformanceDay::where('courier_id', '1001')->whereDate('work_date', '2026-11-20')->firstOrFail();
        $this->assertSame('Ahmed Ali', $day->courier_name);
        $this->assertSame(self::MERSAL, $day->partner);
        $this->assertTrue($day->on_shift);
        $this->assertTrue($day->valid_day);
        $this->assertEqualsWithDelta(649, $day->online_minutes, 0.001, '10 hr, 49 min');
        $this->assertSame([14, 12, 3, 1, 2], [$day->accepted, $day->delivered, $day->rejected, $day->rejected_by_courier, $day->rejected_auto]);
        $this->assertSame([1, 2, 1], [$day->cancelled, $day->overdue, $day->cancelled_by_courier]);
        $this->assertEqualsWithDelta(0.5, $day->on_time_rate, 0.0001);
        $this->assertEqualsWithDelta(30.0, $day->avg_delivery_minutes, 0.001);
        $this->assertCount(3, $day->shifts);
        $this->assertSame(['from' => '14:00', 'to' => '16:00', 'minutes' => 120, 'on_shift' => true, 'online_minutes' => 45, 'qualified' => false], $day->shifts[2]);
        $this->assertSame([2, 1], [$day->shifts_scheduled, $day->shifts_missed]);
        $this->assertEqualsWithDelta(75, $day->short_minutes, 0.001);

        // Keeta's «-»: a count reads 0, a rate stays unknown.
        $quiet = KeetaPerformanceDay::where('courier_id', '2002')->firstOrFail();
        $this->assertSame(0, $quiet->rejected);
        $this->assertNull($quiet->on_time_rate);
        $this->assertNull($quiet->valid_day);

        // Seen, never written anywhere else.
        $this->assertSame(0, DailyLog::count());
    }

    public function test_uploading_the_same_days_again_replaces_them(): void
    {
        $this->actingAs($this->admin)->post('/api/keeta-performance/import', ['file' => $this->file($this->rows())], ['Accept' => 'application/json'])->assertOk();

        $rows = $this->rows();
        $rows[0][15] = 13; // Ahmed's 20th: one more delivery
        $rows[] = $this->row(20261122, '1001', 'Ahmed', 'Ali', self::MERSAL, 5, 0, 0, 1);
        $summary = $this->actingAs($this->admin)
            ->post('/api/keeta-performance/import', ['file' => $this->file($rows)], ['Accept' => 'application/json'])
            ->assertOk()->json('summary');

        $this->assertSame([1, 4], [$summary['created'], $summary['replaced']]);
        $this->assertSame(5, KeetaPerformanceDay::count());
        $this->assertSame(13, KeetaPerformanceDay::where('courier_id', '1001')->whereDate('work_date', '2026-11-20')->value('delivered'));
    }

    public function test_the_period_is_added_up_per_courier_and_linked_to_our_driver(): void
    {
        $this->import();

        $response = $this->actingAs($this->admin)->getJson('/api/keeta-performance')->assertOk();
        $this->assertSame(['2026-11-01', '2026-11-21'], [$response->json('from'), $response->json('to')], 'the month of the last day stored');
        $this->assertSame(['2026-11-20', '2026-11-21'], [$response->json('first'), $response->json('last')]);
        $this->assertEqualsCanonicalizing([self::MERSAL, self::OTHER], array_column($response->json('partners'), 'name'));

        $couriers = collect($response->json('couriers'))->keyBy('courier_id');
        $this->assertSame('1001', $response->json('couriers.0.courier_id'), 'most rejections first');
        $ahmed = $couriers['1001'];
        $this->assertSame($this->ahmed->id, $ahmed['employee']['id']);
        $this->assertSame([2, 2, 20, 4, 1, 3], [$ahmed['days'], $ahmed['valid_days'], $ahmed['delivered'], $ahmed['rejected'], $ahmed['rejected_by_courier'], $ahmed['rejected_auto']]);
        // On time: 12 × 0.5 + 8 × 1 over 20 delivered = 0.7; average time: (12 × 30 + 8 × 20) / 20 = 26.
        $this->assertEqualsWithDelta(0.7, $ahmed['on_time_rate'], 0.0001);
        $this->assertEqualsWithDelta(26.0, $ahmed['avg_delivery_minutes'], 0.001);
        $this->assertSame([3, 1], [$ahmed['shifts_scheduled'], $ahmed['shifts_missed']]);
        $this->assertNull($couriers['2002']['employee']);
        $this->assertSame(3, $response->json('totals.couriers'));
        $this->assertSame(2, $response->json('totals.linked'));

        // One partner only, and a period that leaves the 21st out.
        $other = $this->actingAs($this->admin)->getJson('/api/keeta-performance?partner='.urlencode(self::OTHER))->assertOk();
        $this->assertSame(['2002'], array_column($other->json('couriers'), 'courier_id'));
        $first = $this->actingAs($this->admin)->getJson('/api/keeta-performance?from=2026-11-20&to=2026-11-20')->assertOk();
        $this->assertSame(['1001'], array_column($first->json('couriers'), 'courier_id'));
        $this->assertSame(12, $first->json('couriers.0.delivered'));
    }

    public function test_a_couriers_days_carry_their_shifts_and_the_driver_finds_his_own(): void
    {
        $this->import();

        $days = $this->actingAs($this->admin)->getJson('/api/keeta-performance/couriers/1001?from=2026-11-01&to=2026-11-30')->assertOk();
        $this->assertSame($this->ahmed->id, $days->json('employee.id'));
        $this->assertSame(['2026-11-21', '2026-11-20'], array_column($days->json('days'), 'work_date'));
        $this->assertSame(false, $days->json('days.1.shifts.2.qualified'));

        $own = $this->actingAs($this->admin)->getJson("/api/employees/{$this->ahmed->id}/keeta-performance")->assertOk();
        $this->assertSame(['1001'], $own->json('courier_ids'));
        $this->assertSame('2026-11-21', $own->json('last'));
        $this->assertCount(2, $own->json('days'));
    }

    public function test_a_file_that_is_not_keetas_daily_report_is_refused(): void
    {
        $book = new Spreadsheet;
        $book->getActiveSheet()->fromArray([['Courier ID', 'Current estimated level'], ['1001', 'A']]);

        $this->actingAs($this->admin)
            ->post('/api/keeta-performance/import', ['file' => $this->upload($book)], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('file');
        $this->assertSame(0, KeetaPerformanceDay::count());
    }

    public function test_viewing_follows_the_operations_board_and_uploading_the_daily_log_clerk(): void
    {
        Role::withoutGlobalScopes()->forceCreate(['name' => 'مشاهد', 'company_id' => $this->company->id, 'allowed_modules' => ['operations.view']]);
        Role::withoutGlobalScopes()->forceCreate(['name' => 'مركبات', 'company_id' => $this->company->id, 'allowed_modules' => ['vehicles.view']]);
        $viewer = User::create(['name' => 'Viewer', 'email' => 'viewer@perf.test', 'password' => bcrypt('password'), 'role' => 'مشاهد', 'company_id' => $this->company->id]);
        $fleet = User::create(['name' => 'Fleet', 'email' => 'fleet@perf.test', 'password' => bcrypt('password'), 'role' => 'مركبات', 'company_id' => $this->company->id]);

        $this->actingAs($viewer)->getJson('/api/keeta-performance')->assertOk();
        $this->actingAs($viewer)->post('/api/keeta-performance/import', ['file' => $this->file($this->rows())], ['Accept' => 'application/json'])->assertStatus(403);
        $this->actingAs($fleet)->getJson('/api/keeta-performance')->assertStatus(403);
    }

    public function test_a_user_restricted_to_his_contracts_sees_only_their_drivers(): void
    {
        $this->import();
        Role::withoutGlobalScopes()->forceCreate(['name' => 'مشرف كيتا', 'company_id' => $this->company->id, 'allowed_modules' => ['operations.view', 'employees.scope_contracts']]);
        $supervisor = User::create(['name' => 'Supervisor', 'email' => 'sup@perf.test', 'password' => bcrypt('password'), 'role' => 'مشرف كيتا', 'company_id' => $this->company->id]);
        $own = Employee::create([
            'name' => 'Supervisor', 'company_id' => $this->company->id, 'status' => 'active', 'role_category' => 'admin',
            'date_of_joining' => '2026-01-01', 'actual_salary' => 0, 'official_salary' => 100,
        ]);
        $own->forceFill(['user_id' => $supervisor->id])->save();
        ContractAssignment::create(['employee_id' => $own->id, 'contract_id' => $this->keeta->id, 'start_date' => '2026-01-01', 'status' => 'active', 'company_id' => $this->company->id]);

        $seen = $this->actingAs($supervisor)->getJson('/api/keeta-performance')->assertOk();
        $this->assertSame(['1001'], array_column($seen->json('couriers'), 'courier_id'), 'not Sara (other contract), not the unlinked courier');
        $this->actingAs($supervisor)->getJson('/api/keeta-performance/couriers/3003')->assertNotFound();
        $this->actingAs($supervisor)->getJson('/api/keeta-performance/couriers/2002')->assertNotFound();
        $this->actingAs($supervisor)->getJson("/api/employees/{$this->sara->id}/keeta-performance")->assertNotFound();
    }

    public function test_another_companys_days_are_not_seen(): void
    {
        $this->import();
        $other = Company::create(['name' => 'Other', 'code' => 'oth', 'enabled_modules' => Company::DEFAULT_MODULES, 'is_active' => true]);
        $otherAdmin = User::create(['name' => 'Other', 'email' => 'admin@oth.test', 'password' => bcrypt('password'), 'role' => 'admin', 'company_id' => $other->id]);
        app()->instance('current_company_id', $other->id);

        $this->actingAs($otherAdmin)->getJson('/api/keeta-performance')->assertOk()->assertJsonCount(0, 'couriers');
    }

    // ── helpers ──────────────────────────────────────────────────────────────────

    private function import(): void
    {
        $this->actingAs($this->admin)->post('/api/keeta-performance/import', ['file' => $this->file($this->rows())], ['Accept' => 'application/json'])->assertOk();
    }

    /** @return list<list<mixed>> */
    private function rows(): array
    {
        $ahmed20 = $this->row(20261120, '1001', 'Ahmed', 'Ali', self::MERSAL, 12, 3, 1, 2);
        $ahmed20[7] = '00:00-03:00,Off-Shift,7 min, 48 sec|12:00-14:00,On-Shift,2 hr,qualified|14:00-16:00,On-Shift,45 min,unqualified';
        $ahmed20[13] = 14;     // accepted
        $ahmed20[17] = 1;      // cancelled
        $ahmed20[21] = 1;      // cancelled by him after accepting
        $ahmed20[23] = 0.5;    // on time
        $ahmed20[25] = 30;     // average minutes
        $ahmed20[27] = 2;      // overdue

        $ahmed21 = $this->row(20261121, '1001', 'Ahmed', 'Ali', self::MERSAL, 8, 1, 0, 1);
        $ahmed21[23] = 1;
        $ahmed21[25] = 20;

        $quiet = $this->row(20261121, '2002', 'Musa', 'Bello', self::OTHER, 0, '-', '-', '-');
        $quiet[7] = '12:00-14:00,Off-Shift,0 sec';
        $quiet[8] = 'No';
        $quiet[9] = '-';
        $quiet[23] = '-';
        $quiet[25] = '-';

        $sara = $this->row(20261121, '3003', 'Sara', 'Noor', self::MERSAL, 5, 0, 0, 0);
        $nobody = $this->row(20261121, '', 'No', 'Id', self::MERSAL, 3, 0, 0, 0);

        return [$ahmed20, $ahmed21, $quiet, $sara, $nobody];
    }

    /** @return list<mixed> */
    private function row(int $date, string $courierId, string $first, string $last, string $partner, int $delivered, int|string $rejected, int|string $byCourier, int|string $auto): array
    {
        return [
            $date, $courierId, $first, $last, $partner, 'Private Car', '3PL',
            '12:00-14:00,On-Shift,2 hr,qualified', 'Yes', 'Yes', '10 hr, 49 min', '10 hr, 51 min', '0 sec',
            $delivered, $delivered, $delivered, 0, 0, $rejected, $byCourier, $auto, 0, 1, 1, '-', 25, 0, 0, 0,
        ];
    }

    /** @param  list<list<mixed>>  $rows */
    private function file(array $rows): UploadedFile
    {
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->fromArray(self::HEADERS);
        foreach ($rows as $i => $row) {
            foreach ($row as $c => $value) {
                // Keeta writes the courier id as text; a long id in a number cell would lose digits.
                $sheet->getCell([$c + 1, $i + 2])->setValueExplicit($value, $c === 1 ? 's' : (is_string($value) ? 's' : 'n'));
            }
        }

        return $this->upload($book);
    }

    private function upload(Spreadsheet $book): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'kperf').'.xlsx';
        IOFactory::createWriter($book, 'Xlsx')->save($path);

        return new UploadedFile($path, 'report.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }

    private function contract(Client $client, string $name, string $number): Contract
    {
        return Contract::create([
            'client_id' => $client->id, 'contract_number' => $number, 'name' => $name,
            'payment_type' => 'fixed', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31',
            'client_payment_method' => 'fixed', 'driver_payment_method' => 'fixed',
            'company_id' => $this->company->id, 'currency' => 'KWD', 'default_required_work_days' => 26,
            'is_validity_enabled' => false,
        ]);
    }

    private function driver(string $name, Contract $contract, string $courierId): Employee
    {
        $employee = Employee::create([
            'name' => $name, 'company_id' => $this->company->id, 'status' => 'active',
            'role_category' => 'driver', 'date_of_joining' => '2026-01-01', 'actual_salary' => 0, 'official_salary' => 100,
        ]);
        ContractAssignment::create([
            'employee_id' => $employee->id, 'contract_id' => $contract->id, 'courier_id' => $courierId,
            'start_date' => '2026-01-01', 'status' => 'active', 'company_id' => $this->company->id,
        ]);

        return $employee;
    }
}
