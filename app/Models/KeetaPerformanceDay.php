<?php

namespace App\Models;

use App\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/**
 * One courier's day in Keeta's daily report: his shifts and online time, his orders, rejections,
 * cancellations and lateness, as Keeta counted them. For reading only — the daily log, pay and
 * revenue never look here. See KeetaPerformanceService for how a courier is linked to our driver.
 */
class KeetaPerformanceDay extends Model
{
    use BelongsToCompany;

    /** Every column the import writes, in the order of the table. */
    public const FIELDS = [
        'courier_name', 'partner', 'vehicle_type', 'on_shift', 'valid_day', 'online_minutes', 'valid_online_minutes',
        'accepted', 'arrived', 'delivered', 'large_delivered', 'cancelled', 'cancelled_by_courier', 'rejected',
        'rejected_by_courier', 'rejected_auto', 'delivered_rate', 'on_time_rate', 'avg_delivery_minutes', 'over_55_rate',
        'overdue', 'severely_overdue', 'shifts', 'shifts_scheduled', 'shifts_missed', 'short_minutes',
    ];

    protected $fillable = ['company_id', 'courier_id', 'work_date', ...self::FIELDS, 'imported_by'];

    protected $casts = [
        'work_date' => 'date:Y-m-d',
        'on_shift' => 'boolean',
        'valid_day' => 'boolean',
        'online_minutes' => 'float',
        'valid_online_minutes' => 'float',
        'accepted' => 'integer',
        'arrived' => 'integer',
        'delivered' => 'integer',
        'large_delivered' => 'integer',
        'cancelled' => 'integer',
        'cancelled_by_courier' => 'integer',
        'rejected' => 'integer',
        'rejected_by_courier' => 'integer',
        'rejected_auto' => 'integer',
        'delivered_rate' => 'float',
        'on_time_rate' => 'float',
        'avg_delivery_minutes' => 'float',
        'over_55_rate' => 'float',
        'overdue' => 'integer',
        'severely_overdue' => 'integer',
        'shifts' => 'array',
        'shifts_scheduled' => 'integer',
        'shifts_missed' => 'integer',
        'short_minutes' => 'float',
    ];
}
