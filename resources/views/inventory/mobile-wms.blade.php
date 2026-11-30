@extends('layouts.app')

@section('title', 'Mobile Handheld WMS & ZPL Label Printer - Restaurant Management System')

@push('styles')
    @vite('resources/css/modules/mobile-wms.css')
@endpush

@push('blade-data')
<script>
    window.MobileWmsConfig = Object.freeze({
        csrfToken: @json(csrf_token()),
        routes: {
            scan: @json(route('inventory.api.mobile-wms.scan')),
            execute: @json(route('inventory.api.mobile-wms.execute')),
            renderZpl: @json(route('inventory.api.zpl.render')),
        }
    });
</script>
@endpush

@push('scripts')
    @vite('resources/js/modules/mobile-wms.js')
@endpush

@section('content')
<div class="wms-shell" id="mobileWmsRoot">
    <div class="wms-header-card">
        <div>
            <h1 class="hr-parent-title" style="margin:0;">
                <i class="ph ph-device-mobile-camera" aria-hidden="true"></i>
                <span>Mobile Handheld WMS &amp; ZPL Label Terminal</span>
            </h1>
            <p class="hr-parent-subtitle" style="margin:4px 0 0;">High-contrast shop-floor barcode scanner terminal for Quick Receive, Bin Putaway, Picking, Blind Cycle Counts &amp; Zebra ZPL sticker output ({{ $activeBranchName ?? 'Active Branch' }}).</p>
        </div>
        <button type="button" class="hr-btn hr-btn-secondary" onclick="window.location.href='{{ route('inventory.warehouses') }}'">
            <i class="ph ph-arrow-left" aria-hidden="true"></i> Back to Warehouses
        </button>
    </div>

    <div class="wms-mode-grid" role="group" aria-label="Scanner Operation Modes">
        <button type="button" class="wms-mode-btn active" data-wms-mode="QUICK_RECEIVE">Quick Receive + ZPL</button>
        <button type="button" class="wms-mode-btn" data-wms-mode="PUTAWAY">Bin Putaway</button>
        <button type="button" class="wms-mode-btn" data-wms-mode="QUICK_PICK">Quick Pick</button>
        <button type="button" class="wms-mode-btn" data-wms-mode="CYCLE_COUNT_SCAN">Cycle Count Scan</button>
    </div>

    <div id="wmsStatusBanner" class="is-hidden" role="status" style="padding:12px 16px;border-radius:10px;border:2px solid #16a34a;font-weight:700;"></div>

    <div class="wms-scan-card">
        <div>
            <label for="wmsBarcodeInput" style="display:block;font-size:0.9rem;font-weight:800;margin-bottom:6px;">Hardware Barcode / RFID / Bin Scanner Input</label>
            <div style="display:flex;gap:10px;flex-wrap:wrap;">
                <input type="text" id="wmsBarcodeInput" class="wms-scan-input" style="flex:1;min-width:220px;" aria-label="Barcode or Bin Scanner Input" placeholder="Scan Item Barcode, SKU, Serial, or Bin Code + Enter...">
                <button type="button" class="hr-btn hr-btn-primary wms-touch-cta" id="btnWmsLookup">Lookup Scan</button>
            </div>
        </div>

        <div id="wmsScannedItemInfo" style="padding:10px 12px;border-radius:8px;background:#f8fafc;border:1px solid #cbd5e1;font-weight:600;font-size:0.9rem;">
            Ready to scan barcode or enter SKU below.
        </div>

        <div class="wms-form-grid">
            <div>
                <label for="wmsSkuInput" style="display:block;font-size:0.84rem;font-weight:700;margin-bottom:4px;">Item SKU</label>
                <input type="text" id="wmsSkuInput" class="hr-input wms-touch-input" aria-label="WMS Item SKU" placeholder="e.g. BEEF-01">
            </div>
            <div>
                <label for="wmsQtyInput" style="display:block;font-size:0.84rem;font-weight:700;margin-bottom:4px;">Quantity</label>
                <input type="number" step="0.0001" min="0" id="wmsQtyInput" class="hr-input wms-touch-input" aria-label="WMS Quantity" value="1">
            </div>
            <div>
                <label for="wmsWarehouseSelect" style="display:block;font-size:0.84rem;font-weight:700;margin-bottom:4px;">Warehouse Facility</label>
                <select id="wmsWarehouseSelect" class="hr-input wms-touch-input" aria-label="WMS Warehouse">
                    <option value="">Default Branch Warehouse</option>
                    @foreach($warehouses ?? [] as $wh)
                        <option value="{{ $wh['id'] ?? '' }}">{{ $wh['code'] ?? '' }} — {{ $wh['name'] ?? '' }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="wmsBinCode" style="display:block;font-size:0.84rem;font-weight:700;margin-bottom:4px;">Target / Source Bin Code</label>
                <input type="text" id="wmsBinCode" class="hr-input wms-touch-input" aria-label="WMS Bin Code" placeholder="e.g. RACK-A1-B2">
            </div>
            <div>
                <label for="wmsLotNo" style="display:block;font-size:0.84rem;font-weight:700;margin-bottom:4px;">Batch / Lot #</label>
                <input type="text" id="wmsLotNo" class="hr-input wms-touch-input" aria-label="WMS Batch or Lot Number" placeholder="Optional Lot #">
            </div>
            <div>
                <label for="wmsExpiryDate" style="display:block;font-size:0.84rem;font-weight:700;margin-bottom:4px;">Expiry Date</label>
                <input type="date" id="wmsExpiryDate" class="hr-input wms-touch-input" aria-label="WMS Expiry Date">
            </div>
        </div>

        <div id="wmsCycleSessionWrap" class="is-hidden">
            <label for="wmsCycleSessionId" style="display:block;font-size:0.84rem;font-weight:700;margin-bottom:4px;">Cycle Count Session</label>
            <select id="wmsCycleSessionId" class="hr-input wms-touch-input" aria-label="Cycle Count Session">
                <option value="">Latest Active Session</option>
                @foreach($sessions ?? [] as $cs)
                    <option value="{{ $cs->id }}">{{ $cs->count_number }} ({{ $cs->status }})</option>
                @endforeach
            </select>
        </div>

        <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end;">
            <button type="button" class="hr-btn hr-btn-primary wms-touch-cta" id="btnWmsExecute" style="flex:1;min-width:200px;">Execute Handheld Action</button>
            <div>
                <label for="wmsLabelTypeSelect" style="display:block;font-size:0.78rem;font-weight:700;margin-bottom:4px;">ZPL Label Type</label>
                <select id="wmsLabelTypeSelect" class="hr-input" aria-label="ZPL Label Type">
                    <option value="ITEM">Item Sticker (2x1)</option>
                    <option value="LOT">Lot / Expiry (4x2)</option>
                    <option value="BIN">Bin Location (4x2)</option>
                </select>
            </div>
            <div>
                <label for="wmsZplCopies" style="display:block;font-size:0.78rem;font-weight:700;margin-bottom:4px;">Copies</label>
                <input type="number" min="1" max="500" id="wmsZplCopies" class="hr-input" aria-label="ZPL Copies" value="1" style="max-width:90px;">
            </div>
            <button type="button" class="hr-btn hr-btn-secondary wms-touch-cta" id="btnPrintZplLabel">Generate ZPL II</button>
        </div>
    </div>

    <div id="wmsZplPanel" class="hr-card is-hidden" style="padding:16px;">
        <h2 style="margin:0 0 8px;font-size:0.95rem;font-weight:800;">Generated Zebra ZPL II Command Stream</h2>
        <pre id="wmsZplOutput" class="wms-zpl-preview"></pre>
    </div>
</div>
@endsection

