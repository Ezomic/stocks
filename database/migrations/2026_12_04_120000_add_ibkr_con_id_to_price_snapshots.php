<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('price_snapshots', function (Blueprint $table) {
            $table->string('ibkr_con_id')->nullable()->after('symbol');
            $table->index(['ibkr_con_id', 'fetched_at']);
        });

        $this->backfill();
    }

    public function down(): void
    {
        Schema::table('price_snapshots', function (Blueprint $table) {
            $table->dropIndex(['ibkr_con_id', 'fetched_at']);
            $table->dropColumn('ibkr_con_id');
        });
    }

    /**
     * History is only attributed where a symbol belongs to exactly one contract. A shared
     * symbol's rows are already an interleaved series, so they stay unattributed and age out
     * with the retention sweep rather than seed a trailing peak with another listing's price.
     */
    private function backfill(): void
    {
        $pairs = DB::table('positions')->whereNotNull('ibkr_con_id')->select('symbol', 'ibkr_con_id')
            ->union(DB::table('watchlist_items')->select('symbol', 'ibkr_con_id'))
            ->get()
            ->groupBy('symbol')
            ->map(fn ($rows) => $rows->pluck('ibkr_con_id')->map(fn ($id): string => (string) $id)->unique()->values())
            ->filter(fn ($conids): bool => $conids->count() === 1);

        foreach ($pairs as $symbol => $conids) {
            DB::table('price_snapshots')
                ->where('symbol', $symbol)
                ->whereNull('ibkr_con_id')
                ->update(['ibkr_con_id' => $conids->first()]);
        }
    }
};
