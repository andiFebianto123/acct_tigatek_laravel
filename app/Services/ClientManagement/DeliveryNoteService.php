<?php

namespace App\Services\ClientManagement;

use App\DTOs\ClientManagement\DeliveryNoteData;
use App\Models\DeliveryNote;
use App\Models\DeliveryNoteDetail;
use App\Models\DeviceStock;
use App\Models\DeviceStockHistory;
use App\Models\DeviceStockMutation;
use Illuminate\Support\Facades\DB;

class DeliveryNoteService
{
    /**
     * Create a new Delivery Note dan potong stok fisik (device_stocks.qty) tanpa menyentuh layer FIFO / HPP.
     */
    public function createDeliveryNote(DeliveryNoteData $data): DeliveryNote
    {
        return DB::transaction(function () use ($data) {
            // Validasi kecukupan stok fisik dulu
            $this->validateStockSufficiency($data->delivery_note_details);

            $attributes = $data->toArray();
            unset($attributes['delivery_note_details']);

            $deliveryNote = DeliveryNote::create($attributes);

            $this->saveDetails($deliveryNote, $data->delivery_note_details);

            // Hanya memotong stok fisik gudang (device_stocks.qty), tidak menyentuh layer FIFO / HPP
            $this->deductPhysicalStock($deliveryNote);

            return $deliveryNote;
        });
    }

    /**
     * Cek apakah Surat Jalan sudah terhubung ke Invoice Client.
     */
    public function isLinkedToInvoice(DeliveryNote $deliveryNote): bool
    {
        if (!empty($deliveryNote->invoice_client_id)) {
            return true;
        }
        return \App\Models\InvoiceClient::where('delivery_note_id', $deliveryNote->id)->exists();
    }

    /**
     * Update an existing Delivery Note.
     */
    public function updateDeliveryNote(int $id, DeliveryNoteData $data): DeliveryNote
    {
        return DB::transaction(function () use ($id, $data) {
            $deliveryNote = DeliveryNote::findOrFail($id);

            if ($this->isLinkedToInvoice($deliveryNote)) {
                throw new \Exception(trans('backpack::crud.delivery_note.cannot_edit_billed'));
            }

            // Revert stok fisik sebelumnya sebelum memproses ulang
            $this->revertPhysicalStock($deliveryNote);

            // Validasi stok fisik baru
            $this->validateStockSufficiency($data->delivery_note_details);

            $attributes = $data->toArray();
            unset($attributes['delivery_note_details']);

            $deliveryNote->update($attributes);

            $this->saveDetails($deliveryNote, $data->delivery_note_details);

            // Potong ulang stok fisik untuk item baru (tanpa menyentuh layer FIFO / HPP)
            $this->deductPhysicalStock($deliveryNote);

            return $deliveryNote;
        });
    }

    /**
     * Delete a Delivery Note dan kembalikan stok fisik.
     */
    public function deleteDeliveryNote(int $id): bool
    {
        return DB::transaction(function () use ($id) {
            $deliveryNote = DeliveryNote::findOrFail($id);

            if ($this->isLinkedToInvoice($deliveryNote)) {
                throw new \Exception(trans('backpack::crud.delivery_note.cannot_delete_billed'));
            }

            $this->revertPhysicalStock($deliveryNote);

            return (bool) $deliveryNote->delete();
        });
    }

    /**
     * Simpan baris rincian item ke delivery_note_details.
     */
    private function saveDetails(DeliveryNote $deliveryNote, array $details): void
    {
        DeliveryNoteDetail::where('delivery_note_id', $deliveryNote->id)->delete();

        foreach ($details as $item) {
            $deviceStockId = !empty($item['device_stock_id']) ? (int) $item['device_stock_id'] : null;
            $stock = $deviceStockId ? DeviceStock::find($deviceStockId) : null;

            $description = $item['description'] ?? null;
            if (!$description && $stock) {
                $description = $stock->name;
            }

            DeliveryNoteDetail::create([
                'delivery_note_id' => $deliveryNote->id,
                'device_stock_id'  => $deviceStockId,
                'description'      => $description,
                'qty'              => max(1, (int) ($item['qty'] ?? 1)),
                'cogs_amount'      => 0,
                'cogs_amount_base' => 0,
            ]);
        }
    }

    /**
     * Validasi ketersediaan stok fisik barang master.
     */
    public function validateStockSufficiency(array $details): void
    {
        $totals = [];
        foreach ($details as $d) {
            if (!empty($d['device_stock_id'])) {
                $stockId = (int) $d['device_stock_id'];
                $qty = max(1, (int) ($d['qty'] ?? 1));
                $totals[$stockId] = ($totals[$stockId] ?? 0) + $qty;
            }
        }

        foreach ($totals as $stockId => $needed) {
            $stock = DeviceStock::find($stockId);
            if ($stock) {
                $available = (int) $stock->qty;
                if ($available < $needed) {
                    throw new \Exception(trans('backpack::crud.delivery_note.stock_insufficient', [
                        'name'      => $stock->name,
                        'available' => $available,
                        'needed'    => $needed,
                    ]));
                }
            }
        }
    }

    /**
     * Potong stok fisik gudang (device_stocks.qty) berdasarkan detail Surat Jalan.
     * Tidak menyentuh layer FIFO (device_stock_histories) maupun nilai HPP (cogs_amount).
     */
    public function deductPhysicalStock(DeliveryNote $deliveryNote): void
    {
        $details = DeliveryNoteDetail::where('delivery_note_id', $deliveryNote->id)
            ->whereNotNull('device_stock_id')
            ->get();

        foreach ($details as $detail) {
            $this->deductDevicePhysicalStock($deliveryNote, $detail);
        }
    }

    /**
     * Proses pemotongan stok fisik untuk 1 baris detail Surat Jalan.
     */
    private function deductDevicePhysicalStock(DeliveryNote $deliveryNote, DeliveryNoteDetail $detail): void
    {
        $masterStock = DeviceStock::find($detail->device_stock_id);
        if (!$masterStock) {
            return;
        }

        $qtyNeeded = (int) $detail->qty;
        if ($qtyNeeded <= 0) {
            return;
        }

        $qtyBefore = (int) $masterStock->qty;
        $masterStock->qty = max(0, $qtyBefore - $qtyNeeded);
        $masterStock->save();

        // Catat mutasi fisik OUT tanpa mengikat layer FIFO maupun harga beli / HPP
        DeviceStockMutation::create([
            'device_stock_id'         => $masterStock->id,
            'device_stock_history_id' => null,
            'reference_type'          => DeliveryNote::class,
            'reference_id'            => $deliveryNote->id,
            'type'                    => 'OUT',
            'qty_before'              => $qtyBefore,
            'qty_change'              => -$qtyNeeded,
            'qty_after'               => (int) $masterStock->qty,
            'buy_price_base'          => null,
            'note'                    => 'Stok Keluar - Surat Jalan #' . $deliveryNote->number,
        ]);
    }

    /**
     * Kembalikan (revert) stok fisik dari seluruh mutasi OUT Surat Jalan ini.
     * Tetap aman jika menemui mutasi DN lama yang dulu sempat memotong layer FIFO.
     */
    public function revertPhysicalStock(DeliveryNote $deliveryNote): void
    {
        $mutations = DeviceStockMutation::where('reference_type', DeliveryNote::class)
            ->where('reference_id', $deliveryNote->id)
            ->where('type', 'OUT')
            ->get();

        foreach ($mutations as $mutation) {
            $master = DeviceStock::find($mutation->device_stock_id);
            $qtyToReturn = abs((int) $mutation->qty_change);

            if ($master && $qtyToReturn > 0) {
                $master->qty += $qtyToReturn;
                $master->save();
            }

            // Kompatibilitas data lama: jika mutasi DN lama pernah memotong layer FIFO secara langsung, kembalikan juga layer-nya
            if ($mutation->device_stock_history_id && (int) $mutation->qty_before > (int) $mutation->qty_after) {
                $layer = DeviceStockHistory::find($mutation->device_stock_history_id);
                if ($layer && $qtyToReturn > 0) {
                    $layer->qty += $qtyToReturn;
                    $layer->save();
                }
            }

            $mutation->delete();
        }

        // Pastikan nilai COGS pada detail Surat Jalan selalu 0
        DeliveryNoteDetail::where('delivery_note_id', $deliveryNote->id)
            ->whereNotNull('device_stock_id')
            ->update(['cogs_amount' => 0, 'cogs_amount_base' => 0]);
    }

    /**
     * Get UI events for the JSON response.
     */
    public function getUIEvents(DeliveryNote $item, string $actionType = 'create'): array
    {
        $suffix = $actionType === 'create' ? 'create_success' : 'updated_success';

        return [
            'crudTable-filter_delivery_note_plugin_load' => true,
            "crudTable-delivery_note_{$suffix}" => true,
        ];
    }
}
