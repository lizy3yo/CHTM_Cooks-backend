<?php

namespace App\Services;

use App\Models\DeletedInventoryCategory;
use App\Models\DeletedInventoryItem;
use App\Models\InventoryItem;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Deleted items and categories stay in the recycle bin for 30 days (their
 * `scheduled_deletion`), then this removes them for good. Runs daily.
 */
class InventoryPurge
{
    /** @return array{items:int, categories:int} */
    public static function run(?Carbon $now = null): array
    {
        $now ??= Carbon::now();
        $items = 0;
        $categories = 0;

        foreach (DeletedInventoryItem::where('scheduled_deletion', '<=', $now)->get() as $doc) {
            try {
                $item = InventoryItem::withTrashed()->find($doc->original_id);
                // Only purge an item that is still deleted (not restored since).
                if ($item && $item->trashed()) {
                    if ($item->picture) {
                        try {
                            StorageService::deleteByUrl($item->picture, 'inventory');
                        } catch (\Throwable $e) {
                            Log::warning("Purge: could not delete picture of item {$item->id}: {$e->getMessage()}");
                        }
                    }
                    $item->forceDelete();
                }
                $doc->delete();
                $items++;
            } catch (\Throwable $e) {
                // Something still points at it; leave it for the next run.
                Log::warning("Purge: item {$doc->original_id} kept: {$e->getMessage()}");
            }
        }

        foreach (DeletedInventoryCategory::where('scheduled_deletion', '<=', $now)->get() as $doc) {
            $doc->delete();
            $categories++;
        }

        return ['items' => $items, 'categories' => $categories];
    }
}
