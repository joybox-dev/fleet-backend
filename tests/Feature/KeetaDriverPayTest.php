<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Company;
use App\Models\Contract;
use App\Models\ContractAssignment;
use App\Models\DailyLog;
use App\Models\DriverContractOverride;
use App\Models\Employee;
use App\Models\KeetaInvoice;
use App\Models\KeetaInvoiceRider;
use App\Models\KeetaLevelSnapshot;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\ContractSheetService;
use App\Services\KeetaDriverPayService;
use App\Services\KeetaRevenueService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The owner's Keeta scenario («السيناريو المحسّن المعتدل», from August 2026), checked against the
 * formulas of the client's own workbook «حساب رواتب كيتا شهر 8»:
 *
 *   S/A/B and valid (≥ 280 orders, ≤ 4 invalid days): 350 / 300 / 250 ± 0.550 per order from 400;
 *   C/D or not valid: 0.400 per order; plus 25 from 500 orders, 35 from 600.
 *
 * The level comes from the experience incentive on Keeta's statement (370 S · 270 A · 170 B ·
 * 50 C · 0 D), the orders and valid days from the same row — Keeta's count is the one paid.
 */
class KeetaDriverPayTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $admin;

    private Contract $contract;

    private Vehicle $vehicle;

    private int $courier = 100;

    /** @var array<int, string> courier id by driver */
    private array $couriers = [];

    /** @var array<int, int> assignment id by driver */
    private array $assignments = [];

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-09-20 10:00:00');

        $this->company = Company::create(['name' => 'Keeta Pay Co', 'code' => 'keetapay', 'enabled_modules' => Company::DEFAULT_MODULES, 'is_active' => true]);
        app()->instance('current_company_id', $this->company->id);

        $this->admin = User::create([
            'name' => 'Admin', 'email' => 'admin@keetapay.test', 'password' => bcrypt('password'),
            'role' => 'admin', 'company_id' => $this->company->id,
        ]);
        $client = Client::create(['name' => 'Keeta', 'company_id' => $this->company->id]);
        $this->vehicle = Vehicle::create(['plate_number' => 'KP-1', 'make' => 'Toyota', 'status' => 'working', 'company_id' => $this->company->id, 'vehicle_type_id' => 2]);

        // The contract's own driver rule — fixed 300 for 400 orders — stays for the months before.
        $this->contract = Contract::create([
            'client_id' => $client->id, 'contract_number' => 'CON-KP', 'name' => 'كيتا',
            'payment_type' => 'fixed', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31',
            'client_payment_method' => 'fixed', 'driver_payment_method' => 'fixed',
            'company_id' => $this->company->id, 'currency' => 'KWD', 'default_required_work_days' => 26,
            'client_pricing_rules' => ['2' => ['payment_method' => 'fixed', 'fixed_amount' => 500]],
            'driver_pricing_rules' => ['2' => ['vehicle_type_id' => '2', 'payment_method' => 'fixed', 'fixed_amount' => 300, 'fixed_target' => 400, 'fixed_deficit_rate' => 0.75]],
        ]);
        $this->contract->forceFill([
            'keeta_settlement_from' => '2026-08-01',
            'keeta_pay_rules' => KeetaDriverPayService::DEFAULT_RULES,
        ])->saveQuietly();

        KeetaRevenueService::forget();
    }

    protected function tearDown(): void
    {
        KeetaRevenueService::forget();
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_each_level_is_paid_the_way_the_workbook_computes_it(): void
    {
        $invoice = $this->invoice(2026, 8);
        $cases = [
            // name => [orders, valid days, experience incentive, expected pay] — rows of the workbook.
            'S valid, 550' => [550, 29, 370, 457.5],     // 350 + 150 × 0.55 + 25
            'A valid, 591' => [591, 29, 270, 430.05],    // 300 + 191 × 0.55 + 25
            'B valid, 392' => [392, 28, 170, 245.6],     // 250 − 8 × 0.55
            'C, 401' => [401, 30, 50, 160.4],            // 401 × 0.4
            'D, 483' => [483, 26, 0, 193.2],             // 483 × 0.4
            'A, 6 invalid days' => [470, 25, 270, 188.0], // not valid: 470 × 0.4
            'A, 650' => [650, 29, 270, 472.5],           // 300 + 250 × 0.55 + 35
            'B, under 280' => [270, 29, 170, 108.0],     // not valid: 270 × 0.4
        ];
        $drivers = [];
        foreach ($cases as $name => [$orders, $validDays, $incentive]) {
            $drivers[$name] = $this->driver($name);
            $this->logs($drivers[$name], '2026-08', 10, 1);
            $this->rider($invoice, $drivers[$name], $orders, $validDays, $incentive);
        }

        $sheet = $this->sheet(2026, 8);
        foreach ($cases as $name => [, , , $expected]) {
            $row = $sheet[$drivers[$name]->id];
            $this->assertSame('keeta_tiers', $row['payment_method'], $name);
            $this->assertEqualsWithDelta($expected, $row['gross_contract_earnings'], 0.0005, $name);
        }
        $this->assertSame(591, $sheet[$drivers['A valid, 591']->id]['orders_count'], 'Keeta\'s count is the one paid, not the 10 logged');
    }

    /**
     * A rider who joined during the month is paid his level's incentive in part — the amount × his
     * valid days ÷ (the month's days − 4). October 2026, live: 170 × 26 ÷ 27 = 163.710 is level B,
     * 50 × 25 ÷ 27 = 46.295 and 50 × 18 ÷ 27 = 33.335 are level C. They used to name no level, and
     * the month's orders were left unpriced.
     */
    public function test_a_part_incentive_of_a_rider_who_joined_mid_month_still_names_his_level(): void
    {
        $rules = KeetaDriverPayService::DEFAULT_RULES;

        $this->assertSame('B', KeetaDriverPayService::tierOf(163.710, $rules, 26.0, 31));
        $this->assertSame('C', KeetaDriverPayService::tierOf(46.295, $rules, 25.0, 31));
        $this->assertSame('C', KeetaDriverPayService::tierOf(33.335, $rules, 18.0, 31));
        // The full amount is read as before; an amount that names no level stays unknown.
        $this->assertSame('A', KeetaDriverPayService::tierOf(270.0, $rules));
        $this->assertNull(KeetaDriverPayService::tierOf(100.0, $rules, 26.0, 31));
        $this->assertNull(KeetaDriverPayService::tierOf(163.710, $rules));
    }

    public function test_the_owner_can_set_a_riders_invalid_days_by_hand(): void
    {
        $invoice = $this->invoice(2026, 8);
        $driver = $this->driver('Abdelseid');
        $this->logs($driver, '2026-08', 25, 18);
        $rider = $this->rider($invoice, $driver, 470, 25, 270);

        $this->assertEqualsWithDelta(188.0, $this->sheet(2026, 8)[$driver->id]['gross_contract_earnings'], 0.0005, '31 − 25 = 6 invalid days: paid per order');

        $rider->update(['invalid_days_override' => 4]);
        KeetaRevenueService::forget();
        $this->assertEqualsWithDelta(338.5, $this->sheet(2026, 8)[$driver->id]['gross_contract_earnings'], 0.0005, '4 by hand: A salary 300 + 70 × 0.55');
    }

    /**
     * A driver who joined during the month is judged on the days from his joining only (owner,
     * 2026-11-13: Keeta does the same). Joined 6 August: 26 days are his, 25 valid → 1 invalid day,
     * paid his A salary; counted from the 1st he would have 6 and be paid per order.
     */
    public function test_the_days_before_a_driver_joined_are_not_his_invalid_days(): void
    {
        $invoice = $this->invoice(2026, 8);
        $driver = $this->driver('Joined late');
        ContractAssignment::whereKey($this->assignments[$driver->id])->update(['start_date' => '2026-08-06']);
        $this->logs($driver, '2026-08', 25, 18);
        // Keeta's part incentive for A: 270 × 25 ÷ 27.
        $this->rider($invoice, $driver, 470, 25, 250.0);

        $this->assertEqualsWithDelta(338.5, $this->sheet(2026, 8)[$driver->id]['gross_contract_earnings'], 0.0005, 'A salary 300 + 70 × 0.55');
    }

    public function test_a_driver_who_worked_but_is_not_on_keetas_statement_holds_the_month(): void
    {
        $invoice = $this->invoice(2026, 8);
        $onStatement = $this->driver('On statement');
        $this->rider($invoice, $onStatement, 450, 29, 170);
        $missing = $this->driver('No courier id');
        $this->logs($missing, '2026-08', 3, 5);

        $build = ContractSheetService::build($this->contract->fresh(), 2026, 8, $this->company->id);
        $rows = collect($build['drivers'])->keyBy('employee_id');

        $this->assertEqualsWithDelta(0.0, $rows[$missing->id]['gross_contract_earnings'], 0.0005);
        $blockers = ContractSheetService::approvalBlockers($build['drivers']);
        $this->assertCount(1, $blockers);
        $this->assertSame($missing->id, $blockers[0]['employee_id']);
        $this->assertSame(15, $blockers[0]['unpriced_orders']);
    }

    public function test_before_keetas_statement_the_month_is_an_estimate_that_cannot_be_approved(): void
    {
        $driver = $this->driver('Estimated');
        $this->logs($driver, '2026-09', 18, 25); // 450 orders logged so far
        $snapshot = KeetaLevelSnapshot::create(['company_id' => $this->company->id, 'contract_id' => $this->contract->id, 'year' => 2026, 'month' => 9, 'taken_on' => '2026-09-19']);
        $snapshot->rows()->create(['courier_id' => $this->couriers[$driver->id], 'employee_id' => $driver->id, 'level' => 'A', 'reward' => 270, 'orders' => 450]);

        $build = ContractSheetService::build($this->contract->fresh(), 2026, 9, $this->company->id);
        $row = collect($build['drivers'])->firstWhere('employee_id', $driver->id);

        $this->assertSame('keeta_tiers', $row['payment_method']);
        $this->assertEqualsWithDelta(327.5, $row['gross_contract_earnings'], 0.0005, 'level A from Keeta\'s expected level: 300 + 50 × 0.55');
        $this->assertNotEmpty(ContractSheetService::approvalBlockers($build['drivers']), 'the month waits for Keeta\'s statement');
    }

    public function test_months_before_keeta_keep_the_contracts_own_rule_and_an_override_still_wins(): void
    {
        $july = $this->driver('July');
        $this->logs($july, '2026-07', 26, 16);
        $this->assertSame('fixed', $this->sheet(2026, 7)[$july->id]['payment_method']);

        $invoice = $this->invoice(2026, 8);
        $special = $this->driver('Own deal');
        $this->logs($special, '2026-08', 26, 16);
        $this->rider($invoice, $special, 416, 30, 270);
        DriverContractOverride::create([
            'company_id' => $this->company->id, 'contract_assignment_id' => $this->assignments[$special->id],
            'override_type' => 'fixed', 'custom_fixed_salary' => 260, 'custom_pricing_rules' => ['fixed_amount' => 260],
            'effective_from' => '2026-08-01', 'effective_to' => '2026-08-31', 'customization_reason' => 'اتفاق خاص',
        ]);

        $row = $this->sheet(2026, 8)[$special->id];
        $this->assertSame('fixed', $row['payment_method']);
        $this->assertEqualsWithDelta(260.0, $row['gross_contract_earnings'], 0.0005);
    }

    public function test_the_contract_form_stores_the_scenario_and_switches_it_off(): void
    {
        $rules = [
            'enabled' => true,
            'tier_salaries' => ['S' => 360, 'A' => 300, 'B' => 250],
            'target' => 400, 'surplus_rate' => 0.55, 'deficit_rate' => 0.55,
            'min_orders' => 280, 'max_invalid_days' => 4, 'per_order_rate' => 0.4,
            'achievements' => [['orders' => 600, 'amount' => 35], ['orders' => 500, 'amount' => 25]],
            'tier_incentives' => ['S' => 370, 'A' => 270, 'B' => 170, 'C' => 50, 'D' => 0],
        ];
        $this->actingAs($this->admin)->putJson("/api/contracts/{$this->contract->id}", ['keeta_pay_rules' => $rules])->assertOk();

        $stored = $this->contract->fresh()->keeta_pay_rules;
        $this->assertEquals(360.0, $stored['tier_salaries']['S']);
        $this->assertSame([500, 600], array_column($stored['achievements'], 'orders'), 'kept in order of their thresholds');

        $this->actingAs($this->admin)->putJson("/api/contracts/{$this->contract->id}", ['keeta_pay_rules' => ['enabled' => false]])->assertOk();
        $this->assertNull($this->contract->fresh()->keeta_pay_rules);

        $this->actingAs($this->admin)->putJson("/api/contracts/{$this->contract->id}", ['keeta_pay_rules' => ['enabled' => true, 'target' => -1]])->assertStatus(422);
    }

    /**
     * The contract keeps its own rule for its drivers, and only the ones given the personal
     * exception «حسب مستوى كيتا» are paid by their level (client, 2026-11).
     */
    public function test_only_the_drivers_given_the_level_exception_are_paid_by_their_level(): void
    {
        $this->contract->forceFill(['keeta_pay_rules' => ['enabled' => false, 'per_driver' => true] + KeetaDriverPayService::DEFAULT_RULES])->saveQuietly();
        $this->contract->refresh();
        $this->assertNull(KeetaDriverPayService::rulesFor($this->contract, 2026, 8), 'the contract as a whole is not paid by level');

        $invoice = $this->invoice(2026, 8);
        $byLevel = $this->driver('By level');
        $fixed = $this->driver('Contract rule');
        foreach ([$byLevel, $fixed] as $driver) {
            $this->logs($driver, '2026-07', 26, 16);
            $this->logs($driver, '2026-08', 26, 16);
            $this->rider($invoice, $driver, 591, 29, 270);
        }

        $this->actingAs($this->admin)->postJson("/api/contract-assignments/{$this->assignments[$byLevel->id]}/overrides", [
            'override_type' => 'keeta_tiers', 'effective_from' => '2026-07-01', 'customization_reason' => 'يُدفع حسب مستواه',
        ])->assertCreated();

        $august = $this->sheet(2026, 8);
        $this->assertSame('keeta_tiers', $august[$byLevel->id]['payment_method']);
        $this->assertEqualsWithDelta(430.05, $august[$byLevel->id]['gross_contract_earnings'], 0.0005, '300 + 191 × 0.55 + 25');
        $this->assertSame('fixed', $august[$fixed->id]['payment_method'], 'the rest keep the contract\'s own rule');
        // 300 for the 400-order target, and 16 orders above it at the contract's 0.75.
        $this->assertEqualsWithDelta(312.0, $august[$fixed->id]['gross_contract_earnings'], 0.0005);

        // July is before Keeta settles the contract: there is no level to read, so the contract's rule
        // pays him exactly as it pays the driver beside him.
        $july = $this->sheet(2026, 7);
        $this->assertSame('fixed', $july[$byLevel->id]['payment_method']);
        $this->assertEqualsWithDelta($july[$fixed->id]['gross_contract_earnings'], $july[$byLevel->id]['gross_contract_earnings'], 0.0005);
        $this->assertGreaterThan(0, $july[$byLevel->id]['gross_contract_earnings']);
    }

    public function test_a_level_exception_is_held_like_the_rest_until_keetas_statement_arrives(): void
    {
        $this->contract->forceFill(['keeta_pay_rules' => ['enabled' => false, 'per_driver' => true] + KeetaDriverPayService::DEFAULT_RULES])->saveQuietly();
        $driver = $this->driver('Waiting');
        $this->logs($driver, '2026-09', 10, 16);
        DriverContractOverride::create([
            'company_id' => $this->company->id, 'contract_assignment_id' => $this->assignments[$driver->id],
            'override_type' => 'keeta_tiers', 'effective_from' => '2026-09-01', 'customization_reason' => 'مستوى',
        ]);

        KeetaRevenueService::forget();
        $build = ContractSheetService::build($this->contract->fresh(), 2026, 9, $this->company->id);

        $this->assertSame('keeta_tiers', collect($build['drivers'])->firstWhere('employee_id', $driver->id)['payment_method']);
        $this->assertNotEmpty(ContractSheetService::approvalBlockers($build['drivers']), 'no statement for September yet');
    }

    public function test_the_contract_form_keeps_level_figures_for_the_exceptions_only(): void
    {
        $this->actingAs($this->admin)->putJson("/api/contracts/{$this->contract->id}", ['keeta_pay_rules' => [
            'enabled' => false, 'per_driver' => true, 'tier_salaries' => ['S' => 350, 'A' => 300, 'B' => 230], 'target' => 430,
        ]])->assertOk();

        $stored = $this->contract->fresh()->keeta_pay_rules;
        $this->assertFalse($stored['enabled']);
        $this->assertTrue($stored['per_driver']);
        $this->assertEquals(230.0, $stored['tier_salaries']['B']);
        $this->assertNull(KeetaDriverPayService::rulesFor($this->contract->fresh(), 2026, 8));
        $this->assertSame(430, KeetaDriverPayService::levelRulesFor($this->contract->fresh(), 2026, 8)['target']);
    }

    public function test_the_level_exception_is_refused_on_a_contract_without_level_figures(): void
    {
        $this->contract->forceFill(['keeta_pay_rules' => null])->saveQuietly();
        $driver = $this->driver('No figures');

        $this->actingAs($this->admin)->postJson("/api/contract-assignments/{$this->assignments[$driver->id]}/overrides", [
            'override_type' => 'keeta_tiers', 'effective_from' => '2026-08-01', 'customization_reason' => 'x',
        ])->assertStatus(422)->assertJsonValidationErrors('override_type');

        $this->assertSame(0, DriverContractOverride::count());
    }

    /**
     * From October 2026 (client, 16-11): no salary and no target — a level is paid its orders × the
     * level's price. S 0.850 · A 0.750 · B 0.600 · C/D 0.350 · not valid 0.350. The client's own
     * example: two S riders with 500 and 550 orders are owed 425 and 467.5.
     */
    public function test_a_level_priced_per_order_is_paid_its_orders_times_the_price_without_salary_or_target(): void
    {
        $this->contract->forceFill(['keeta_pay_rules' => array_merge(KeetaDriverPayService::DEFAULT_RULES, [
            'tier_salaries' => ['S' => 350, 'A' => 300, 'B' => 230], 'target' => 430,
            'tier_order_rates' => ['S' => 0.85, 'A' => 0.75, 'B' => 0.6],
            'per_order_rate' => 0.35, 'achievements' => [],
        ])])->saveQuietly();

        $invoice = $this->invoice(2026, 10);
        $cases = [
            // name => [orders, valid days, experience incentive, expected pay]
            'S 500' => [500, 29, 370, 425.0],        // 500 × 0.850
            'S 550' => [550, 29, 370, 467.5],        // 550 × 0.850
            'A 470' => [470, 29, 270, 352.5],        // 470 × 0.750
            'B 300' => [300, 29, 170, 180.0],        // 300 × 0.600
            'C 400' => [400, 29, 50, 140.0],         // 400 × 0.350
            'A, 270 orders' => [270, 29, 270, 94.5], // under 280 — not valid: 270 × 0.350
            'S, 6 invalid days' => [500, 25, 370, 175.0], // not valid: 500 × 0.350
        ];
        $drivers = [];
        foreach ($cases as $name => [$orders, $validDays, $incentive]) {
            $drivers[$name] = $this->driver($name);
            $this->logs($drivers[$name], '2026-10', 5, 1);
            $this->rider($invoice, $drivers[$name], $orders, $validDays, $incentive);
        }

        $sheet = $this->sheet(2026, 10);
        foreach ($cases as $name => [, , , $expected]) {
            $this->assertEqualsWithDelta($expected, $sheet[$drivers[$name]->id]['gross_contract_earnings'], 0.0005, $name);
        }
        $labels = collect($sheet[$drivers['S 500']->id]['calculation_details'])->pluck('label')->implode(' | ');
        $this->assertStringNotContainsString('راتب مستوى', $labels, 'no salary line');
        $this->assertStringNotContainsString('التارغت', $labels, 'no target line');
    }

    public function test_the_contract_form_stores_the_level_order_prices_and_drops_blanks(): void
    {
        $this->actingAs($this->admin)->putJson("/api/contracts/{$this->contract->id}", ['keeta_pay_rules' => [
            'enabled' => true, 'tier_order_rates' => ['S' => 0.85, 'A' => '0.750', 'B' => '', 'C' => 0.4, 'X' => 3],
        ]])->assertOk();

        $this->assertSame(['S' => 0.85, 'A' => 0.75, 'C' => 0.4], $this->contract->fresh()->keeta_pay_rules['tier_order_rates']);
    }

    /** «600» typed for 0.600 would have paid a B rider's 474 orders 284,400 KWD (client, 2026-11-16). */
    public function test_a_price_per_order_above_five_dinars_is_refused_as_a_slip(): void
    {
        $before = $this->contract->fresh()->keeta_pay_rules;

        $this->actingAs($this->admin)->putJson("/api/contracts/{$this->contract->id}", ['keeta_pay_rules' => [
            'enabled' => true, 'tier_order_rates' => ['S' => 0.85, 'B' => 600],
        ]])->assertStatus(422)->assertJsonValidationErrors('keeta_pay_rules.tier_order_rates.B');

        $this->actingAs($this->admin)->putJson("/api/contracts/{$this->contract->id}", ['keeta_pay_rules' => [
            'enabled' => true, 'per_order_rate' => 350,
        ]])->assertStatus(422)->assertJsonValidationErrors('keeta_pay_rules.per_order_rate');

        $this->assertEquals($before, $this->contract->fresh()->keeta_pay_rules, 'nothing saved');
    }

    public function test_c_and_d_can_have_their_own_price_apart_from_not_valid(): void
    {
        $this->contract->forceFill(['keeta_pay_rules' => array_merge(KeetaDriverPayService::DEFAULT_RULES, [
            'tier_order_rates' => ['S' => 0.85, 'A' => 0.75, 'B' => 0.6, 'C' => 0.4],
            'per_order_rate' => 0.35, 'achievements' => [],
        ])])->saveQuietly();

        $invoice = $this->invoice(2026, 10);
        $c = $this->driver('C priced');
        $d = $this->driver('D unpriced');
        $cShort = $this->driver('C not valid');
        foreach ([[$c, 400, 50], [$d, 400, 0], [$cShort, 200, 50]] as [$driver, $orders, $incentive]) {
            $this->logs($driver, '2026-10', 5, 1);
            $this->rider($invoice, $driver, $orders, 29, $incentive);
        }

        $sheet = $this->sheet(2026, 10);
        $this->assertEqualsWithDelta(160.0, $sheet[$c->id]['gross_contract_earnings'], 0.0005, '400 × 0.400');
        $this->assertEqualsWithDelta(140.0, $sheet[$d->id]['gross_contract_earnings'], 0.0005, 'D without a price: 400 × 0.350');
        $this->assertEqualsWithDelta(70.0, $sheet[$cShort->id]['gross_contract_earnings'], 0.0005, 'under 280 — not valid: 200 × 0.350');
    }

    // ─── helpers ───────────────────────────────────────────────────────────────

    private function driver(string $name): Employee
    {
        $employee = Employee::create([
            'name' => $name, 'employee_number' => 'KP-'.(++$this->courier), 'company_id' => $this->company->id,
            'status' => 'active', 'role_category' => 'driver', 'date_of_joining' => '2026-01-01',
        ]);
        $assignment = ContractAssignment::create([
            'employee_id' => $employee->id, 'contract_id' => $this->contract->id, 'courier_id' => (string) $this->courier,
            'start_date' => '2026-01-01', 'status' => 'active', 'company_id' => $this->company->id,
        ]);
        $this->couriers[$employee->id] = (string) $this->courier;
        $this->assignments[$employee->id] = $assignment->id;

        return $employee;
    }

    private function logs(Employee $employee, string $month, int $days, int $orders): void
    {
        foreach (range(1, $days) as $day) {
            DailyLog::create([
                'employee_id' => $employee->id, 'contract_id' => $this->contract->id, 'vehicle_id' => $this->vehicle->id,
                'log_date' => sprintf('%s-%02d', $month, $day), 'driver_status' => 'working', 'orders_count' => $orders,
                'company_id' => $this->company->id, 'created_by' => $this->admin->id,
            ]);
        }
    }

    private function invoice(int $year, int $month): KeetaInvoice
    {
        return KeetaInvoice::create(['company_id' => $this->company->id, 'contract_id' => $this->contract->id, 'year' => $year, 'month' => $month]);
    }

    private function rider(KeetaInvoice $invoice, Employee $employee, int $orders, float $validDays, float $incentive): KeetaInvoiceRider
    {
        KeetaRevenueService::forget();

        return $invoice->riders()->create([
            'courier_id' => $this->couriers[$employee->id], 'employee_id' => $employee->id, 'name' => $employee->name,
            'is_valid' => $incentive > 0, 'valid_days' => $validDays, 'orders' => $orders, 'experience_incentive' => $incentive,
        ]);
    }

    /** @return array<int, array<string, mixed>> the month's sheet rows by driver */
    private function sheet(int $year, int $month): array
    {
        KeetaRevenueService::forget();

        return collect(ContractSheetService::build($this->contract->fresh(), $year, $month, $this->company->id)['drivers'])
            ->keyBy('employee_id')->all();
    }
}
