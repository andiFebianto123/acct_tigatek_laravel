<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class DeviceStockRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize()
    {
        return backpack_auth()->check();
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules()
    {
        $id = $this->get('id') ?? $this->route('id');

        return [
            'name' => 'required|string|max:255|unique:device_stocks,name,' . $id,
            'code' => 'required|string|max:255|unique:device_stocks,code,' . $id,
            'category_id' => 'required|exists:device_stock_categories,id',
            'qty' => 'required|integer|min:0',
            'sell_price' => 'required|string',
            'buy_price' => 'required|string',
            'currency_code' => 'nullable|string|in:IDR,USD',
            'inventory_account_id' => 'required|integer|exists:accounts,id',
            'revenue_account_id' => 'required|integer|exists:accounts,id',
        ];
    }

    /**
     * Get the validation attributes that apply to the request.
     *
     * @return array
     */
    public function attributes()
    {
        return [
            'name' => trans('backpack::crud.device_stock.column.name'),
            'code' => trans('backpack::crud.device_stock.column.code'),
            'category_id' => trans('backpack::crud.device_stock.column.category'),
            'qty' => trans('backpack::crud.device_stock.column.qty'),
            'sell_price' => trans('backpack::crud.device_stock.column.sell_price'),
            'buy_price' => trans('backpack::crud.device_stock.column.buy_price'),
            'inventory_account_id' => trans('backpack::crud.device_stock.column.inventory_account'),
            'revenue_account_id' => trans('backpack::crud.device_stock.column.revenue_account'),
        ];
    }
}
