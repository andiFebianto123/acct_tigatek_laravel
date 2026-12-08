<?php

namespace App\Models;

use Backpack\CRUD\app\Models\Traits\CrudTrait;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class DeviceStock extends Model
{
    use CrudTrait;
    use HasFactory;

    protected $table = 'device_stocks';
    protected $guarded = ['id'];

    public function category()
    {
        return $this->belongsTo(DeviceStockCategory::class, 'category_id');
    }

    public function histories()
    {
        return $this->hasMany(DeviceStockHistory::class, 'device_stock_id');
    }

    public function mutations()
    {
        return $this->hasMany(DeviceStockMutation::class, 'device_stock_id');
    }

    public function inventoryAccount()
    {
        return $this->belongsTo(Account::class, 'inventory_account_id');
    }

    public function revenueAccount()
    {
        return $this->belongsTo(Account::class, 'revenue_account_id');
    }
}
