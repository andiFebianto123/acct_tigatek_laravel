<?php
namespace App\Models;

use App\Models\Account;
use App\Models\AccountTransaction;
use App\Models\InvoiceClient;
use App\Models\Voucher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class JournalEntry extends Model{
    protected $table = 'journal_entries';
    // protected $primaryKey = 'id';
    // public $timestamps = false;
    protected $guarded = ['id'];
    protected $fillable = [
        'account_id',
        'reference_type',
        'reference_id',
        'description',
        'date',
        'currency_code',
        'exchange_rate',
        'debit',
        'credit',
        'debit_base',
        'credit_base',
    ];
    // protected $hidden = [];

    public function account(){
        return $this->belongsTo(Account::class, 'account_id');
    }

    public function reference()
    {
        return $this->morphTo(__FUNCTION__, 'reference_type', 'reference_id');
    }

    public function scopeWithLedgerReferences(Builder $query): Builder
    {
        return $query->with([
            'reference' => function (MorphTo $morphTo) {
                $morphTo->morphWith([
                    AccountTransaction::class => ['reference'],
                ]);
            },
        ]);
    }

    public function scopeSearchLedger(Builder $query, string $search): Builder
    {
        return $query->where(function (Builder $q) use ($search) {
            $q->where('description', 'LIKE', "%{$search}%")
                ->orWhere('debit', 'LIKE', "%{$search}%")
                ->orWhere('credit', 'LIKE', "%{$search}%")
                ->orWhereHasMorph('reference', [Voucher::class], function (Builder $rq) use ($search) {
                    $rq->where('payment_description', 'LIKE', "%{$search}%")
                        ->orWhere('job_name', 'LIKE', "%{$search}%");
                })
                ->orWhereHasMorph('reference', [InvoiceClient::class], function (Builder $rq) use ($search) {
                    $rq->where('description', 'LIKE', "%{$search}%");
                })
                ->orWhereHasMorph('reference', [AccountTransaction::class], function (Builder $rq) use ($search) {
                    $rq->where('job_name', 'LIKE', "%{$search}%")
                        ->orWhereHasMorph('reference', [Voucher::class], function (Builder $vq) use ($search) {
                            $vq->where('payment_description', 'LIKE', "%{$search}%")
                                ->orWhere('job_name', 'LIKE', "%{$search}%");
                        });
                });
        });
    }

    public function getLedgerDescriptionAttribute(): string
    {
        $baseDescription = trim((string) ($this->description ?? ''));
        $detailDescription = '';

        $reference = $this->reference;
        if ($reference instanceof Voucher) {
            $detailDescription = trim((string) ($reference->payment_description ?: $reference->job_name ?: ''));
        } elseif ($reference instanceof InvoiceClient) {
            $detailDescription = trim((string) ($reference->description ?? ''));
        } elseif ($reference instanceof AccountTransaction) {
            $nestedReference = $reference->reference;
            if ($nestedReference instanceof Voucher) {
                $detailDescription = trim((string) ($nestedReference->payment_description ?: $nestedReference->job_name ?: ''));
            } elseif ($nestedReference instanceof InvoiceClient) {
                $detailDescription = trim((string) ($nestedReference->description ?? ''));
            } elseif (!empty($reference->job_name)) {
                $detailDescription = trim((string) $reference->job_name);
            }
        }

        if ($detailDescription !== '') {
            if ($baseDescription === '') {
                return $detailDescription;
            }
            if (!str_contains(mb_strtolower($baseDescription), mb_strtolower($detailDescription))) {
                return $baseDescription . ' - ' . $detailDescription;
            }
        }

        return $baseDescription;
    }
}
