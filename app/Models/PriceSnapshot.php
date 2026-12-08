<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $symbol
 * @property string|null $ibkr_con_id
 * @property string $price
 * @property string $currency
 * @property string $source
 * @property Carbon $fetched_at
 */
#[Fillable([
    'symbol',
    'ibkr_con_id',
    'price',
    'currency',
    'source',
    'fetched_at',
])]
class PriceSnapshot extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'price' => 'decimal:4',
            'fetched_at' => 'datetime',
        ];
    }

    /**
     * Keyed by contract, not ticker: one ticker can name several listings at very different
     * prices. A missing conid matches nothing, because where(column, null) would otherwise
     * select every unattributed row.
     *
     * @param  Builder<$this>  $query
     */
    #[Scope]
    protected function forContract(Builder $query, ?string $conid): void
    {
        if ($conid === null || $conid === '') {
            $query->whereIn('ibkr_con_id', []);

            return;
        }

        $query->where('ibkr_con_id', $conid);
    }

    public static function latestFor(?string $conid): ?self
    {
        return self::query()->forContract($conid)
            ->orderByDesc('fetched_at')
            ->first();
    }

    /**
     * The highest price on record for a contract since a given moment. Snapshots are pruned,
     * so this is never older than the retention window. Callers show the window alongside the
     * number so the difference is visible rather than assumed.
     */
    public static function peakFor(?string $conid, ?CarbonInterface $since = null): ?float
    {
        $peak = self::query()->forContract($conid)
            ->when($since, fn ($query) => $query->where('fetched_at', '>=', $since))
            ->max('price');

        return is_numeric($peak) ? (float) $peak : null;
    }

    public static function earliestFor(?string $conid, ?CarbonInterface $since = null): ?Carbon
    {
        $earliest = self::query()->forContract($conid)
            ->when($since, fn ($query) => $query->where('fetched_at', '>=', $since))
            ->min('fetched_at');

        return is_string($earliest) ? Carbon::parse($earliest) : null;
    }

    public function isStale(): bool
    {
        return $this->fetched_at->isBefore(Carbon::now()->subMinutes(self::maxAgeMinutes()));
    }

    public static function maxAgeMinutes(): int
    {
        $minutes = config('ibkr.max_price_age_minutes');

        return is_numeric($minutes) ? (int) $minutes : 5;
    }

    public static function retentionDays(): int
    {
        $days = config('ibkr.snapshot_retention_days');

        return is_numeric($days) ? (int) $days : 30;
    }
}
