<?php

namespace App\Services\Fa;

use App\DTOs\Fa\VoucherData;
use App\Models\Voucher;
use App\Models\VoucherEdit;
use App\Models\Approval;
use App\Models\ClientPo;
use App\Models\PurchaseOrder;
use App\Models\Spk;
use App\Models\Subkon;
use App\Models\User;
use App\Models\LogPayment;
use App\Http\Helpers\CustomVoid;
use App\Http\Helpers\CustomHelper;
use App\Models\AccountTransaction;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class VoucherService
{
    public function calculatePayment(array $inputs): array
    {
        $currency  = strtoupper($inputs['currency_code'] ?? 'IDR');
        $billValue = (float) ($inputs['bill_value'] ?? 0);
        $ppn       = (float) ($inputs['tax_ppn'] ?? 0);
        $pph23     = (float) ($inputs['pph_23'] ?? 0);
        $pph4      = (float) ($inputs['pph_4'] ?? 0);
        $pph21     = (float) ($inputs['pph_21'] ?? 0);

        $nilaiPpn = ($ppn == 0) ? 0 : round($billValue * ($ppn / 100), 2);
        $total    = round($billValue + $nilaiPpn, 2);

        $diskonPph23 = ($pph23 == 0) ? 0 : round($billValue * ($pph23 / 100), 2);
        $diskonPph4  = ($pph4  == 0) ? 0 : round($billValue * ($pph4  / 100), 2);
        $diskonPph21 = ($pph21 == 0) ? 0 : round($billValue * ($pph21 / 100), 2);

        $paymentTransfer = round($total - $diskonPph23 - $diskonPph4 - $diskonPph21, 2);

        return [
            'bill_value'               => $billValue,
            'nilai_ppn'                => $nilaiPpn,
            'total'                    => $total,
            'diskon_pph_23'            => $diskonPph23,
            'diskon_pph_4'             => $diskonPph4,
            'diskon_pph_21'            => $diskonPph21,
            'payment_transfer'         => $paymentTransfer,
        ];
    }

    public function createVoucher(VoucherData $data, $request): Voucher
    {
        $hasilPerhitungan = $this->calculatePayment([
            'currency_code' => $data->currency_code,
            'bill_value' => $data->bill_value,
            'tax_ppn' => $data->tax_ppn,
            'pph_23' => $data->pph_23,
            'pph_4' => $data->pph_4,
            'pph_21' => $data->pph_21,
        ]);

        $type = strtolower($data->type ?? '');

        $item = new Voucher;
        $item->company_id = $data->company_id;
        $item->no_payment = $data->no_payment;
        $item->account_id  = $data->account_id;
        $item->account_source_id = $data->account_source_id;
        if ($type == 'client') {
            $item->reference_type = ClientPo::class;
        } else if ($type == 'subkon') {
            $item->reference_type = PurchaseOrder::class;
        } else if ($type == 'spk') {
            $item->reference_type = Spk::class;
        }
        $item->subkon_id = $data->subkon_id;
        $item->po_type = $data->po_type;
        $item->reference_id = $data->reference_id;

        $no_po_spk = '';
        if ($item->reference_type === PurchaseOrder::class) {
            $po_model = PurchaseOrder::find($item->reference_id);
            $no_po_spk = $po_model ? $po_model->po_number : '';
        } else if ($item->reference_type === Spk::class) {
            $spk_model = Spk::find($item->reference_id);
            $no_po_spk = $spk_model ? $spk_model->no_spk : '';
        }

        if ($item->po_type === 'supplier') {
            $item->client_po_id = $data->client_po_id ?? null;
            $item->invoice_client_id = null;
            $item->no_po_spk = $no_po_spk;
        } else if ($item->po_type === 'penjualan') {
            // Voucher Penjualan (Biaya Tambahan) terikat pada Invoice Client -> Client PO
            $item->client_po_id = $data->client_po_id ?? null;
            $item->invoice_client_id = $data->invoice_client_id;
            $clientPo = ClientPo::find($item->client_po_id);
            $item->reference_type = ClientPo::class;
            $item->reference_id = $item->client_po_id;
            $item->no_po_spk = $clientPo ? $clientPo->po_number : null;
        } else {
            $item->client_po_id = $data->client_po_id;
            $item->invoice_client_id = $data->invoice_client_id;
            $clientPo = ClientPo::find($data->client_po_id);
            $item->no_po_spk = null;
        }
        $item->no_voucher = $data->no_voucher;
        $item->work_code = '';
        $item->job_name = $data->job_name;
        $item->for_voucher = '';
        $item->date_voucher = $data->date_voucher;
        $currencyCode = strtoupper($data->currency_code ?? 'IDR');
        $setting = \App\Models\Setting::first();
        $usdRate = (float) ($setting?->usd_rate ?? 16000);

        $exchangeRate = ($currencyCode === 'USD') ? $usdRate : 1.0;

        $billValueBase       = round($data->bill_value * $exchangeRate, 2);
        $dppValue            = (float) ($request->dpp_value ?? 0);
        $dppValueBase        = round($dppValue * $exchangeRate, 2);
        $totalPricePpnBase   = round($hasilPerhitungan['nilai_ppn'] * $exchangeRate, 2);
        $totalBase           = round($hasilPerhitungan['total'] * $exchangeRate, 2);
        $diskonPph23Base     = round($hasilPerhitungan['diskon_pph_23'] * $exchangeRate, 2);
        $diskonPph4Base      = round($hasilPerhitungan['diskon_pph_4'] * $exchangeRate, 2);
        $diskonPph21Base     = round($hasilPerhitungan['diskon_pph_21'] * $exchangeRate, 2);
        $paymentTransferBase = round($hasilPerhitungan['payment_transfer'] * $exchangeRate, 2);

        $item->currency_code         = $currencyCode;
        $item->exchange_rate         = $exchangeRate;
        $item->bill_value_base       = $billValueBase;
        $item->dpp_value_base        = $dppValueBase;
        $item->total_price_ppn_base  = $totalPricePpnBase;
        $item->total_base            = $totalBase;
        $item->discount_pph_23_base  = $diskonPph23Base;
        $item->discount_pph_4_base   = $diskonPph4Base;
        $item->discount_pph_21_base  = $diskonPph21Base;
        $item->payment_transfer_base = $paymentTransferBase;

        $item->bussines_entity_code = '';
        $item->bussines_entity_type = '';
        $item->bussines_entity_name = '';
        $item->bill_number = $data->bill_number;
        $item->bill_date = $data->bill_date;
        $item->date_receipt_bill = $data->date_receipt_bill;
        $item->payment_description = $data->payment_description;
        $item->date_po_spk = null;
        $item->bill_value = $data->bill_value;
        $item->dpp_value = $request->dpp_value ?? 0;
        $item->tax_ppn = $data->tax_ppn;
        $item->total = $hasilPerhitungan['total'];
        $item->pph_23 = $data->pph_23;
        $item->discount_pph_23 = $hasilPerhitungan['diskon_pph_23'];
        $item->pph_4 = $data->pph_4;
        $item->discount_pph_4 = $hasilPerhitungan['diskon_pph_4'];
        $item->pph_21 = $data->pph_21;
        $item->discount_pph_21 = $hasilPerhitungan['diskon_pph_21'];
        $item->payment_transfer = $hasilPerhitungan['payment_transfer'];
        $item->due_date = $data->due_date;
        $item->factur_status = $data->factur_status;
        $item->no_factur = $data->no_factur;
        $item->date_factur = $data->factur_date;

        $castAccount = Subkon::find($data->subkon_id);
        if ($castAccount) {
            $item->bank_name = $castAccount->bank_name;
            $item->no_account = $castAccount->bank_account;
            $item->account_holder_name = $castAccount->account_holder_name;
        }

        $item->payment_type = $data->payment_type;
        $item->payment_status = "BELUM BAYAR";
        $item->payment_date = null;
        $item->priority = $request->priority;
        $item->information = $request->information ?? '';
        $item->save();

        $voucher_edit = new VoucherEdit;
        $voucher_edit->voucher_id = $item->id;
        $voucher_edit->user_id  = backpack_auth()->user()->id;
        $voucher_edit->date_update = Carbon::now();
        $voucher_edit->history_update = "Menambahkan data voucher baru";
        $voucher_edit->save();

        $users = User::permission('APPROVE VOUCHER')
            ->orderBy('no_order', 'ASC')->get();

        foreach ($users as $key => $user) {
            $approval = new Approval;
            $approval->model_type = VoucherEdit::class;
            $approval->model_id = $voucher_edit->id;
            $approval->no_apprv = $key + 1;
            $approval->user_id = $user->id;
            $approval->position = '';
            $approval->status = Approval::PENDING;
            $approval->save();
        }

        // if ($item->reference_type == ClientPo::class) {
        //     if ($item->reference && $item->reference->status == 'TANPA PO') {
        //         $client = ClientPo::find($item->reference_id);
        //         if ($client) {
        //             $client->job_name = $item->job_name;
        //             $client->load_general_value = $item->payment_transfer;
        //             $client->save();
        //         }
        //     }
        // }

        CustomVoid::voucherCreate($item);
        CustomVoid::voucherAllPph($item);

        return $item;
    }

    public function updateVoucher(int $id, VoucherData $data, $request): Voucher
    {
        $hasilPerhitungan = $this->calculatePayment([
            'currency_code' => $data->currency_code,
            'bill_value' => $data->bill_value,
            'tax_ppn' => $data->tax_ppn,
            'pph_23' => $data->pph_23,
            'pph_4' => $data->pph_4,
            'pph_21' => $data->pph_21,
        ]);

        $oldItem = DB::table('vouchers')->where('id', $id)->first();
        $item = Voucher::findOrFail($id);

        $type = strtolower($data->type ?? '');

        $item->company_id = $data->company_id;
        $item->no_payment = $data->no_payment;
        $item->account_id  = $data->account_id;
        $item->account_source_id = $data->account_source_id;
        if ($type == 'client') {
            $item->reference_type = ClientPo::class;
        } else if ($type == 'subkon') {
            $item->reference_type = PurchaseOrder::class;
        } else if ($type == 'spk') {
            $item->reference_type = Spk::class;
        }
        $item->subkon_id = $data->subkon_id;
        $item->po_type = $data->po_type;
        $item->reference_id = $data->reference_id;

        $no_po_spk = '';
        if ($item->reference_type === PurchaseOrder::class) {
            $po_model = PurchaseOrder::find($item->reference_id);
            $no_po_spk = $po_model ? $po_model->po_number : '';
        } else if ($item->reference_type === Spk::class) {
            $spk_model = Spk::find($item->reference_id);
            $no_po_spk = $spk_model ? $spk_model->no_spk : '';
        }

        if ($item->po_type === 'supplier') {
            $item->client_po_id = $data->client_po_id ?? null;
            $item->invoice_client_id = null;
            $item->no_po_spk = $no_po_spk;
        } else if ($item->po_type === 'penjualan') {
            // Voucher Penjualan (Biaya Tambahan) terikat pada Invoice Client -> Client PO
            $item->client_po_id = $data->client_po_id ?? null;
            $item->invoice_client_id = $data->invoice_client_id;
            $clientPo = ClientPo::find($item->client_po_id);
            $item->reference_type = ClientPo::class;
            $item->reference_id = $item->client_po_id;
            $item->no_po_spk = $clientPo ? $clientPo->po_number : '';
        } else {
            $item->client_po_id = $data->client_po_id;
            $item->invoice_client_id = $data->invoice_client_id;
            $clientPo = ClientPo::find($data->client_po_id);
            $item->no_po_spk = $clientPo ? $clientPo->po_number : '';
        }
        $item->no_voucher = $data->no_voucher;
        $item->work_code = '';
        $item->job_name = $data->job_name;
        $item->for_voucher = '';
        $item->date_voucher = $data->date_voucher;
        $currencyCode = strtoupper($data->currency_code ?? 'IDR');
        $setting = \App\Models\Setting::first();
        $usdRate = (float) ($setting?->usd_rate ?? 16000);

        $exchangeRate = ($currencyCode === 'USD') ? $usdRate : 1.0;

        $billValueBase       = round($data->bill_value * $exchangeRate, 2);
        $dppValue            = (float) ($request->dpp_value ?? 0);
        $dppValueBase        = round($dppValue * $exchangeRate, 2);
        $totalPricePpnBase   = round($hasilPerhitungan['nilai_ppn'] * $exchangeRate, 2);
        $totalBase           = round($hasilPerhitungan['total'] * $exchangeRate, 2);
        $diskonPph23Base     = round($hasilPerhitungan['diskon_pph_23'] * $exchangeRate, 2);
        $diskonPph4Base      = round($hasilPerhitungan['diskon_pph_4'] * $exchangeRate, 2);
        $diskonPph21Base     = round($hasilPerhitungan['diskon_pph_21'] * $exchangeRate, 2);
        $paymentTransferBase = round($hasilPerhitungan['payment_transfer'] * $exchangeRate, 2);

        $item->currency_code         = $currencyCode;
        $item->exchange_rate         = $exchangeRate;
        $item->bill_value_base       = $billValueBase;
        $item->dpp_value_base        = $dppValueBase;
        $item->total_price_ppn_base  = $totalPricePpnBase;
        $item->total_base            = $totalBase;
        $item->discount_pph_23_base  = $diskonPph23Base;
        $item->discount_pph_4_base   = $diskonPph4Base;
        $item->discount_pph_21_base  = $diskonPph21Base;
        $item->payment_transfer_base = $paymentTransferBase;

        $item->bussines_entity_code = '';
        $item->bussines_entity_type = '';
        $item->bussines_entity_name = '';
        $item->bill_number = $data->bill_number;
        $item->bill_date = $data->bill_date;
        $item->date_receipt_bill = $data->date_receipt_bill;
        $item->payment_description = $data->payment_description;
        $item->date_po_spk = null;
        $item->bill_value = $data->bill_value;
        $item->dpp_value = $request->dpp_value ?? 0;
        $item->tax_ppn = $data->tax_ppn;
        $item->total = $hasilPerhitungan['total'];
        $item->pph_23 = $data->pph_23;
        $item->discount_pph_23 = $hasilPerhitungan['diskon_pph_23'];
        $item->pph_4 = $data->pph_4;
        $item->discount_pph_4 = $hasilPerhitungan['diskon_pph_4'];
        $item->pph_21 = $data->pph_21;
        $item->discount_pph_21 = $hasilPerhitungan['diskon_pph_21'];
        $item->payment_transfer = $hasilPerhitungan['payment_transfer'];
        $item->due_date = $data->due_date;
        $item->factur_status = $data->factur_status;
        $item->no_factur = $data->no_factur;
        $item->date_factur = $data->factur_date;

        $castAccount = Subkon::find($data->subkon_id);
        if ($castAccount) {
            $item->bank_name = $castAccount->bank_name;
            $item->no_account = $castAccount->bank_account;
            $item->account_holder_name = $castAccount->account_holder_name;
        }

        $item->payment_type = $data->payment_type;
        $item->payment_status = $data->payment_status;
        $item->payment_date = $data->payment_date;
        $item->priority = $request->priority;
        $item->information = $request->information ?? '';

        $fieldsToLog = [
            'no_payment', 'account_id', 'reference_type', 'reference_id', 'no_voucher',
            'work_code', 'job_name', 'for_voucher', 'date_voucher', 'bussines_entity_code',
            'bussines_entity_type', 'bussines_entity_name', 'bill_number', 'bill_date',
            'date_receipt_bill', 'payment_description', 'date_po_spk', 'bill_value',
            'dpp_value', 'tax_ppn', 'total', 'pph_23', 'discount_pph_23', 'pph_4',
            'discount_pph_4', 'pph_21', 'discount_pph_21', 'payment_transfer', 'due_date',
            'factur_status', 'no_factur', 'date_factur', 'bank_name', 'no_account',
            'payment_type', 'payment_status', 'priority', 'information',
            'account_source_id', 'subkon_id', 'client_po_id', 'invoice_client_id', 'payment_date', 'account_holder_name',
        ];

        $edit_flag = 0;
        $edit_field = [];

        foreach ($fieldsToLog as $field) {
            $old = optional($oldItem)->$field;
            $new = $item->$field;

            $normalizedOld = $this->normalize($old);
            $normalizedNew = $this->normalize($new);

            if ($normalizedOld !== $normalizedNew) {
                $edit_field[] = $field;
                $edit_flag++;
            }
        }

        if ($edit_flag > 0) {
            $voucher_edit = new VoucherEdit;
            $voucher_edit->voucher_id = $item->id;
            $voucher_edit->user_id  = backpack_auth()->user()->id;
            $voucher_edit->date_update = Carbon::now();
            $voucher_edit->history_update = "Mengedit data voucher";
            $voucher_edit->save();

            $users = User::permission(['APPROVE EDIT VOUCHER'])
                ->orderBy('no_order', 'ASC')->get();

            foreach ($users as $key => $user) {
                $approval = new Approval;
                $approval->model_type = VoucherEdit::class;
                $approval->model_id = $voucher_edit->id;
                $approval->no_apprv = $key + 1;
                $approval->user_id = $user->id;
                $approval->position = '';
                $approval->status = Approval::PENDING;
                $approval->save();
            }
        }

        if ($item->reference_type == ClientPo::class && $item->po_type !== 'penjualan') {
            if ($item->reference && $item->reference->status == 'TANPA PO') {
                $client = ClientPo::find($item->reference_id);
                if ($client) {
                    $client->job_name = $item->job_name;
                    $client->load_general_value = $item->payment_transfer;
                    $client->save();
                }
            }
        }

        $field_danger = [
            "account_id", "bill_value", "total", "pph_23", "discount_pph_23",
            "pph_4", "discount_pph_4", "pph_21", "discount_pph_21", "payment_transfer",
            "payment_status", "account_source_id", "payment_date"
        ];
        $flag_validation_field = false;

        foreach ($field_danger as $name_field) {
            if (in_array($name_field, $edit_field)) {
                $flag_validation_field = true;
                break;
            }
        }

        if ($flag_validation_field) {
            CustomVoid::rollbackPayment(Voucher::class, $item->id);
            CustomVoid::voucherCreate($item);
            CustomVoid::voucherAllPph($item);
            $item->payment_status = 'BELUM BAYAR';
            $item->payment_date = null;
        }

        $item->save();

        return $item;
    }

    public function deleteVoucher(int $id): void
    {
        $item = Voucher::findOrFail($id);

        $voucher_edit = VoucherEdit::where('voucher_id', $id)->get();

        foreach ($voucher_edit as $edit_v) {
            Approval::where('model_type', VoucherEdit::class)
                ->where('model_id', $edit_v->id)->delete();
            $edit_v->delete();
        }

        // hapus transaksi voucher
        CustomHelper::rollbackPayment(Voucher::class, $id);

        $item->delete();
    }

    public function voidPayment(int $id): array
    {
        $voucher = Voucher::findOrFail($id);

        // Check if log exists
        $log = LogPayment::where('reference_type', 'App\Models\Voucher')
            ->where('reference_id', $id)
            ->where('name', 'CREATE_PAYMENT_VOUCHER')
            ->first();

        if (!$log) {
            return [
                'success' => false,
                'message' => 'Log pembayaran tidak ditemukan.'
            ];
        }

        // Rollback payment logic
        CustomVoid::rollbackPayment('App\Models\Voucher', $id, 'CREATE_PAYMENT_VOUCHER');

        return [
            'success' => true,
            'message' => 'Pembayaran voucher berhasil di-Void.'
        ];
    }

    public function addTransaction(int $id): int
    {
        $voucher = Voucher::find($id);
        if (!$voucher) return 0;

        $transaksi = new AccountTransaction;
        $transaksi->cast_account_id = $voucher->account_source_id;
        $transaksi->reference_type = Voucher::class;
        $transaksi->reference_id = $id;
        $transaksi->date_transaction = Carbon::now()->format('Y-m-d');
        $transaksi->nominal_transaction = $voucher->payment_transfer;
        $transaksi->total_saldo_before = 0;
        $transaksi->total_saldo_after = 0;
        $transaksi->status = \App\Models\CastAccount::ENTER;
        $transaksi->kdp = $voucher?->reference?->work_code;
        $transaksi->job_name = $voucher?->reference?->job_name;
        $transaksi->save();

        CustomHelper::updateOrCreateJournalEntry([
            'account_id' => $voucher->account_id,
            'reference_id' => $transaksi->id,
            'reference_type' => AccountTransaction::class,
            'description' => $transaksi->kdp,
            'date' => Carbon::now(),
            'debit' => $voucher->payment_transfer,
        ], [
            'account_id' => $voucher->account_id,
            'reference_id' => $transaksi->id,
            'reference_type' => AccountTransaction::class,
        ]);

        return 1;
    }

    public function approveVoucherEdit(int $id, int $userId, array $requestData): Approval
    {
        $voucherEdit = VoucherEdit::findOrFail($id);

        $approvalBefore = Approval::where('model_type', VoucherEdit::class)
            ->where('model_id', $voucherEdit->id)
            ->where('no_apprv', '<', $requestData['no_apprv'])
            ->first();

        if ($approvalBefore) {
            if ($approvalBefore->status != Approval::APPROVED) {
                throw new \Exception('Approval sebelumnya belum disetujui');
            }
        }

        $approval = Approval::where('model_type', VoucherEdit::class)
            ->where('model_id', $voucherEdit->id)
            ->where('user_id', $userId)
            ->where('no_apprv', $requestData['no_apprv'])
            ->first();

        if (!$approval) {
            throw new \Exception('Data approval tidak ditemukan');
        }

        $approval->status = $requestData['action'];
        $approval->approved_at = Carbon::now();
        $approval->save();

        return $approval;
    }

    /**
     * Sinkronisasi approval untuk satu data voucher existing:
     * - Jika belum ada voucher_edit / approval, tambahkan approval untuk $financeUser.
     * - Jika sudah ada lebih dari 1 approval, sisakan 1 saja milik $financeUser (hapus selain itu).
     */
    public function syncExistingVoucherApproval(Voucher $voucher, User $financeUser, bool $dryRun = false): string
    {
        $latestEdit = VoucherEdit::where('voucher_id', $voucher->id)
            ->orderByDesc('id')
            ->first();

        if (!$latestEdit) {
            if (!$dryRun) {
                DB::beginTransaction();
                try {
                    $voucherEdit = new VoucherEdit;
                    $voucherEdit->voucher_id = $voucher->id;
                    $voucherEdit->user_id = $financeUser->id;
                    $voucherEdit->date_update = $voucher->created_at ?? Carbon::now();
                    $voucherEdit->history_update = 'Generate data approval voucher existing';
                    $voucherEdit->save();

                    $approval = new Approval;
                    $approval->model_type = VoucherEdit::class;
                    $approval->model_id = $voucherEdit->id;
                    $approval->no_apprv = 1;
                    $approval->user_id = $financeUser->id;
                    $approval->position = '';
                    $approval->status = Approval::PENDING;
                    $approval->save();

                    DB::commit();
                } catch (\Throwable $e) {
                    DB::rollBack();
                    Log::error("Gagal generate voucher_edit & approval untuk voucher ID {$voucher->id}: " . $e->getMessage());
                    throw $e;
                }
            }

            return 'created_edit_and_approval';
        }

        $approvals = Approval::where('model_type', VoucherEdit::class)
            ->where('model_id', $latestEdit->id)
            ->orderBy('no_apprv', 'ASC')
            ->orderBy('id', 'ASC')
            ->get();

        if ($approvals->isEmpty()) {
            if (!$dryRun) {
                DB::beginTransaction();
                try {
                    $approval = new Approval;
                    $approval->model_type = VoucherEdit::class;
                    $approval->model_id = $latestEdit->id;
                    $approval->no_apprv = 1;
                    $approval->user_id = $financeUser->id;
                    $approval->position = '';
                    $approval->status = Approval::PENDING;
                    $approval->save();

                    DB::commit();
                } catch (\Throwable $e) {
                    DB::rollBack();
                    Log::error("Gagal menambahkan approval untuk voucher ID {$voucher->id}: " . $e->getMessage());
                    throw $e;
                }
            }

            return 'added_approval';
        }

        if ($approvals->count() > 1) {
            if (!$dryRun) {
                DB::beginTransaction();
                try {
                    $financeApproval = $approvals
                        ->where('user_id', $financeUser->id)
                        ->sortByDesc(fn ($item) => $item->status === Approval::APPROVED ? 1 : 0)
                        ->first();

                    if ($financeApproval) {
                        Approval::where('model_type', VoucherEdit::class)
                            ->where('model_id', $latestEdit->id)
                            ->where('id', '!=', $financeApproval->id)
                            ->delete();

                        if ((int) $financeApproval->no_apprv !== 1) {
                            $financeApproval->no_apprv = 1;
                            $financeApproval->save();
                        }
                    } else {
                        Approval::where('model_type', VoucherEdit::class)
                            ->where('model_id', $latestEdit->id)
                            ->delete();

                        $approval = new Approval;
                        $approval->model_type = VoucherEdit::class;
                        $approval->model_id = $latestEdit->id;
                        $approval->no_apprv = 1;
                        $approval->user_id = $financeUser->id;
                        $approval->position = '';
                        $approval->status = Approval::PENDING;
                        $approval->save();
                    }

                    DB::commit();
                } catch (\Throwable $e) {
                    DB::rollBack();
                    Log::error("Gagal merapikan approval untuk voucher ID {$voucher->id}: " . $e->getMessage());
                    throw $e;
                }
            }

            return 'reduced_to_finance';
        }

        $singleApproval = $approvals->first();
        if ($singleApproval && (int) $singleApproval->user_id === (int) $financeUser->id && (int) $singleApproval->no_apprv !== 1) {
            if (!$dryRun) {
                $singleApproval->no_apprv = 1;
                $singleApproval->save();
            }
            return 'normalized_order';
        }

        return 'skipped';
    }

    private function normalize($value)
    {
        if (is_numeric($value)) {
            return (float) $value;
        }
        return (string) $value;
    }
}
