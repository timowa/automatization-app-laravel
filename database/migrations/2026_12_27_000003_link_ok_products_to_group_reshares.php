<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $unfinished = ['waiting', 'pending', 'queued', 'failed'];

        DB::table('publication_tasks as product')
            ->join('publication_tasks as reshare', function (JoinClause $join): void {
                $join->on('reshare.publication_id', '=', 'product.publication_id')
                    ->on('reshare.destination', '=', 'product.destination')
                    ->where('reshare.type', 'ok_repost');
            })
            ->where('product.type', 'ok_product')
            ->whereIn('product.status', $unfinished)
            ->whereNull('product.dependent_task_id')
            ->select('product.id', 'reshare.id as reshare_id')
            ->eachById(function (object $product) use ($unfinished): void {
                DB::table('publication_tasks')->where('id', $product->id)
                    ->whereIn('status', $unfinished)->whereNull('dependent_task_id')
                    ->update(['dependent_task_id' => $product->reshare_id]);
            }, 100, 'product.id', 'id');
    }

    public function down(): void
    {
        // Preserve the dependencies of tasks that may have already resumed.
    }
};
