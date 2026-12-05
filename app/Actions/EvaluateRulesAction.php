<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Order;
use App\Models\Position;
use App\Models\PriceSnapshot;
use App\Models\Rule;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\ThresholdCrossed;
use App\Services\IbkrAuthService;
use App\Services\MarketHours;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

class EvaluateRulesAction
{
    public const LOCK = 'evaluate-rules';

    public function __construct(
        private readonly PlaceOrderAction $placeOrder,
        private readonly IbkrAuthService $auth,
        private readonly MarketHours $marketHours,
    ) {}

    /**
     * An alert rule shares the thresholds and the cooldown with a trading rule, so the two
     * cannot disagree about when a level was crossed. Only the outcome differs.
     */
    private function alert(Position $position, Rule $rule, string $threshold, float $price): void
    {
        Log::info('Threshold crossed on an alert-only rule', [
            'symbol' => $position->symbol,
            'threshold' => $threshold,
            'price' => $price,
        ]);

        try {
            Notification::send(User::all(), new ThresholdCrossed($position, $rule, $threshold, $price));
        } catch (\Throwable $e) {
            Log::warning('Threshold alert could not be dispatched: '.$e->getMessage());
        }
    }

    /**
     * The scheduled command and the settings button both run through here, so one lock covers
     * both. withoutOverlapping() on the schedule only serialises scheduler runs, and two runs at
     * once would each see no open order for a position and both sell it. The expiry only
     * matters if a run dies holding the lock.
     *
     * Returns false when another run already holds the lock and nothing was evaluated.
     */
    public function handle(): bool
    {
        $lock = Cache::lock(self::LOCK, 600);

        if (! $lock->get()) {
            Log::info('Rule evaluation is already running. Skipping this run.');

            return false;
        }

        try {
            $this->evaluate();
        } finally {
            $lock->release();
        }

        return true;
    }

    private function evaluate(): void
    {
        if (! Setting::tradingEnabled()) {
            Log::info('Automated trading is paused. Skipping rule evaluation.');

            return;
        }

        // Price sync stops writing snapshots when the session drops, but the scheduler keeps
        // calling this every minute. Evaluating on without a session means trading on whatever
        // price happened to be captured before the stall.
        if (! $this->auth->isAuthenticated()) {
            return;
        }

        $globalRule = Rule::whereNull('position_id')->first();

        // An order that is placed but not yet reconciled has not reduced the position quantity
        // yet, so evaluating against it would sell the same holding twice. During a dry run a
        // simulated order stands in for the sale that would have closed the position, which
        // keeps the simulation honest about how often a rule really fires. Outside a dry run
        // those same records are only history and must not block anything.
        $blockingStatuses = Setting::dryRun()
            ? ['pending', 'placed', 'simulated']
            : ['pending', 'placed'];

        // An order kept from a deleted position has no position_id, and a single NULL in a
        // NOT IN list makes the whole comparison match nothing, which would stop the engine.
        $positionsWithOpenOrders = Order::whereIn('status', $blockingStatuses)
            ->whereNotNull('position_id')
            ->pluck('position_id')
            ->all();

        // No quantity filter here: a buy rule is precisely what applies to a position that
        // holds nothing. The sell path checks the quantity for itself.
        Position::forActiveAccount()
            ->with('rule')
            ->whereNotIn('id', $positionsWithOpenOrders)
            ->get()
            ->each(function (Position $position) use ($globalRule, $blockingStatuses) {
                $snapshot = PriceSnapshot::latestFor($position->symbol);

                if (! $snapshot || $snapshot->isStale()) {
                    return;
                }

                $rule = $position->activeRule($globalRule);

                if (! $rule || $rule->isInCooldown($position)) {
                    return;
                }

                // An order sent into a closed market does not execute, and until it is
                // reconciled it also blocks this position from being evaluated at all. An
                // alert has no such problem, so it is not gated on the venue being open. Hours
                // that could not be read count as closed: a market order is the wrong default.
                if (! $rule->alertsOnly() && $this->marketHours->isOpen($position) !== true) {
                    return;
                }

                // Shorts are accepted and displayed but never traded. Take-profit, stop-loss
                // and buy-back all mean something different when the position is negative, and
                // guessing at that with real money is worse than declining to act. This is a
                // decision, recorded in web/CLAUDE.md, not an accident of the quantity checks.
                if ($position->isShort()) {
                    return;
                }

                $price = (float) $snapshot->price;

                // A non-positive price is bad data, never a real quote. Acting on it would
                // read as a total loss and fire the stop-loss on every held position.
                if ($price <= 0) {
                    return;
                }
                $gainPct = $position->gainPct($price);

                $holdsSomething = (float) $position->quantity > 0;

                $takeProfitHit = $holdsSomething
                    && $rule->take_profit_pct !== null
                    && $gainPct >= (float) $rule->take_profit_pct;

                $stopLossPrice = $holdsSomething ? $rule->stopLossPrice(
                    $position,
                    $rule->isTrailing() ? PriceSnapshot::peakFor($position->symbol, $position->enteredAt()) : null
                ) : null;

                $stopLossHit = $stopLossPrice !== null && $price <= $stopLossPrice;

                $buyTriggerPrice = $rule->buys() ? $rule->buyTriggerPrice($position) : null;
                $buyHit = $buyTriggerPrice !== null && $price <= $buyTriggerPrice;

                if (! $takeProfitHit && ! $stopLossHit && ! $buyHit) {
                    return;
                }

                // The open-order list above was read before any gateway call in this run. Ask
                // again right before acting, so an order placed since then is never doubled.
                if ($position->orders()->whereIn('status', $blockingStatuses)->exists()) {
                    return;
                }

                // A sell and a buy cannot both be right at one price, and selling wins: getting
                // out of something is never made safer by adding to it first.
                if ($buyHit && ! $takeProfitHit && ! $stopLossHit) {
                    if ($rule->alertsOnly()) {
                        $this->alert($position, $rule, 'buy', $price);
                    } else {
                        $this->placeOrder->handle($position, 'buy', $rule, $rule->buyQuantity($position, $price));
                    }

                    $position->update(['last_triggered_at' => Carbon::now()]);

                    return;
                }

                if ($rule->alertsOnly()) {
                    $this->alert($position, $rule, $takeProfitHit ? 'take_profit' : 'stop_loss', $price);
                } else {
                    $this->placeOrder->handle($position, 'sell', $rule, $rule->sellQuantity($position));
                }

                $position->update(['last_triggered_at' => Carbon::now()]);
            });
    }
}
