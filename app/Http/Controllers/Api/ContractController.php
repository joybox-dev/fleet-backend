<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\Contract;
use App\Models\DailyLog;
use App\Models\VehicleType;
use App\Services\ContractScopeService;
use App\Services\KeetaRevenueService;
use App\Services\TalabatRevenueService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ContractController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $allowedIds = ContractScopeService::getAllocatedContractIds();
        $startOfMonth = now()->startOfMonth()->toDateString();
        $endOfMonth = now()->endOfMonth()->toDateString();

        $query = Contract::with(['client:id,name', 'vehicleType:id,name'])
            ->when($allowedIds !== null, fn ($q) => $q->whereIn('id', $allowedIds))
            ->when($request->client_id, fn ($q) => $q->where('client_id', $request->client_id))
            ->when($request->status, fn ($q) => $q->where('status', $request->status))
            ->when($request->boolean('active_only'), fn ($q) => $q->where('status', 'active'))
            ->when($request->vehicle_type_id, fn ($q) => $q->where(function ($query) use ($request) {
                $query->where('vehicle_type_id', $request->vehicle_type_id)
                    ->orWhereNull('vehicle_type_id');
            }))
            ->withCount([
                // On the contract TODAY: an assignment ended by its date keeps its «active» flag.
                'assignments as active_drivers_count' => fn ($q) => $q->current(),
            ])
            ->withSum([
                'dailyLogs as current_month_orders' => fn ($q) => $q->whereBetween('log_date', [$startOfMonth, $endOfMonth]),
            ], 'orders_count')
            ->withSum([
                'dailyLogs as current_month_cash' => fn ($q) => $q->whereBetween('log_date', [$startOfMonth, $endOfMonth]),
            ], 'cash_collected')
            ->orderByRaw("FIELD(status, 'active', 'suspended', 'ended') ASC")
            ->orderBy('name');

        $contracts = $query->paginate(100);

        return response()->json($contracts);
    }

    /**
     * The payment method a contract states per vehicle type IS the contract's payment method.
     *
     * It is stored twice: once as a column, and once inside every pricing rule. The edit form only
     * ever writes the rules, so demanding the column turned "a contract must say how it pays" into
     * "fill in a field the screen does not show" — and locked the owner out of the very contracts
     * he was trying to complete. The column is filled from the rules whenever the request leaves it
     * out, so the requirement below now falls only on a request that states the method NOWHERE.
     */
    private function inferPaymentMethods(Request $request): void
    {
        foreach (['client', 'driver'] as $side) {
            $field = $side.'_payment_method';
            if (filled($request->input($field))) {
                continue;
            }

            $methods = collect($request->input($side.'_pricing_rules') ?: [])
                ->pluck('payment_method')
                ->filter();

            if ($methods->isEmpty()) {
                continue;
            }

            // A contract prices EACH VEHICLE TYPE its own way — عقد الدوائية pays the سيكل a fixed
            // salary and the صالون by bands — and both engines read the method out of the type's
            // own rule. This column is only the fallback for a type that has no rule at all, so it
            // takes whichever method covers the most types rather than refusing the contract for
            // holding more than one. It used to be filled only when every type agreed, which left
            // a legitimate mixed contract unsaveable: "The driver payment method field is required".
            $dominant = $methods->countBy()->sortDesc()->keys()->first();
            $request->merge([$field => $dominant]);
        }
    }

    public function store(Request $request): JsonResponse
    {
        if (! $request->user()->can('contracts.create')) {
            return response()->json(['message' => 'غير مصرح لك بإضافة عقد جديد.'], 403);
        }

        $this->inferPaymentMethods($request);

        $companyId = app('current_company_id');

        $validated = $request->validate([
            'client_id' => 'required|exists_in_company:clients,id',
            'contract_number' => [
                'required',
                'string',
                Rule::unique('contracts', 'contract_number')->where('company_id', $companyId)->whereNull('deleted_at'),
            ],
            'name' => 'required|string|max:255',
            'client_name' => 'nullable|string|max:255',
            'status' => 'nullable|in:active,suspended,ended',
            'currency' => 'nullable|in:KWD,SAR,QAR',
            // Neither pricing engine reads this column — each vehicle type's own rule names its
            // method — so it is accepted for the screens that still show it, never demanded.
            'payment_type' => 'nullable|in:per_order,hourly,fixed,hybrid',

            // Backwards compatibility
            'rate_per_order' => 'nullable|numeric|min:0',
            'fixed_monthly' => 'nullable|numeric|min:0',

            // Defaults and customizations
            'default_order_commission' => 'nullable|numeric|min:0',
            'default_absence_divisor' => 'nullable|integer|min:1',
            'default_monthly_target' => 'nullable|integer|min:0',
            'default_daily_target' => 'nullable|integer|min:0',
            'required_vehicles_count' => 'nullable|integer|min:0',

            'expected_monthly_revenue' => 'nullable|numeric|min:0',
            'expected_monthly_expenses' => 'nullable|numeric|min:0',
            'target_profit_margin' => 'nullable|numeric|min:0|max:100',
            'expected_total_profit' => 'nullable|numeric|min:0',

            'default_required_valid_days' => 'nullable|integer|min:0',
            // Payroll prices every month per day against this. It was optional and blank on
            // 15 of 18 contracts, and a hardcoded 28 quietly stood in for it.
            'default_required_work_days' => 'required|integer|min:1|max:31',

            'start_date' => 'required|date',
            'end_date' => 'nullable|date|after:start_date',
            'is_validity_enabled' => 'nullable|boolean',
            'notes' => 'nullable|string|max:1000',

            // New Pricing Rules & Vehicle Types
            'vehicle_type_id' => 'nullable|exists_in_company:vehicle_types,id',
            // How the contract bills and how it pays are the two numbers everything else is built
            // from, so neither may be left for the engines to guess at.
            'client_payment_method' => 'required|string|in:fixed,zones,tiers,hybrid',
            'client_pricing_rules' => [
                'required', 'array',
                function ($attribute, $value, $fail) use ($request) {
                    // Keeta and Talabat price their own orders; the contract's vehicle types only set driver pay.
                    if ($request->filled('keeta_settlement_from') || $request->filled('talabat_settlement_from')) {
                        return;
                    }
                    foreach ($this->pricingRuleProblems($value, $request->input('client_payment_method'), 'client') as $problem) {
                        $fail($problem);
                    }
                },
            ],
            'driver_payment_method' => [
                'required',
                'string',
                'in:fixed,zones,tiers,hybrid,zones_tiers,tiered_zones',
                function ($attribute, $value, $fail) use ($request) {
                    foreach ($this->zoneWithoutClientMap(
                        $request->input('driver_pricing_rules'),
                        $request->input('client_pricing_rules'),
                        $value,
                        $request->input('client_payment_method'),
                    ) as $problem) {
                        $fail($problem);
                    }
                },
            ],
            'driver_pricing_rules' => [
                'required', 'array',
                function ($attribute, $value, $fail) use ($request) {
                    foreach ($this->pricingRuleProblems($value, $request->input('driver_payment_method'), 'driver') as $problem) {
                        $fail($problem);
                    }
                },
            ],
            'capacity_target' => 'nullable|integer|min:0',
            'capacity_pricing_rules' => 'nullable|array',
            // «كشف كيتا الشهري»: from this month the client is billed by Keeta's own statement.
            'keeta_settlement_from' => 'nullable|date',
        ] + self::KEETA_PAY_RULES + self::TALABAT_RULES, self::KEETA_PAY_MESSAGES);
        $keetaFrom = $this->keetaMonth($validated);
        $keetaPay = $this->keetaPay($validated);
        [$talabatFrom, $talabatRates] = $this->talabatSettings($validated);
        unset($validated['keeta_settlement_from'], $validated['keeta_pay_rules'], $validated['talabat_settlement_from'], $validated['talabat_rates']);

        if (empty($validated['client_name'])) {
            $client = Client::find($validated['client_id']);
            $validated['client_name'] = $client ? $client->name : 'Default Client';
        }
        if (empty($validated['status'])) {
            $validated['status'] = 'active';
        }
        if (empty($validated['currency'])) {
            $validated['currency'] = 'KWD';
        }

        if (isset($validated['rate_per_order']) && ! isset($validated['default_order_commission'])) {
            $validated['default_order_commission'] = $validated['rate_per_order'];
        }

        $contract = Contract::create($validated);
        if ($keetaFrom !== false) {
            $contract->forceFill(['keeta_settlement_from' => $keetaFrom])->saveQuietly();
        }
        $this->saveTalabat($contract, $talabatFrom, $talabatRates);
        if ($keetaPay !== false) {
            $contract->forceFill(['keeta_pay_rules' => $keetaPay])->saveQuietly();
        }

        return response()->json($contract->load('client:id,name'), 201);
    }

    public function show(Contract $contract): JsonResponse
    {
        $allowedIds = ContractScopeService::getAllocatedContractIds();
        if ($allowedIds !== null && ! in_array($contract->id, $allowedIds)) {
            return response()->json(['message' => 'عذراً، ليس لديك صلاحية للوصول لهذا العقد.'], 403);
        }

        return response()->json($contract->load(['client', 'assignments.employee']));
    }

    public function update(Request $request, Contract $contract): JsonResponse
    {
        if (! $request->user()->can('contracts.edit')) {
            return response()->json(['message' => 'غير مصرح لك بتعديل العقود.'], 403);
        }

        $this->inferPaymentMethods($request);

        $companyId = app('current_company_id');

        $validated = $request->validate([
            'client_id' => 'sometimes|exists_in_company:clients,id',
            'contract_number' => [
                'sometimes',
                'string',
                Rule::unique('contracts', 'contract_number')->ignore($contract->id)->where('company_id', $companyId)->whereNull('deleted_at'),
            ],
            'name' => 'sometimes|string|max:255',
            'client_name' => 'sometimes|string|max:255',
            'status' => 'sometimes|in:active,suspended,ended',
            'currency' => 'sometimes|in:KWD,SAR,QAR',
            'payment_type' => 'sometimes|in:per_order,hourly,fixed,hybrid',

            // Backwards compatibility
            'rate_per_order' => 'nullable|numeric|min:0',
            'fixed_monthly' => 'nullable|numeric|min:0',

            'default_order_commission' => 'nullable|numeric|min:0',
            'default_absence_divisor' => 'nullable|integer|min:1',
            'default_monthly_target' => 'nullable|integer|min:0',
            'default_daily_target' => 'nullable|integer|min:0',
            'required_vehicles_count' => 'nullable|integer|min:0',

            'expected_monthly_revenue' => 'nullable|numeric|min:0',
            'expected_monthly_expenses' => 'nullable|numeric|min:0',
            'target_profit_margin' => 'nullable|numeric|min:0|max:100',
            'expected_total_profit' => 'nullable|numeric|min:0',

            'default_required_valid_days' => 'nullable|integer|min:0',
            // Payroll prices every month per day against this. It was optional and blank on
            // 15 of 18 contracts, and a hardcoded 28 quietly stood in for it.
            // On update it is only demanded from a contract that never had one, so editing an
            // unrelated field on a contract that already states its days still works.
            'default_required_work_days' => [
                Rule::requiredIf(fn () => (int) $contract->default_required_work_days <= 0),
                'integer', 'min:1', 'max:31',
            ],

            'start_date' => 'sometimes|date',
            'end_date' => 'nullable|date',
            'is_active' => 'sometimes|boolean',
            'is_validity_enabled' => 'sometimes|boolean',
            'notes' => 'nullable|string|max:1000',

            // New Pricing Rules & Vehicle Types
            'vehicle_type_id' => 'nullable|exists_in_company:vehicle_types,id',
            // Demanded only from a contract that does not already state it, so editing an unrelated
            // field on a contract set up long ago still works — but a contract missing its billing
            // method has to gain one the first time anybody touches it.
            'client_payment_method' => [
                Rule::requiredIf(fn () => blank($contract->client_payment_method)),
                'string', 'in:fixed,zones,tiers,hybrid',
            ],
            'client_pricing_rules' => [
                Rule::requiredIf(fn () => ! is_array($contract->client_pricing_rules) || $contract->client_pricing_rules === []),
                'array',
                function ($attribute, $value, $fail) use ($request, $contract) {
                    // Keeta prices its own orders; its contract's vehicle types only set driver pay.
                    $keeta = $request->exists('keeta_settlement_from') ? $request->filled('keeta_settlement_from') : $contract->keeta_settlement_from !== null;
                    $talabat = $request->exists('talabat_settlement_from') ? $request->filled('talabat_settlement_from') : $contract->talabat_settlement_from !== null;
                    if ($keeta || $talabat) {
                        return;
                    }
                    $method = $request->input('client_payment_method') ?? $contract->client_payment_method;
                    foreach ($this->pricingRuleProblems($value, $method, 'client') as $problem) {
                        $fail($problem);
                    }
                },
            ],
            'driver_payment_method' => [
                Rule::requiredIf(fn () => blank($contract->driver_payment_method)),
                'string',
                'in:fixed,zones,tiers,hybrid,zones_tiers,tiered_zones',
                function ($attribute, $value, $fail) use ($request, $contract) {
                    $driverRules = $request->input('driver_pricing_rules') ?? $contract->driver_pricing_rules;
                    $clientRules = $request->input('client_pricing_rules') ?? $contract->client_pricing_rules;
                    $clientMethod = $request->input('client_payment_method') ?? $contract->client_payment_method;
                    foreach ($this->zoneWithoutClientMap($driverRules, $clientRules, $value, $clientMethod) as $problem) {
                        $fail($problem);
                    }
                },
            ],
            'driver_pricing_rules' => [
                Rule::requiredIf(fn () => ! is_array($contract->driver_pricing_rules) || $contract->driver_pricing_rules === []),
                'array',
                function ($attribute, $value, $fail) use ($request, $contract) {
                    $method = $request->input('driver_payment_method') ?? $contract->driver_payment_method;
                    foreach ($this->pricingRuleProblems($value, $method, 'driver') as $problem) {
                        $fail($problem);
                    }
                },
            ],
            'capacity_target' => 'nullable|integer|min:0',
            'capacity_pricing_rules' => 'nullable|array',
            // «كشف كيتا الشهري» from this month; null returns every month to the price list below.
            'keeta_settlement_from' => 'nullable|date',
        ] + self::KEETA_PAY_RULES + self::TALABAT_RULES, self::KEETA_PAY_MESSAGES);
        $keetaFrom = $this->keetaMonth($validated);
        $keetaPay = $this->keetaPay($validated);
        [$talabatFrom, $talabatRates] = $this->talabatSettings($validated);
        unset($validated['keeta_settlement_from'], $validated['keeta_pay_rules'], $validated['talabat_settlement_from'], $validated['talabat_rates']);

        if (isset($validated['rate_per_order']) && ! isset($validated['default_order_commission'])) {
            $validated['default_order_commission'] = $validated['rate_per_order'];
        }

        // Changing a vehicle type's payment method orphans every log recorded under the old one:
        // switching a contract from `zones` to `zones_tiers` left 962 orders with no zone, and so
        // with no price, and nothing said so. The switch is still allowed - it is no longer silent.
        // `dry_run` lets the UI ask what a change would cost before committing to it.
        $pricingImpact = $this->driverPricingChangeImpact($contract, $validated['driver_pricing_rules'] ?? null);

        if ($request->boolean('dry_run')) {
            return response()->json([
                'dry_run' => true,
                'pricing_change_impact' => $pricingImpact,
            ]);
        }

        $contract->update($validated);
        if ($keetaFrom !== false) {
            $contract->forceFill(['keeta_settlement_from' => $keetaFrom])->saveQuietly();
        }
        if ($keetaPay !== false) {
            $contract->forceFill(['keeta_pay_rules' => $keetaPay])->saveQuietly();
        }
        if ($keetaFrom !== false || $keetaPay !== false) {
            KeetaRevenueService::forget();
        }
        $this->saveTalabat($contract, $talabatFrom, $talabatRates);

        return response()->json(
            $contract->fresh()->toArray() + ['pricing_change_impact' => $pricingImpact]
        );
    }

    /**
     * The first day of the month Keeta's statement starts billing from, null to stop it, or false
     * when the request did not mention it at all and the contract keeps what it has.
     *
     * @param  array<string, mixed>  $validated
     */
    /**
     * Keeta drivers paid by their Keeta level (KeetaDriverPayService); null pays them the ordinary way.
     *
     * @var array<string, string>
     */
    /**
     * A price per order is a fraction of a dinar. «600» typed for 0.600 once turned a B rider's
     * 474 orders into 284,400 KWD (client, 2026-11-16); anything above 5 is refused, saying why.
     */
    private const KEETA_PAY_MESSAGES = [
        'keeta_pay_rules.tier_order_rates.*.max' => 'سعر الطلب لا يتجاوز 5 د.ك — هل تقصد 0.600 بدل 600؟ اكتب السعر بالدينار.',
        'keeta_pay_rules.per_order_rate.max' => 'سعر الطلب لا يتجاوز 5 د.ك — هل تقصد 0.350 بدل 350؟ اكتب السعر بالدينار.',
    ];

    private const KEETA_PAY_RULES = [
        'keeta_pay_rules' => 'nullable|array',
        'keeta_pay_rules.enabled' => 'boolean',
        // The figures kept for the drivers given the personal exception «حسب مستوى كيتا» only.
        'keeta_pay_rules.per_driver' => 'boolean',
        'keeta_pay_rules.tier_salaries' => 'array',
        'keeta_pay_rules.tier_salaries.*' => 'numeric|min:0',
        'keeta_pay_rules.target' => 'integer|min:0',
        'keeta_pay_rules.surplus_rate' => 'numeric|min:0',
        'keeta_pay_rules.deficit_rate' => 'numeric|min:0',
        'keeta_pay_rules.min_orders' => 'integer|min:0',
        'keeta_pay_rules.max_invalid_days' => 'numeric|min:0|max:31',
        'keeta_pay_rules.per_order_rate' => 'numeric|min:0|max:5',
        'keeta_pay_rules.achievements' => 'array',
        'keeta_pay_rules.achievements.*.orders' => 'integer|min:1',
        'keeta_pay_rules.achievements.*.amount' => 'numeric|min:0',
        'keeta_pay_rules.tier_incentives' => 'array',
        'keeta_pay_rules.tier_incentives.*' => 'numeric|min:0',
        'keeta_pay_rules.tier_order_rates' => 'array',
        'keeta_pay_rules.tier_order_rates.*' => 'nullable|numeric|min:0|max:5',
    ];

    /**
     * The Keeta pay rules to store, null to pay the drivers the ordinary way again, or false when
     * the request did not mention them.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>|false|null
     */
    private function keetaPay(array $validated): array|false|null
    {
        if (! array_key_exists('keeta_pay_rules', $validated)) {
            return false;
        }
        $rules = $validated['keeta_pay_rules'];
        if (! is_array($rules) || (empty($rules['enabled']) && empty($rules['per_driver']))) {
            return null;
        }

        $number = fn ($v) => round((float) $v, 3);
        // Every driver by his level, or only those given the personal exception (client, 2026-11).
        $stored = empty($rules['enabled']) ? ['enabled' => false, 'per_driver' => true] : ['enabled' => true];
        foreach (['target', 'min_orders'] as $key) {
            if (isset($rules[$key])) {
                $stored[$key] = (int) $rules[$key];
            }
        }
        foreach (['surplus_rate', 'deficit_rate', 'per_order_rate', 'max_invalid_days'] as $key) {
            if (isset($rules[$key])) {
                $stored[$key] = $number($rules[$key]);
            }
        }
        foreach (['tier_salaries', 'tier_incentives'] as $key) {
            if (isset($rules[$key]) && is_array($rules[$key])) {
                $stored[$key] = array_map($number, array_filter($rules[$key], fn ($v) => $v !== null && $v !== ''));
            }
        }
        // A level priced per order: blank or zero leaves that level on salary + target.
        if (isset($rules['tier_order_rates']) && is_array($rules['tier_order_rates'])) {
            $stored['tier_order_rates'] = array_map($number, array_filter(
                array_intersect_key($rules['tier_order_rates'], array_flip(['S', 'A', 'B', 'C', 'D'])),
                fn ($v) => $v !== null && $v !== '' && (float) $v > 0
            ));
        }
        if (isset($rules['achievements']) && is_array($rules['achievements'])) {
            $stored['achievements'] = collect($rules['achievements'])
                ->filter(fn ($step) => ! empty($step['orders']))
                ->map(fn ($step) => ['orders' => (int) $step['orders'], 'amount' => $number($step['amount'] ?? 0)])
                ->sortBy('orders')->values()->all();
        }

        return $stored;
    }

    /**
     * «كشف طلبات الشهري»: the month Talabat's statement bills from (null stops it), and its rate
     * periods — each from a date, a pickup and a drop-off price per vehicle (null: Talabat's own sheet).
     */
    private const TALABAT_RULES = [
        'talabat_settlement_from' => 'nullable|date',
        'talabat_rates' => 'nullable|array|max:24',
        'talabat_rates.*.from' => 'required|date',
        'talabat_rates.*.car_pickup' => 'required|numeric|min:0|max:100',
        'talabat_rates.*.car_dropoff' => 'required|numeric|min:0|max:100',
        'talabat_rates.*.bike_pickup' => 'required|numeric|min:0|max:100',
        'talabat_rates.*.bike_dropoff' => 'required|numeric|min:0|max:100',
    ];

    /**
     * What the form sent of the Talabat settings: false for a field it left out, so an edit that does
     * not touch Talabat leaves it as it was.
     *
     * @return array{0: string|false|null, 1: array<int, array<string, mixed>>|false|null}
     */
    private function talabatSettings(array $validated): array
    {
        $from = ! array_key_exists('talabat_settlement_from', $validated) ? false
            : ($validated['talabat_settlement_from'] === null ? null : Carbon::parse($validated['talabat_settlement_from'])->startOfMonth()->toDateString());
        $rates = ! array_key_exists('talabat_rates', $validated) ? false
            : ($validated['talabat_rates'] === null || $validated['talabat_rates'] === [] ? null : array_values(array_map(fn (array $r) => [
                'from' => Carbon::parse($r['from'])->toDateString(),
                'car_pickup' => round((float) $r['car_pickup'], 3),
                'car_dropoff' => round((float) $r['car_dropoff'], 3),
                'bike_pickup' => round((float) $r['bike_pickup'], 3),
                'bike_dropoff' => round((float) $r['bike_dropoff'], 3),
            ], $validated['talabat_rates'])));

        return [$from, $rates];
    }

    private function saveTalabat(Contract $contract, string|false|null $from, array|false|null $rates): void
    {
        if ($from === false && $rates === false) {
            return;
        }
        $changes = [];
        if ($from !== false) {
            $changes['talabat_settlement_from'] = $from;
        }
        if ($rates !== false) {
            $changes['talabat_rates'] = $rates;
        }
        $contract->forceFill($changes)->saveQuietly();
        TalabatRevenueService::forget();
    }

    private function keetaMonth(array $validated): string|false|null
    {
        if (! array_key_exists('keeta_settlement_from', $validated)) {
            return false;
        }

        return $validated['keeta_settlement_from'] === null
            ? null
            : Carbon::parse($validated['keeta_settlement_from'])->startOfMonth()->toDateString();
    }

    /**
     * What a change of driver payment method would do to logs already recorded.
     *
     * Zone-priced methods need `daily_logs.zone` (or a zone_orders map in notes); a log written
     * under a method with no notion of zones carries neither, so once the method changes those
     * orders match no zone rule and are worth nothing.
     *
     * @param  array<int|string, mixed>|null  $newRules
     * @return array<int, array<string, mixed>>
     */
    /**
     * A pricing rule has to say how it bills and carry the figures that method needs.
     *
     * Payroll and revenue both read the method out of each vehicle type's own rule, and a rule that
     * omitted it used to be read as «zones» by default: a rule stating a perfectly good monthly
     * amount was priced by zones it had none of, billed nothing, and said nothing about why. The
     * contract's own payment-method column is not what either engine reads, so a column saying
     * «fixed» over rules saying «zones» produced a screen and a figure that disagreed.
     *
     * @param  mixed  $rules
     * @return array<int, string> one message per problem found, empty when the rules are usable
     */
    /**
     * Zones are the client's own map, so a driver priced by zone has to be priced against a map the
     * contract actually draws — but that is a question PER VEHICLE TYPE, not per contract. Asking it
     * of the contract's summary column refused a contract whose سيكل is paid a fixed salary and
     * whose صالون is paid by zone, because the summary could only name one of them.
     *
     * With no per-type rules to read, the two summary columns are the only statement the request
     * makes, so they are what is judged.
     *
     * @param  mixed  $driverRules
     * @param  mixed  $clientRules
     * @return array<int, string>
     */
    private function zoneWithoutClientMap($driverRules, $clientRules, ?string $driverMethod = null, ?string $clientMethod = null): array
    {
        $zoneBased = ['zones', 'zone', 'zones_tiers', 'tiered_zones'];

        if (! is_array($driverRules)) {
            if (in_array($driverMethod, $zoneBased, true) && $clientMethod !== 'zones') {
                return ["طريقة دفع السائق «{$driverMethod}» تعتمد على الفئات، ولا يمكن ذلك ما لم تكن طريقة دفع العميل هي الفئات."];
            }

            return [];
        }

        $problems = [];

        foreach ($driverRules as $vehicleType => $rule) {
            $method = is_array($rule) ? ($rule['payment_method'] ?? null) : null;
            if (! in_array($method, $zoneBased, true)) {
                continue;
            }

            $clientMethod = is_array($clientRules) && is_array($clientRules[$vehicleType] ?? null)
                ? ($clientRules[$vehicleType]['payment_method'] ?? null)
                : null;

            if ($clientMethod !== 'zones') {
                $problems[] = "نوع المركبة {$vehicleType}: طريقة دفع السائق «{$method}» تعتمد على الفئات، "
                    .'ولا يمكن ذلك ما لم تكن طريقة دفع العميل لنفس نوع المركبة هي الفئات.';
            }
        }

        return $problems;
    }

    private function pricingRuleProblems($rules, ?string $declaredMethod, string $side): array
    {
        $label = $side === 'client' ? 'العميل' : 'السائق';

        if (! is_array($rules) || $rules === []) {
            return ["لا توجد قواعد تسعير {$label} — لا يمكن احتساب المستحقات بدونها."];
        }

        $problems = [];

        // The column is the fallback for a vehicle type with no rule of its own, so it has to name
        // something the contract really does — but NOT the same thing for every type. A contract
        // legitimately pays its سيكل a fixed salary and its صالون by zone, and demanding one method
        // across both is what made عقد الدوائية unsaveable. What is still refused is a column that
        // matches nothing: «fixed» written over rules that all say «zones» is a contract disagreeing
        // with itself, and the money follows the rules while the screen shows the column.
        $declared = $declaredMethod !== null && $declaredMethod !== '' ? $declaredMethod : null;
        if ($declared !== null) {
            $used = collect($rules)
                ->map(fn ($rule) => is_array($rule) ? ($rule['payment_method'] ?? null) : null)
                ->filter()
                ->unique();

            if ($used->isNotEmpty() && ! $used->contains($declared)) {
                $problems[] = "تسعير {$label}: طريقة الدفع المحددة للعقد «{$declared}» لا تستخدمها أي قاعدة "
                    .'— القواعد تقول: '.$used->implode('، ').'.';
            }
        }

        // A rule is keyed by one of the company's own vehicle types. The contract screen used to
        // offer the first company's ids (1–3) to every company, and a rule on a type none of the
        // company's vehicles carry prices nothing: every order stayed unbilled and unpaid.
        VehicleType::ensureDefaults($this->currentCompanyId());
        $ownTypes = VehicleType::query()->pluck('id')->map(fn ($id) => (string) $id)->all();

        foreach ($rules as $vehicleType => $rule) {
            $where = "تسعير {$label}، نوع المركبة {$vehicleType}";

            if (! in_array((string) $vehicleType, $ownTypes, true)) {
                $problems[] = "{$where}: نوع المركبة هذا غير موجود في شركتك — اختر من أنواع مركبات الشركة.";

                continue;
            }

            if (! is_array($rule)) {
                $problems[] = "{$where}: القاعدة غير صالحة.";

                continue;
            }

            $method = $rule['payment_method'] ?? null;
            if ($method === null || $method === '') {
                $problems[] = "{$where}: لم تُحدَّد طريقة الاحتساب.";

                continue;
            }

            $problems = array_merge($problems, $this->methodDataProblems($method, $rule, $where));
        }

        return $problems;
    }

    /**
     * @param  array<string, mixed>  $rule
     * @return array<int, string>
     */
    private function methodDataProblems(string $method, array $rule, string $where): array
    {
        $positive = fn ($v) => is_numeric($v) && (float) $v > 0;

        if ($method === 'fixed' || $method === 'hybrid') {
            $amountKey = $method === 'hybrid' && array_key_exists('hybrid_fixed', $rule) ? 'hybrid_fixed' : 'fixed_amount';
            if (! $positive($rule[$amountKey] ?? null)) {
                return ["{$where}: المبلغ الشهري مطلوب ويجب أن يكون أكبر من صفر."];
            }

            // The hybrid half that is paid per order still has to be priced.
            if ($method === 'hybrid' && array_key_exists('hybrid_tiers', $rule)) {
                return $this->bandProblems($rule['hybrid_tiers'], $where);
            }

            return [];
        }

        if ($method === 'tiers') {
            return $this->bandProblems($rule['tiers'] ?? null, $where);
        }

        if ($method === 'tiered_zones') {
            return $this->tieredZoneProblems($rule['tiered_zones'] ?? null, $where);
        }

        if ($method === 'zones' || $method === 'zones_tiers') {
            $zones = $rule[$method === 'zones' ? 'zones' : 'zones_tiers'] ?? null;
            if (! is_array($zones) || $zones === []) {
                return ["{$where}: لم تُحدَّد أي فئة."];
            }

            $problems = [];
            foreach ($zones as $zone) {
                if (! is_array($zone)) {
                    $problems[] = "{$where}: فئة غير صالحة.";

                    continue;
                }
                $name = $zone['name'] ?? $zone['id'] ?? '؟';
                if ($method === 'zones') {
                    if (! $positive($zone['price'] ?? $zone['rate'] ?? null)) {
                        $problems[] = "{$where}: الفئة ({$name}) بلا سعر.";
                    }
                } else {
                    $problems = array_merge($problems, $this->bandProblems($zone['tiers'] ?? null, "{$where}، الفئة ({$name})"));
                }
            }

            return $problems;
        }

        return ["{$where}: طريقة احتساب غير معروفة ({$method})."];
    }

    /**
     * @param  mixed  $bands
     * @return array<int, string>
     */
    /**
     * A tiered_zones table is a band per row with a price per zone across it. A band priced
     * nowhere pays that whole month nothing, which is the failure this stops before it is saved.
     *
     * @return array<int, string>
     */
    private function tieredZoneProblems($tiers, string $where): array
    {
        if (! is_array($tiers) || $tiers === []) {
            return ["{$where}: لم تُحدَّد أي شريحة."];
        }

        foreach ($tiers as $tier) {
            if (! is_array($tier)) {
                return ["{$where}: شريحة غير صالحة."];
            }
            if (! is_numeric($tier['min'] ?? null)) {
                return ["{$where}: شريحة بلا بداية."];
            }
            $priced = array_filter(
                (array) ($tier['prices'] ?? []),
                fn ($price) => is_numeric($price) && (float) $price > 0
            );
            if ($priced === []) {
                return ["{$where}: شريحة بلا سعر لأي فئة."];
            }
        }

        return [];
    }

    private function bandProblems($bands, string $where): array
    {
        if (! is_array($bands) || $bands === []) {
            return ["{$where}: لم تُحدَّد أي شريحة."];
        }

        foreach ($bands as $band) {
            if (! is_array($band) || ! is_numeric($band['price'] ?? null) || (float) $band['price'] <= 0) {
                return ["{$where}: شريحة بلا سعر."];
            }
        }

        return [];
    }

    private function driverPricingChangeImpact(Contract $contract, $newRules): array
    {
        if (! is_array($newRules)) {
            return [];
        }

        $oldRules = is_array($contract->driver_pricing_rules) ? $contract->driver_pricing_rules : [];
        $zoneBased = ['zones', 'zone', 'zones_tiers', 'tiered_zones'];
        $impact = [];

        foreach ($newRules as $vtId => $rule) {
            $newMethod = is_array($rule) ? ($rule['payment_method'] ?? null) : null;
            $oldMethod = $oldRules[$vtId]['payment_method'] ?? null;
            if (! $newMethod || $newMethod === $oldMethod) {
                continue;
            }

            $entry = [
                'vehicle_type_id' => (int) $vtId,
                'from' => $oldMethod,
                'to' => $newMethod,
                'logs_left_unpriced' => 0,
                'orders_left_unpriced' => 0,
            ];

            if (in_array($newMethod, $zoneBased, true) && ! in_array($oldMethod, $zoneBased, true)) {
                $unzoned = DailyLog::withoutGlobalScopes()
                    ->whereNull('deleted_at')
                    ->where('contract_id', $contract->id)
                    ->where('orders_count', '>', 0)
                    ->where(function ($q) {
                        $q->whereNull('zone')->orWhere('zone', '');
                    })
                    ->where(function ($q) {
                        $q->whereNull('notes')->orWhere('notes', 'not like', '%zone_orders%');
                    })
                    ->get(['id', 'orders_count']);

                $entry['logs_left_unpriced'] = $unzoned->count();
                $entry['orders_left_unpriced'] = (int) $unzoned->sum('orders_count');
            }

            $impact[] = $entry;
        }

        return $impact;
    }

    public function deletionCheck(Contract $contract): JsonResponse
    {
        $blocks = $contract->getDeletionBlocks();

        return response()->json([
            'is_deletable' => empty($blocks),
            'blocks' => $blocks,
        ]);
    }

    public function destroy(Request $request, Contract $contract): JsonResponse
    {
        if (! $request->user()->can('contracts.delete')) {
            return response()->json(['message' => 'غير مصرح لك بحذف العقود.'], 403);
        }

        $blocks = $contract->getDeletionBlocks();
        if (! empty($blocks)) {
            return response()->json([
                'message' => 'لا يمكن حذف العقد لوجود ارتباطات نشطة أو قيود تشغيلية.',
                'errors' => $blocks,
            ], 422);
        }

        $contract->delete();

        return response()->json(['message' => 'Contract deleted.']);
    }
}
