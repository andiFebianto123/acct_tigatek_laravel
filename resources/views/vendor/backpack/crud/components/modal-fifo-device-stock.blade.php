@php
    use App\Http\Helpers\CustomHelper;
    $tabPrefix = 'fifo_stock_' . $stock->id;
    $activeOrder = 0;
@endphp

<div class="fifo-modal-wrapper">
    {{-- Ringkasan Stok Fisik vs Layer FIFO --}}
    <div class="row g-2 mb-3">
        <div class="col-md-3 col-6">
            <div class="border rounded p-2 bg-light h-100">
                <div class="small text-muted">{{ __('backpack::crud.device_stock.fifo.summary.physical_qty') }}</div>
                <div class="fs-5 fw-bold text-dark">{{ number_format($physical_qty, 0, ',', '.') }}</div>
            </div>
        </div>
        <div class="col-md-3 col-6">
            <div class="border rounded p-2 bg-light h-100">
                <div class="small text-muted">{{ __('backpack::crud.device_stock.fifo.summary.fifo_qty') }}</div>
                <div class="fs-5 fw-bold text-primary">{{ number_format($total_fifo_qty, 0, ',', '.') }}</div>
            </div>
        </div>
        <div class="col-md-3 col-6">
            <div class="border rounded p-2 bg-light h-100">
                <div class="small text-muted">{{ __('backpack::crud.device_stock.fifo.summary.active_layers') }}</div>
                <div class="fs-5 fw-bold text-success">
                    {{ $active_layers_count }} <span class="fs-6 fw-normal text-muted">/ {{ $total_layers_count }}</span>
                </div>
            </div>
        </div>
        <div class="col-md-3 col-6">
            <div class="border rounded p-2 bg-light h-100">
                <div class="small text-muted">{{ __('backpack::crud.device_stock.fifo.summary.total_fifo_value') }}</div>
                <div class="fs-5 fw-bold text-dark">{{ CustomHelper::formatCurrency($total_fifo_value_base, 'IDR') }}</div>
            </div>
        </div>
    </div>

    @if ($physical_qty !== $total_fifo_qty)
        <div class="alert alert-info py-2 px-3 small mb-3">
            <i class="la la-info-circle me-1"></i>
            {{ __('backpack::crud.device_stock.fifo.qty_diff_notice', [
                'physical' => number_format($physical_qty, 0, ',', '.'),
                'fifo' => number_format($total_fifo_qty, 0, ',', '.'),
            ]) }}
        </div>
    @endif

    {{-- Tab Navigasi: Layer FIFO & Riwayat Mutasi --}}
    <ul class="nav nav-tabs mb-3" role="tablist">
        <li class="nav-item" role="presentation">
            <button class="nav-link active" id="{{ $tabPrefix }}_layers_tab" data-bs-toggle="tab"
                data-bs-target="#{{ $tabPrefix }}_layers_pane" type="button" role="tab" aria-selected="true">
                <i class="la la-layer-group me-1"></i>
                {{ __('backpack::crud.device_stock.fifo.tabs.layers') }}
                <span class="badge bg-primary ms-1">{{ $total_layers_count }}</span>
            </button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link" id="{{ $tabPrefix }}_mutations_tab" data-bs-toggle="tab"
                data-bs-target="#{{ $tabPrefix }}_mutations_pane" type="button" role="tab" aria-selected="false">
                <i class="la la-exchange-alt me-1"></i>
                {{ __('backpack::crud.device_stock.fifo.tabs.mutations') }}
                <span class="badge bg-secondary ms-1">{{ count($mutations) }}</span>
            </button>
        </li>
    </ul>

    <div class="tab-content">
        {{-- TAB 1: Layer Antrian FIFO --}}
        <div class="tab-pane fade show active" id="{{ $tabPrefix }}_layers_pane" role="tabpanel">
            @if ($layers->isEmpty())
                <div class="text-center py-4 text-muted border rounded">
                    {{ __('backpack::crud.device_stock.fifo.empty_layers') }}
                </div>
            @else
                <div class="table-responsive" style="max-height: 420px; overflow-y: auto;">
                    <table class="table table-bordered table-hover table-sm align-middle mb-0">
                        <thead class="table-light sticky-top">
                            <tr>
                                <th class="text-center" style="width: 55px;">{{ __('backpack::crud.device_stock.fifo.columns.queue') }}</th>
                                <th class="text-center" style="width: 85px;">{{ __('backpack::crud.device_stock.fifo.columns.layer_id') }}</th>
                                <th class="text-center" style="width: 80px;">{{ __('backpack::crud.device_stock.fifo.columns.currency') }}</th>
                                <th class="text-end">{{ __('backpack::crud.device_stock.fifo.columns.buy_price') }}</th>
                                <th class="text-end">{{ __('backpack::crud.device_stock.fifo.columns.exchange_rate') }}</th>
                                <th class="text-end">{{ __('backpack::crud.device_stock.fifo.columns.buy_price_base') }}</th>
                                <th class="text-end" style="width: 90px;">{{ __('backpack::crud.device_stock.fifo.columns.remaining_qty') }}</th>
                                <th class="text-end">{{ __('backpack::crud.device_stock.fifo.columns.subtotal_base') }}</th>
                                <th class="text-center" style="width: 85px;">{{ __('backpack::crud.device_stock.fifo.columns.status') }}</th>
                                <th class="text-center" style="width: 130px;">{{ __('backpack::crud.device_stock.fifo.columns.created_at') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($layers as $layer)
                                @php
                                    $isActive = (int) $layer->qty > 0;
                                    if ($isActive) {
                                        $activeOrder++;
                                    }
                                    $curr = $layer->currency_code ?? 'IDR';
                                    $currBadge = ($curr === 'USD') ? 'bg-warning text-dark' : 'bg-secondary';
                                    $subtotalBase = (int) $layer->qty * (float) $layer->buy_price_base;
                                @endphp
                                <tr class="{{ $isActive ? '' : 'table-light text-muted' }}">
                                    <td class="text-center fw-bold">
                                        @if ($isActive)
                                            <span class="badge bg-info text-dark">#{{ $activeOrder }}</span>
                                        @else
                                            -
                                        @endif
                                    </td>
                                    <td class="text-center">#{{ $layer->id }}</td>
                                    <td class="text-center">
                                        <span class="badge {{ $currBadge }}">{{ $curr }}</span>
                                    </td>
                                    <td class="text-end">{{ CustomHelper::formatCurrency((float) $layer->buy_price, $curr) }}</td>
                                    <td class="text-end">{{ number_format((float) $layer->exchange_rate, 2, ',', '.') }}</td>
                                    <td class="text-end fw-semibold">{{ CustomHelper::formatCurrency((float) $layer->buy_price_base, 'IDR') }}</td>
                                    <td class="text-end fw-bold">{{ number_format((int) $layer->qty, 0, ',', '.') }}</td>
                                    <td class="text-end">{{ CustomHelper::formatCurrency($subtotalBase, 'IDR') }}</td>
                                    <td class="text-center">
                                        @if ($isActive)
                                            <span class="badge bg-success">{{ __('backpack::crud.device_stock.fifo.status.active') }}</span>
                                        @else
                                            <span class="badge bg-secondary">{{ __('backpack::crud.device_stock.fifo.status.exhausted') }}</span>
                                        @endif
                                    </td>
                                    <td class="text-center small">
                                        {{ $layer->created_at ? $layer->created_at->format('d/m/Y H:i') : '-' }}
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>

        {{-- TAB 2: Riwayat Mutasi Stok & FIFO --}}
        <div class="tab-pane fade" id="{{ $tabPrefix }}_mutations_pane" role="tabpanel">
            @if (empty($mutations))
                <div class="text-center py-4 text-muted border rounded">
                    {{ __('backpack::crud.device_stock.fifo.empty_mutations') }}
                </div>
            @else
                <div class="table-responsive" style="max-height: 420px; overflow-y: auto;">
                    <table class="table table-bordered table-hover table-sm align-middle mb-0">
                        <thead class="table-light sticky-top">
                            <tr>
                                <th class="text-center" style="width: 125px;">{{ __('backpack::crud.device_stock.fifo.columns.date') }}</th>
                                <th class="text-center" style="width: 65px;">{{ __('backpack::crud.device_stock.fifo.columns.type') }}</th>
                                <th class="text-center" style="width: 145px;">{{ __('backpack::crud.device_stock.fifo.columns.channel') }}</th>
                                <th>{{ __('backpack::crud.device_stock.fifo.columns.reference') }}</th>
                                <th class="text-center" style="width: 75px;">{{ __('backpack::crud.device_stock.fifo.columns.layer_id') }}</th>
                                <th class="text-end" style="width: 70px;">{{ __('backpack::crud.device_stock.fifo.columns.qty_before') }}</th>
                                <th class="text-end" style="width: 80px;">{{ __('backpack::crud.device_stock.fifo.columns.qty_change') }}</th>
                                <th class="text-end" style="width: 70px;">{{ __('backpack::crud.device_stock.fifo.columns.qty_after') }}</th>
                                <th class="text-end">{{ __('backpack::crud.device_stock.fifo.columns.buy_price_base') }}</th>
                                <th>{{ __('backpack::crud.device_stock.fifo.columns.note') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($mutations as $mut)
                                @php
                                    $isIn = $mut['type'] === 'IN';
                                    $typeBadge = $isIn ? 'bg-success' : 'bg-danger';
                                    $changeSign = $mut['qty_change'] > 0 ? '+' : '';
                                    $changeClass = $mut['qty_change'] > 0 ? 'text-success' : 'text-danger';
                                @endphp
                                <tr>
                                    <td class="text-center small">{{ $mut['created_at'] }}</td>
                                    <td class="text-center">
                                        <span class="badge {{ $typeBadge }}">{{ $mut['type'] }}</span>
                                    </td>
                                    <td class="text-center">
                                        <span class="badge {{ $mut['channel_badge_class'] }}">
                                            {{ __('backpack::crud.device_stock.fifo.channels.' . $mut['channel_key']) }}
                                        </span>
                                    </td>
                                    <td class="small fw-semibold">{{ $mut['reference_label'] }}</td>
                                    <td class="text-center small">
                                        {{ $mut['layer_id'] ? ('#' . $mut['layer_id']) : '-' }}
                                    </td>
                                    <td class="text-end">{{ number_format($mut['qty_before'], 0, ',', '.') }}</td>
                                    <td class="text-end fw-bold {{ $changeClass }}">
                                        {{ $changeSign . number_format($mut['qty_change'], 0, ',', '.') }}
                                    </td>
                                    <td class="text-end">{{ number_format($mut['qty_after'], 0, ',', '.') }}</td>
                                    <td class="text-end small">
                                        {{ $mut['buy_price_base'] !== null ? CustomHelper::formatCurrency($mut['buy_price_base'], 'IDR') : '-' }}
                                    </td>
                                    <td class="small text-muted">{{ $mut['note'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </div>
</div>
