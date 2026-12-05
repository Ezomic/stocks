<?php

declare(strict_types=1);

use App\Actions\EvaluateRulesAction;
use App\Models\Order;
use App\Models\Position;
use App\Models\PriceSnapshot;
use App\Models\Rule;
use App\Models\WatchlistItem;
use App\Services\MarketHours;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\IbkrFakeResponses;

beforeEach(function (): void {
    Http::preventStrayRequests();
    fakeIbkrAuth();
    Http::fake(['*' => Http::response(IbkrFakeResponses::orderPlaced(), 200)]);
    $this->mock(MarketHours::class)->shouldReceive('isOpen')->andReturn(true);

    $this->held = Position::factory()->create([
        'symbol' => 'SHEL',
        'currency' => 'GBP',
        'avg_buy_price' => '25.00',
        'quantity' => '100',
        'ibkr_con_id' => '11111',
        'created_at' => now()->subDay(),
    ]);

    $this->watched = WatchlistItem::create([
        'symbol' => 'SHEL', 'ibkr_con_id' => '22222', 'currency' => 'USD', 'market' => 'STK',
    ]);
});

function sharedTickerSnapshot(string $conid, string $price, string $currency, int $minutesAgo = 0): void
{
    PriceSnapshot::create([
        'symbol' => 'SHEL',
        'ibkr_con_id' => $conid,
        'price' => $price,
        'currency' => $currency,
        'source' => 'ibkr',
        'fetched_at' => now()->subMinutes($minutesAgo),
    ]);
}

it('reads the latest price of the held contract, not the listing synced last', function (): void {
    sharedTickerSnapshot('11111', '26.00', 'GBP');
    sharedTickerSnapshot('22222', '70.00', 'USD');

    expect((float) PriceSnapshot::latestFor('11111')->price)->toBe(26.0)
        ->and((float) $this->held->latestSnapshot->price)->toBe(26.0)
        ->and((float) $this->watched->latestSnapshot->price)->toBe(70.0);
});

it('does not fire a rule off the other listing price', function (): void {
    Rule::factory()->create([
        'position_id' => $this->held->id,
        'take_profit_pct' => '10.00',
        'stop_loss_pct' => '10.00',
        'is_active' => true,
        'cooldown_minutes' => 60,
    ]);

    sharedTickerSnapshot('11111', '26.00', 'GBP');
    sharedTickerSnapshot('22222', '70.00', 'USD');

    app(EvaluateRulesAction::class)->handle();

    expect(Order::count())->toBe(0)
        ->and($this->held->fresh()->last_triggered_at)->toBeNull();
});

it('takes the trailing peak from the held contract only', function (): void {
    sharedTickerSnapshot('11111', '30.00', 'GBP', 30);
    sharedTickerSnapshot('22222', '70.00', 'USD', 20);
    sharedTickerSnapshot('11111', '28.00', 'GBP');

    expect(PriceSnapshot::peakFor('11111', $this->held->enteredAt()))->toBe(30.0)
        ->and(PriceSnapshot::peakFor('22222'))->toBe(70.0);
});

it('matches nothing for a missing conid, even when unattributed rows exist', function (): void {
    DB::table('price_snapshots')->insert([
        'symbol' => 'SHEL',
        'ibkr_con_id' => null,
        'price' => '70.00',
        'currency' => 'USD',
        'source' => 'ibkr',
        'fetched_at' => now(),
    ]);

    expect(PriceSnapshot::latestFor(null))->toBeNull()
        ->and(PriceSnapshot::latestFor(''))->toBeNull()
        ->and(PriceSnapshot::peakFor(null))->toBeNull()
        ->and(PriceSnapshot::peakFor(''))->toBeNull();
});

it('backfills only symbols that belong to exactly one contract', function (): void {
    Position::factory()->create(['symbol' => 'AAPL', 'ibkr_con_id' => '265598']);

    foreach (['AAPL', 'SHEL'] as $symbol) {
        DB::table('price_snapshots')->insert([
            'symbol' => $symbol,
            'ibkr_con_id' => null,
            'price' => '10.00',
            'currency' => 'USD',
            'source' => 'ibkr',
            'fetched_at' => now(),
        ]);
    }

    /** @var Migration $migration */
    $migration = require database_path('migrations/2026_12_04_120000_add_ibkr_con_id_to_price_snapshots.php');
    (fn () => $this->backfill())->call($migration);

    expect(DB::table('price_snapshots')->where('symbol', 'AAPL')->value('ibkr_con_id'))->toBe('265598')
        ->and(DB::table('price_snapshots')->where('symbol', 'SHEL')->value('ibkr_con_id'))->toBeNull();
});
