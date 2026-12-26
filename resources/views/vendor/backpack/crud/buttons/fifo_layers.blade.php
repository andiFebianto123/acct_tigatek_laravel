@if ($crud->hasAccess('show', $entry))
    <a href="javascript:void(0)"
        onclick="showFifoLayers({{ $entry->getKey() }})"
        bp-button="fifo_layers"
        data-bs-toggle="modal"
        data-bs-target="#modal_fifo_device_stock"
        title="{{ trans('backpack::crud.device_stock.fifo.button_title') }}"
        class="btn btn-sm btn-info text-white">
        <i class="la la-layer-group"></i>
    </a>
@endif

@push('after_scripts') @if (request()->ajax()) @endpush @endif
<script>
    if (typeof showFifoLayers !== 'function') {
        function showFifoLayers(id) {
            var url = "{{ url($crud->route) }}/" + id + "/fifo-layers";
            var $modal = $('#modal_fifo_device_stock');
            var $container = $('#fifo-device-stock-content');
            var defaultTitle = @json(trans('backpack::crud.device_stock.fifo.modal_title'));
            var loadingText = @json(trans('backpack::crud.device_stock.fifo.loading'));
            var errorText = @json(trans('backpack::crud.device_stock.fifo.load_error'));

            $modal.find('.modal-title').text(defaultTitle);
            $container.html(
                '<div class="text-center py-5 text-muted">' +
                '<div class="spinner-border spinner-border-sm me-2" role="status"></div>' +
                '<span>' + loadingText + '</span>' +
                '</div>'
            );

            $.ajax({
                url: url,
                type: 'GET',
                dataType: 'json',
                success: function (res) {
                    if (res && res.status) {
                        if (res.title) {
                            $modal.find('.modal-title').text(res.title);
                        }
                        $container.html(res.html);
                    } else {
                        $container.html('<div class="alert alert-danger mb-0">' + (res && res.error ? res.error : errorText) + '</div>');
                    }
                },
                error: function (xhr) {
                    console.error('[DeviceStock FIFO] Error:', xhr);
                    var msg = (xhr.responseJSON && xhr.responseJSON.error) ? xhr.responseJSON.error : errorText;
                    $container.html('<div class="alert alert-danger mb-0">' + msg + '</div>');
                }
            });
        }
    }
</script>
@if (!request()->ajax()) @endpush @endif
