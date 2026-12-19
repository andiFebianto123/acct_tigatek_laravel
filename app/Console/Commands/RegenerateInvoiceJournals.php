<?php

namespace App\Console\Commands;

use App\Http\Helpers\CustomHelper;
use App\Http\Helpers\CustomVoid;
use App\Models\Account;
use App\Models\InvoiceClient;
use App\Models\JournalEntry;
use App\Models\LogPayment;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class RegenerateInvoiceJournals extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'invoice:regenerate-journals
        {--dry-run : Simulasi tanpa menyimpan perubahan ke database}
        {--invoice=* : Filter satu atau beberapa ID invoice tertentu}
        {--before= : Hanya proses invoice dengan invoice_date sebelum tanggal ini (YYYY-MM-DD)}
        {--only-40101 : Hanya proses invoice yang masih memiliki jurnal di akun 40101}
        {--keep-date=1 : Pertahankan tanggal jurnal lama (1=ya, 0=gunakan tanggal sekarang)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Regenerate jurnal CREATE_INVOICE untuk invoice dengan item persediaan agar menggunakan revenue_account_id dan akun PPh terbaru tanpa mengubah jurnal akun persediaan.';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $isDryRun = (bool) $this->option('dry-run');
        $invoiceIds = array_filter(array_map('intval', (array) $this->option('invoice')));
        $beforeDate = $this->option('before');
        $only40101 = (bool) $this->option('only-40101');
        $keepDate = (string) $this->option('keep-date') !== '0';

        if ($isDryRun) {
            $this->warn('=== MODE SIMULASI (--dry-run): Tidak ada data yang ditulis ke database ===');
        } else {
            $this->info('Memulai regenerate jurnal CREATE_INVOICE (akun persediaan dipertahankan)...');
        }

        $defaultRevenueCode = CustomHelper::getAccountMapping('REVENUE_INVOICE') ?? '40101';
        $defaultRevenueAccount = Account::where('code', $defaultRevenueCode)->first();

        $query = InvoiceClient::with(['invoice_client_details.deviceStock.revenueAccount', 'invoice_client_details.deviceStock.inventoryAccount'])
            ->whereHas('invoice_client_details', function ($q) {
                $q->whereNotNull('device_stock_id');
            })
            ->orderBy('id');

        if (!empty($invoiceIds)) {
            $query->whereIn('id', $invoiceIds);
        }

        if (!empty($beforeDate)) {
            $query->whereDate('invoice_date', '<', $beforeDate);
        }

        if ($only40101 && $defaultRevenueAccount) {
            $query->whereExists(function ($q) use ($defaultRevenueAccount) {
                $q->select(DB::raw(1))
                    ->from('journal_entries')
                    ->whereColumn('journal_entries.reference_id', 'invoice_clients.id')
                    ->where('journal_entries.reference_type', InvoiceClient::class)
                    ->where('journal_entries.account_id', $defaultRevenueAccount->id);
            });
        }

        $invoices = $query->get();

        if ($invoices->isEmpty()) {
            $this->warn('Tidak ada invoice dengan item persediaan yang memenuhi filter.');
            return self::SUCCESS;
        }

        $rows = [];
        $processedCount = 0;
        $skippedCount = 0;

        if (!$isDryRun) {
            DB::beginTransaction();
        }

        try {
            foreach ($invoices as $invoice) {
                $oldJournals = JournalEntry::with('account')
                    ->where('reference_type', InvoiceClient::class)
                    ->where('reference_id', $invoice->id)
                    ->get();

                $oldAccountCodes = $oldJournals
                    ->pluck('account.code')
                    ->filter()
                    ->unique()
                    ->sort()
                    ->implode(', ') ?: '-';

                // Ambil breakdown akun pendapatan baru & daftar akun persediaan yang wajib dipertahankan
                $newRevenueCodes = [];
                $inventoryAccountIds = [];
                $hasRevenueMapping = false;

                foreach ($invoice->invoice_client_details as $detail) {
                    $stock = $detail->deviceStock;
                    if ($stock && $stock->inventory_account_id) {
                        $inventoryAccountIds[] = (int) $stock->inventory_account_id;
                    }

                    $itemNominal = (float) $detail->price * (int) ($detail->qty ?: 1);
                    if ($itemNominal <= 0) {
                        continue;
                    }

                    if ($stock && $stock->revenue_account_id) {
                        $newRevenueCodes[] = $stock->revenueAccount?->code ?? ('ID:' . $stock->revenue_account_id);
                        $hasRevenueMapping = true;
                    } else {
                        $newRevenueCodes[] = $defaultRevenueCode . '*';
                    }
                }

                $inventoryAccountIds = array_values(array_unique($inventoryAccountIds));
                $newRevenueCodes = array_values(array_unique($newRevenueCodes));

                $formattedNominal = CustomHelper::formatCurrency(
                    (float) $invoice->price_total_exclude_ppn,
                    $invoice->currency_code ?? 'IDR'
                );

                // Jika tidak ada item dengan revenue_account_id baru, tidak perlu diproses
                if (!$hasRevenueMapping) {
                    $skippedCount++;
                    $rows[] = [
                        $invoice->id,
                        $invoice->invoice_number,
                        $invoice->invoice_date,
                        $invoice->currency_code ?? 'IDR',
                        $formattedNominal,
                        $oldAccountCodes,
                        $defaultRevenueCode . ' (fallback)',
                        'DIPERTAHANKAN',
                        'SKIP (Tidak ada mapping)',
                    ];
                    continue;
                }

                // Tentukan tanggal jurnal lama yang ingin dipertahankan
                $originalDate = $this->resolveOriginalJournalDate($invoice, $defaultRevenueAccount?->id);

                // Daftar jurnal akun persediaan yang sudah ada (tidak boleh disentuh / diubah / dihapus)
                $preservedInventoryJournals = !empty($inventoryAccountIds)
                    ? $oldJournals->whereIn('account_id', $inventoryAccountIds)->values()
                    : collect();
                $preservedInventoryIds = $preservedInventoryJournals->pluck('id')->map(fn ($id) => (int) $id)->all();

                $invLabel = $preservedInventoryJournals->isNotEmpty()
                    ? 'TETAP (' . $preservedInventoryJournals->pluck('account.code')->unique()->implode(', ') . ')'
                    : 'TIDAK DISENTUH';

                if (!$isDryRun) {
                    // 1. Rollback jurnal CREATE_INVOICE lama KECUALI jurnal akun persediaan
                    $preservedSnapshots = $this->rollbackExceptInventory($invoice->id, $preservedInventoryIds);

                    // 2. Regenerate jurnal CREATE_INVOICE dengan aturan & mapping terbaru
                    $invoice->refresh();
                    CustomVoid::invoiceCreate($invoice);

                    // 3. Hapus jurnal akun persediaan baru hasil invoiceCreate() agar tidak menimpa / menambah nilai persediaan
                    $this->cleanupNewInventoryJournals($invoice->id, $inventoryAccountIds, $preservedInventoryIds, $preservedSnapshots);

                    // 4. Kembalikan tanggal jurnal asli hanya pada jurnal non-persediaan yang baru dibuat
                    if ($keepDate && $originalDate) {
                        $this->restoreJournalDates($invoice->id, $originalDate, $preservedInventoryIds);
                    }
                }

                $processedCount++;
                $rows[] = [
                    $invoice->id,
                    $invoice->invoice_number,
                    $originalDate ?: $invoice->invoice_date,
                    $invoice->currency_code ?? 'IDR',
                    $formattedNominal,
                    $oldAccountCodes,
                    implode(', ', $newRevenueCodes) ?: '-',
                    $invLabel,
                    $isDryRun ? 'SIMULATE' : 'REGENERATED',
                ];
            }

            if (!$isDryRun) {
                DB::commit();
            }

            $this->table(
                ['ID', 'No Invoice', 'Tanggal Jurnal', 'Curr', 'Nominal (Excl. PPN)', 'Akun Lama', 'Akun Pendapatan Baru', 'Jurnal Persediaan', 'Status'],
                $rows
            );

            $this->newLine();
            $this->info(($isDryRun ? '[DRY-RUN] ' : '') . "Selesai! Diproses: {$processedCount}, Dilewati: {$skippedCount}, Total: " . $invoices->count());
            $this->comment('Catatan: Nilai & ID jurnal akun persediaan tidak diubah sama sekali. Tanda * berarti item tanpa revenue_account_id (fallback ke ' . $defaultRevenueCode . ').');

            return self::SUCCESS;
        } catch (\Throwable $e) {
            if (!$isDryRun) {
                DB::rollBack();
            }

            Log::error('Gagal menjalankan invoice:regenerate-journals: ' . $e->getMessage(), [
                'exception' => $e,
            ]);
            $this->error('Gagal regenerate jurnal invoice: ' . $e->getMessage());

            return self::FAILURE;
        }
    }

    /**
     * Rollback snapshot CREATE_INVOICE lama sambil mempertahankan jurnal akun persediaan yang sudah ada.
     *
     * @param array<int, int> $preservedInventoryIds
     * @return array<int, array<string, mixed>>
     */
    private function rollbackExceptInventory(int $invoiceId, array $preservedInventoryIds): array
    {
        $preservedSnapshots = [];

        $logs = LogPayment::where('reference_type', InvoiceClient::class)
            ->where('reference_id', $invoiceId)
            ->where('name', 'CREATE_INVOICE')
            ->orderByDesc('id')
            ->get();

        foreach ($logs as $pay) {
            $snapshots = json_decode($pay->snapshot, true) ?: [];
            foreach ($snapshots as $snapshot) {
                $snapId = isset($snapshot['id']) ? (int) $snapshot['id'] : 0;
                $snapType = $snapshot['type'] ?? null;

                if (!$snapId || !$snapType) {
                    continue;
                }

                // Jangan hapus jurnal akun persediaan yang sudah diperbaiki
                if ($snapType === JournalEntry::class && in_array($snapId, $preservedInventoryIds, true)) {
                    $preservedSnapshots[$snapId] = $snapshot;
                    continue;
                }

                $model = new $snapType;
                if (is_object($model)) {
                    $dataset = $model::find($snapId);
                    if ($dataset) {
                        $dataset->delete();
                    }
                }
            }

            $pay->delete();
        }

        return array_values($preservedSnapshots);
    }

    /**
     * Hapus baris jurnal akun persediaan baru hasil invoiceCreate() dan sinkronkan snapshot LogPayment.
     *
     * @param array<int, int> $inventoryAccountIds
     * @param array<int, int> $preservedInventoryIds
     * @param array<int, array<string, mixed>> $preservedSnapshots
     */
    private function cleanupNewInventoryJournals(
        int $invoiceId,
        array $inventoryAccountIds,
        array $preservedInventoryIds,
        array $preservedSnapshots
    ): void {
        $latestLog = LogPayment::where('reference_type', InvoiceClient::class)
            ->where('reference_id', $invoiceId)
            ->where('name', 'CREATE_INVOICE')
            ->orderByDesc('id')
            ->first();

        $newInventoryIds = [];
        if (!empty($inventoryAccountIds)) {
            $query = JournalEntry::where('reference_type', InvoiceClient::class)
                ->where('reference_id', $invoiceId)
                ->whereIn('account_id', $inventoryAccountIds);

            if (!empty($preservedInventoryIds)) {
                $query->whereNotIn('id', $preservedInventoryIds);
            }

            $newInventoryIds = $query->pluck('id')->map(fn ($id) => (int) $id)->all();

            if (!empty($newInventoryIds)) {
                JournalEntry::whereIn('id', $newInventoryIds)->delete();
            }
        }

        if (!$latestLog) {
            return;
        }

        $snapshots = json_decode($latestLog->snapshot, true) ?: [];
        $filtered = [];

        foreach ($snapshots as $snap) {
            $snapId = isset($snap['id']) ? (int) $snap['id'] : 0;
            $snapType = $snap['type'] ?? null;

            if ($snapType === JournalEntry::class && in_array($snapId, $newInventoryIds, true)) {
                continue;
            }

            $filtered[] = $snap;
        }

        // Masukkan kembali snapshot jurnal persediaan lama agar tetap terlacak di CREATE_INVOICE
        foreach ($preservedSnapshots as $oldSnap) {
            $filtered[] = $oldSnap;
        }

        $latestLog->snapshot = json_encode(array_values($filtered));
        $latestLog->save();
    }

    /**
     * Ambil tanggal jurnal lama dari snapshot CREATE_INVOICE (prioritas akun pendapatan lama).
     */
    private function resolveOriginalJournalDate(InvoiceClient $invoice, ?int $defaultRevenueAccountId): ?string
    {
        $query = JournalEntry::where('reference_type', InvoiceClient::class)
            ->where('reference_id', $invoice->id)
            ->whereNotNull('date');

        if ($defaultRevenueAccountId) {
            $revDate = (clone $query)
                ->where('account_id', $defaultRevenueAccountId)
                ->orderBy('id')
                ->value('date');

            if ($revDate) {
                return (string) $revDate;
            }
        }

        $earliestDate = $query->orderBy('id')->value('date');

        return $earliestDate ? (string) $earliestDate : ($invoice->invoice_date ?: null);
    }

    /**
     * Kembalikan tanggal jurnal CREATE_INVOICE yang baru dibuat (kecuali jurnal persediaan yang dipertahankan).
     *
     * @param array<int, int> $preservedInventoryIds
     */
    private function restoreJournalDates(int $invoiceId, string $originalDate, array $preservedInventoryIds = []): void
    {
        $latestLog = LogPayment::where('reference_type', InvoiceClient::class)
            ->where('reference_id', $invoiceId)
            ->where('name', 'CREATE_INVOICE')
            ->orderByDesc('id')
            ->first();

        if (!$latestLog || empty($latestLog->snapshot)) {
            return;
        }

        $snapshots = json_decode($latestLog->snapshot, true);
        if (!is_array($snapshots)) {
            return;
        }

        $journalIds = [];
        foreach ($snapshots as $snap) {
            $snapId = isset($snap['id']) ? (int) $snap['id'] : 0;
            if (
                ($snap['type'] ?? null) === JournalEntry::class
                && $snapId > 0
                && !in_array($snapId, $preservedInventoryIds, true)
            ) {
                $journalIds[] = $snapId;
            }
        }

        if (!empty($journalIds)) {
            JournalEntry::whereIn('id', $journalIds)->update(['date' => $originalDate]);
        }
    }
}
