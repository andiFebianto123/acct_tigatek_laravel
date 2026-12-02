<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Models\Voucher;
use App\Services\Fa\VoucherService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class SyncExistingVoucherApprovals extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'voucher:sync-existing-approvals
                            {--user=Finance : Nama user approval yang dipertahankan/ditambahkan}
                            {--dry-run : Simulasi tanpa mengubah data di database}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Generate approval untuk voucher existing yang belum punya approval dan merapikan approval ganda menjadi 1 user (default: Finance)';

    /**
     * Execute the console command.
     */
    public function handle(VoucherService $voucherService): int
    {
        $userName = trim((string) $this->option('user'));
        $dryRun = (bool) $this->option('dry-run');

        if ($userName === '') {
            $this->error('Nama user tidak boleh kosong.');
            return Command::FAILURE;
        }

        $financeUser = User::where('name', $userName)->first();

        if (!$financeUser) {
            $this->error("User dengan nama '{$userName}' tidak ditemukan di tabel users.");
            return Command::FAILURE;
        }

        $modeLabel = $dryRun ? '[DRY-RUN] ' : '';
        $this->info("{$modeLabel}Memulai sinkronisasi approval voucher existing untuk user: {$financeUser->name} (ID: {$financeUser->id})...");

        $total = Voucher::count();
        if ($total === 0) {
            $this->warn('Tidak ada data voucher ditemukan.');
            return Command::SUCCESS;
        }

        $bar = $this->output->createProgressBar($total);
        $bar->start();

        $stats = [
            'created_edit_and_approval' => 0,
            'added_approval' => 0,
            'reduced_to_finance' => 0,
            'normalized_order' => 0,
            'skipped' => 0,
            'failed' => 0,
        ];

        Voucher::chunkById(200, function ($vouchers) use ($voucherService, $financeUser, $dryRun, &$stats, $bar) {
            foreach ($vouchers as $voucher) {
                try {
                    $result = $voucherService->syncExistingVoucherApproval($voucher, $financeUser, $dryRun);
                    if (isset($stats[$result])) {
                        $stats[$result]++;
                    }
                } catch (\Throwable $e) {
                    $stats['failed']++;
                    Log::error("Gagal sinkronisasi approval voucher ID {$voucher->id}: " . $e->getMessage());
                }

                $bar->advance();
            }
        });

        $bar->finish();
        $this->newLine(2);

        $this->info("{$modeLabel}Sinkronisasi selesai!");
        $this->info("- Total voucher diproses                        : {$total}");
        $this->info("- Dibuat voucher_edit + approval baru           : {$stats['created_edit_and_approval']}");
        $this->info("- Ditambahkan approval baru (belum ada)         : {$stats['added_approval']}");
        $this->info("- Dirapikan dari >1 approval ke {$financeUser->name} saja : {$stats['reduced_to_finance']}");
        $this->info("- Dinormalisasi no_apprv ke 1                   : {$stats['normalized_order']}");
        $this->info("- Dilewati (sudah sesuai / 1 approval)          : {$stats['skipped']}");

        if ($stats['failed'] > 0) {
            $this->warn("- Gagal diproses                                : {$stats['failed']} (cek log untuk detail)");
        }

        return $stats['failed'] > 0 ? Command::FAILURE : Command::SUCCESS;
    }
}
