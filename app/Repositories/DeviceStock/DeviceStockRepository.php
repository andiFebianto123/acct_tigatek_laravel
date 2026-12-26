<?php

namespace App\Repositories\DeviceStock;

use App\Models\Account;
use App\Models\DeliveryNote;
use App\Models\DeviceStock;
use App\Models\DeviceStockHistory;
use App\Models\DeviceStockMutation;
use App\Models\InvoiceClient;
use App\Models\PurchaseOrder;
use App\DTOs\DeviceStock\DeviceStockFilterData;
use Illuminate\Database\Eloquent\Builder;

class DeviceStockRepository
{
    /**
     * Get filtered data for stock list and export.
     */
    public function getFilteredData(DeviceStockFilterData $filters): Builder
    {
        $query = DeviceStock::with('category');

        if ($filters->category_id !== null && $filters->category_id !== '') {
            $query = $this->applyCategoryFilter($query, $filters->category_id);
        }

        return $this->applySearchFilters($query, $filters);
    }

    /**
     * Apply DataTables column search filters.
     */
    public function applySearchFilters(Builder $query, DeviceStockFilterData $filters): Builder
    {
        if (empty($filters->columnFilters)) {
            return $query;
        }

        // Map column indices matching datatable-origin columns configuration:
        // 0: row_number (skipped)
        // 1: name
        // 2: code
        // 3: category_name (relation: category.name)
        // 4: currency_code
        // 5: qty
        // 6: sell_price
        // 7: buy_price
        // 8: action (skipped)
        $filterMap = [
            1 => ['field' => 'name', 'type' => 'like'],
            2 => ['field' => 'code', 'type' => 'like'],
            3 => ['field' => 'name', 'type' => 'relation', 'relation' => 'category'],
            4 => ['field' => 'currency_code', 'type' => 'like'],
            5 => ['field' => 'qty', 'type' => 'like'],
            6 => ['field' => 'sell_price', 'type' => 'like'],
            7 => ['field' => 'buy_price', 'type' => 'like'],
        ];

        foreach ($filterMap as $index => $config) {
            $searchValue = $filters->getColumnFilter($index);

            if ($searchValue === null || $searchValue === '') {
                continue;
            }

            switch ($config['type']) {
                case 'like':
                    $query->where($config['field'], 'like', "%{$searchValue}%");
                    break;
                case 'relation':
                    $relation = $config['relation'];
                    $field = $config['field'];
                    $query->whereHas($relation, function ($q) use ($field, $searchValue) {
                        $q->where($field, 'like', "%{$searchValue}%");
                    });
                    break;
            }
        }

        return $query;
    }

    /**
     * Apply filter for category
     */
    public function applyCategoryFilter(Builder $query, $categoryId): Builder
    {
        if ($categoryId !== null && $categoryId !== '') {
            return $query->where('category_id', $categoryId);
        }

        return $query;
    }

    /**
     * Get all entries for export
     */
    public function getExportData($request): Builder
    {
        $filters = DeviceStockFilterData::fromRequest($request);
        return $this->getFilteredData($filters);
    }

    /**
     * Get accounts formatted for Select2 AJAX (code - name).
     */
    public function getSelect2Accounts(?string $search = null): array
    {
        $query = Account::select(['id', 'code', 'name']);

        if ($search !== null && trim($search) !== '') {
            $term = trim($search);
            $query->where(function ($q) use ($term) {
                $q->where('code', 'LIKE', "%{$term}%")
                    ->orWhere('name', 'LIKE', "%{$term}%");
            });
        }

        $dataset = $query->orderBy('code', 'ASC')->paginate(20);

        $results = [];
        foreach ($dataset as $item) {
            $results[] = [
                'id' => $item->id,
                'text' => $item->code_name,
            ];
        }

        return $results;
    }

    /**
     * Ambil ringkasan layer FIFO (device_stock_histories) dan riwayat mutasi (device_stock_mutations)
     * untuk 1 item barang persediaan.
     */
    public function getFifoSummary(int $deviceStockId): array
    {
        $stock = DeviceStock::with('category')->findOrFail($deviceStockId);

        // Layer FIFO urut dari yang paling lama masuk (ORDER BY id ASC)
        $layers = DeviceStockHistory::where('device_stock_id', $stock->id)
            ->orderBy('id', 'asc')
            ->get();

        $totalFifoQty = (int) $layers->sum('qty');
        $activeLayersCount = $layers->where('qty', '>', 0)->count();
        $totalFifoValueBase = (float) $layers->sum(function ($layer) {
            return (int) $layer->qty * (float) $layer->buy_price_base;
        });

        // Ambil 100 mutasi terbaru (kecuali mutasi HPP / InvoiceClient)
        $mutations = DeviceStockMutation::with('history')
            ->where('device_stock_id', $stock->id)
            ->where(function ($q) {
                $q->whereNull('reference_type')
                    ->orWhere('reference_type', '!=', InvoiceClient::class);
            })
            ->orderByDesc('id')
            ->limit(100)
            ->get();

        // Batch-load nomor referensi untuk menghindari N+1 query
        $poIds = $mutations->where('reference_type', PurchaseOrder::class)->pluck('reference_id')->filter()->unique()->all();
        $dnIds = $mutations->where('reference_type', DeliveryNote::class)->pluck('reference_id')->filter()->unique()->all();
        $invIds = $mutations->where('reference_type', InvoiceClient::class)->pluck('reference_id')->filter()->unique()->all();

        $poNumbers = !empty($poIds) ? PurchaseOrder::whereIn('id', $poIds)->pluck('po_number', 'id')->all() : [];
        $dnNumbers = !empty($dnIds) ? DeliveryNote::whereIn('id', $dnIds)->pluck('number', 'id')->all() : [];
        $invNumbers = !empty($invIds) ? InvoiceClient::whereIn('id', $invIds)->pluck('invoice_number', 'id')->all() : [];

        $formattedMutations = $mutations->map(function ($mutation) use ($stock, $poNumbers, $dnNumbers, $invNumbers) {
            $refLabel = '-';
            $channelKey = 'other';
            $channelBadgeClass = 'bg-secondary';

            if ($mutation->reference_type === PurchaseOrder::class) {
                $refLabel = 'PO #' . ($poNumbers[$mutation->reference_id] ?? $mutation->reference_id);
                $channelKey = 'po_in';
                $channelBadgeClass = 'bg-success';
            } elseif ($mutation->reference_type === DeliveryNote::class) {
                $refLabel = 'SJ #' . ($dnNumbers[$mutation->reference_id] ?? $mutation->reference_id);
                $channelKey = 'dn_physical';
                $channelBadgeClass = 'bg-warning text-dark';
            } elseif ($mutation->reference_type === InvoiceClient::class) {
                $refLabel = 'INV #' . ($invNumbers[$mutation->reference_id] ?? $mutation->reference_id);
                $channelKey = 'invoice_fifo';
                $channelBadgeClass = 'bg-primary';
            } elseif ($mutation->reference_type === DeviceStock::class) {
                $refLabel = $stock->code ?: ('#' . $stock->id);
                $channelKey = 'initial_stock';
                $channelBadgeClass = 'bg-info text-dark';
            }

            $buyPriceBase = $mutation->buy_price_base ?? $mutation->history?->buy_price_base;

            return [
                'id'                  => $mutation->id,
                'created_at'          => $mutation->created_at ? $mutation->created_at->format('d/m/Y H:i') : '-',
                'type'                => $mutation->type,
                'channel_key'         => $channelKey,
                'channel_badge_class' => $channelBadgeClass,
                'reference_label'     => $refLabel,
                'layer_id'            => $mutation->device_stock_history_id,
                'qty_before'          => (int) $mutation->qty_before,
                'qty_change'          => (int) $mutation->qty_change,
                'qty_after'           => (int) $mutation->qty_after,
                'buy_price_base'      => $buyPriceBase !== null ? (float) $buyPriceBase : null,
                'note'                => $mutation->note ?? '-',
            ];
        })->all();

        return [
            'stock'                => $stock,
            'layers'               => $layers,
            'mutations'            => $formattedMutations,
            'physical_qty'         => (int) $stock->qty,
            'total_fifo_qty'       => $totalFifoQty,
            'active_layers_count'  => $activeLayersCount,
            'total_layers_count'   => $layers->count(),
            'total_fifo_value_base' => $totalFifoValueBase,
        ];
    }
}
