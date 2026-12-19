<?php

namespace App\Console\Commands;

use App\Http\Helpers\CustomHelper;
use App\Models\DeviceStock;
use App\Models\JournalEntry;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class GenerateDeviceStockJournals extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'device-stock:generate-journals
        {--dry-run : Simulasi tanpa menyimpan perubahan ke database}
        {--reset : Hapus seluruh jurnal hasil generate stok barang}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Generate jurnal debit (qty x harga beli) ke akun persediaan untuk setiap barang stok';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $isDryRun = (bool) $this->option('dry-run');
        $isReset = (bool) $this->option('reset');

        if ($isReset) {
            return $this->handleReset($isDryRun);
        }

        $now = Carbon::now();

        if ($isDryRun) {
            $this->warn('=== MODE SIMULASI (--dry-run): Tidak ada data yang ditulis ke database ===');
        } else {
            $this->info('Memulai generate jurnal stok barang...');
        }

        $stocks = DeviceStock::with(['inventoryAccount'])
            ->orderBy('id')
            ->get();

        if ($stocks->isEmpty()) {
            $this->warn('Tidak ada data stok barang (device_stocks) ditemukan.');
            return self::SUCCESS;
        }

        $rows = [];
        $createdCount = 0;
        $replacedCount = 0;
        $skippedCount = 0;

        if (!$isDryRun) {
            DB::beginTransaction();
        }

        try {
            foreach ($stocks as $stock) {
                $qty = (int) $stock->qty;
                $buyPrice = (float) $stock->buy_price;
                $currencyCode = $stock->currency_code ?: 'IDR';
                $exchangeRate = $currencyCode === 'USD'
                    ? (float) ($stock->exchange_rate ?: 1.0)
                    : 1.0;

                if ($qty <= 0) {
                    $skippedCount++;
                    $rows[] = [
                        $stock->code,
                        mb_strimwidth((string) $stock->name, 0, 30, '...'),
                        '-',
                        '-',
                        $currencyCode,
                        $qty,
                        CustomHelper::formatCurrency($buyPrice, $currencyCode),
                        '-',
                        '-',
                        'SKIP (Qty <= 0)',
                    ];
                    continue;
                }

                $total = $buyPrice * $qty;
                $buyPriceBase = $stock->buy_price_base !== null
                    ? (float) $stock->buy_price_base
                    : ($buyPrice * $exchangeRate);
                $totalBase = $buyPriceBase * $qty;

                if ($total <= 0) {
                    $skippedCount++;
                    $rows[] = [
                        $stock->code,
                        mb_strimwidth((string) $stock->name, 0, 30, '...'),
                        '-',
                        '-',
                        $currencyCode,
                        $qty,
                        CustomHelper::formatCurrency($buyPrice, $currencyCode),
                        CustomHelper::formatCurrency($total, $currencyCode),
                        CustomHelper::formatCurrency($totalBase, 'IDR'),
                        'SKIP (Total <= 0)',
                    ];
                    continue;
                }

                $description = "Saldo Penyesuaian persediaan {$stock->code}, {$stock->name}";

                $targets = [
                    [
                        'label' => 'Persediaan',
                        'account_id' => $stock->inventory_account_id,
                        'account_name' => $stock->inventoryAccount?->code_name,
                    ],
                ];

                foreach ($targets as $target) {
                    if (!$target['account_id']) {
                        $skippedCount++;
                        $rows[] = [
                            $stock->code,
                            mb_strimwidth((string) $stock->name, 0, 30, '...'),
                            $target['label'],
                            '-',
                            $currencyCode,
                            $qty,
                            CustomHelper::formatCurrency($buyPrice, $currencyCode),
                            CustomHelper::formatCurrency($total, $currencyCode),
                            CustomHelper::formatCurrency($totalBase, 'IDR'),
                            'SKIP (Akun kosong)',
                        ];
                        continue;
                    }

                    $reference = [
                        'reference_type' => DeviceStock::class,
                        'reference_id' => $stock->id,
                        'account_id' => (int) $target['account_id'],
                    ];

                    $exists = JournalEntry::where($reference)->exists();
                    $status = $exists ? 'REPLACE' : 'CREATE';

                    if (!$isDryRun) {
                        $payload = [
                            'account_id' => (int) $target['account_id'],
                            'reference_type' => DeviceStock::class,
                            'reference_id' => $stock->id,
                            'description' => $description,
                            'date' => $now,
                            'currency_code' => $currencyCode,
                            'exchange_rate' => $exchangeRate,
                            'debit' => $total,
                            'credit' => 0,
                            'debit_base' => $totalBase,
                            'credit_base' => 0,
                        ];

                        CustomHelper::updateOrCreateJournalEntry($payload, $reference);
                    }

                    if ($exists) {
                        $replacedCount++;
                    } else {
                        $createdCount++;
                    }

                    $rows[] = [
                        $stock->code,
                        mb_strimwidth((string) $stock->name, 0, 30, '...'),
                        $target['label'],
                        mb_strimwidth((string) ($target['account_name'] ?? $target['account_id']), 0, 28, '...'),
                        $currencyCode,
                        $qty,
                        CustomHelper::formatCurrency($buyPrice, $currencyCode),
                        CustomHelper::formatCurrency($total, $currencyCode),
                        CustomHelper::formatCurrency($totalBase, 'IDR'),
                        $isDryRun ? "SIMULASI: {$status}" : $status,
                    ];
                }
            }

            if (!$isDryRun) {
                DB::commit();
            }
        } catch (\Throwable $e) {
            if (!$isDryRun) {
                DB::rollBack();
            }
            Log::error('Gagal generate jurnal stok barang: ' . $e->getMessage(), [
                'exception' => $e,
            ]);
            $this->error('Terjadi kesalahan: ' . $e->getMessage());
            return self::FAILURE;
        }

        $this->table(
            ['Kode', 'Nama Barang', 'Jenis', 'Akun', 'Curr', 'Qty', 'Harga Beli', 'Total Debit', 'Base IDR', 'Status'],
            $rows
        );

        $this->newLine();
        $this->info('Ringkasan' . ($isDryRun ? ' (Simulasi)' : '') . ':');
        $this->info("- Tanggal jurnal : {$now->format('Y-m-d H:i:s')}");
        $this->info("- Total barang   : {$stocks->count()}");
        $this->info("- Jurnal CREATE  : {$createdCount}");
        $this->info("- Jurnal REPLACE : {$replacedCount}");
        $this->info("- Baris SKIP     : {$skippedCount}");

        if ($isDryRun) {
            $this->newLine();
            $this->comment('Jalankan tanpa --dry-run untuk menyimpan perubahan ke database:');
            $this->comment('php artisan device-stock:generate-journals');
        }

        return self::SUCCESS;
    }

    /**
     * Hapus seluruh jurnal yang dibuat oleh command ini.
     */
    private function handleReset(bool $isDryRun): int
    {
        if ($isDryRun) {
            $this->warn('=== MODE SIMULASI RESET (--reset --dry-run): Tidak ada data yang dihapus ===');
        } else {
            $this->warn('Memulai reset jurnal hasil generate stok barang...');
        }

        $query = JournalEntry::with('account')
            ->where('reference_type', DeviceStock::class)
            ->where('description', 'like', 'Saldo Penyesuaian persediaan %')
            ->orderBy('id');

        $entries = $query->get();

        if ($entries->isEmpty()) {
            $this->info('Tidak ditemukan jurnal hasil generate stok barang untuk direset.');
            return self::SUCCESS;
        }

        $rows = [];
        foreach ($entries as $entry) {
            $currencyCode = $entry->currency_code ?: 'IDR';
            $rows[] = [
                $entry->id,
                $entry->reference_id,
                mb_strimwidth((string) ($entry->account?->code_name ?? $entry->account_id), 0, 28, '...'),
                $currencyCode,
                CustomHelper::formatCurrency((float) $entry->debit, $currencyCode),
                CustomHelper::formatCurrency((float) $entry->debit_base, 'IDR'),
                (string) $entry->date,
                mb_strimwidth((string) $entry->description, 0, 35, '...'),
                $isDryRun ? 'SIMULASI: DELETE' : 'DELETE',
            ];
        }

        $deletedCount = 0;

        if (!$isDryRun) {
            DB::beginTransaction();
            try {
                $deletedCount = JournalEntry::whereIn('id', $entries->pluck('id'))->delete();
                DB::commit();
            } catch (\Throwable $e) {
                DB::rollBack();
                Log::error('Gagal reset jurnal stok barang: ' . $e->getMessage(), [
                    'exception' => $e,
                ]);
                $this->error('Terjadi kesalahan saat reset: ' . $e->getMessage());
                return self::FAILURE;
            }
        }

        $this->table(
            ['ID', 'Ref ID', 'Akun', 'Curr', 'Debit', 'Base IDR', 'Tanggal', 'Keterangan', 'Status'],
            $rows
        );

        $this->newLine();
        $this->info('Ringkasan Reset' . ($isDryRun ? ' (Simulasi)' : '') . ':');
        $this->info('- Total jurnal ditemukan : ' . $entries->count());
        if (!$isDryRun) {
            $this->info("- Total jurnal dihapus   : {$deletedCount}");
        } else {
            $this->newLine();
            $this->comment('Jalankan tanpa --dry-run untuk benar-benar menghapus data tersebut:');
            $this->comment('php artisan device-stock:generate-journals --reset');
        }

        return self::SUCCESS;
    }
}
