<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Hóa đơn bán hàng - {{ $storeName }}</title>
    <style>
        @page {
            size: auto;
            margin: 3mm;
        }

        * {
            box-sizing: border-box;
        }

        html, body {
            margin: 0;
            padding: 0;
            background: #ffffff;
            color: #000000;
            font-family: Arial, Helvetica, "DejaVu Sans", sans-serif;
            font-size: 12px;
            line-height: 1.35;
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
        }

        .receipt {
            width: 100%;
            max-width: 100%;
            margin: 0 auto;
            padding: 2mm 1mm;
        }

        .center {
            text-align: center;
        }

        .right {
            text-align: right;
        }

        .bold {
            font-weight: 700;
        }

        .store-name {
            font-size: 16px;
            font-weight: 800;
            letter-spacing: 0.08em;
            text-transform: uppercase;
            margin: 0;
        }

        .store-meta {
            margin: 2px 0 0;
            font-size: 10.5px;
            line-height: 1.3;
        }

        .divider {
            border: 0;
            border-top: 1px dashed #000000;
            margin: 2.5mm 0;
        }

        .receipt-title {
            font-size: 14px;
            font-weight: 800;
            text-transform: uppercase;
            margin: 0 0 2mm;
        }

        .meta-row {
            display: flex;
            justify-content: space-between;
            gap: 8px;
            font-size: 11px;
            margin-bottom: 1mm;
        }

        .branch-heading {
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            margin: 2mm 0 1mm;
            padding-bottom: 1mm;
            border-bottom: 1px dotted #000000;
        }

        table.items-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 11px;
        }

        table.items-table th {
            text-align: left;
            font-weight: 700;
            padding: 1.5mm 1mm;
            border-bottom: 1px solid #000000;
            white-space: nowrap;
        }

        table.items-table td {
            padding: 1.5mm 1mm;
            vertical-align: top;
            border-bottom: 1px dotted #cccccc;
        }

        table.items-table tr:last-child td {
            border-bottom: 0;
        }

        .col-qty {
            text-align: center !important;
            white-space: nowrap;
            width: 12%;
        }

        .col-price,
        .col-total {
            text-align: right !important;
            white-space: nowrap;
            font-variant-numeric: tabular-nums;
        }

        .item-name {
            font-weight: 600;
            word-break: break-word;
        }

        .item-code {
            font-size: 10px;
            margin-top: 1px;
        }

        .branch-subtotal {
            display: flex;
            justify-content: space-between;
            gap: 8px;
            font-size: 11px;
            font-weight: 700;
            margin-top: 1.5mm;
            padding-top: 1mm;
            border-top: 1px dotted #000000;
        }

        .summary-row {
            display: flex;
            justify-content: space-between;
            align-items: baseline;
            gap: 8px;
            font-size: 12px;
            margin-bottom: 1.2mm;
            font-variant-numeric: tabular-nums;
        }

        .summary-total {
            font-size: 15px;
            font-weight: 800;
            margin-top: 1.5mm;
            margin-bottom: 0;
        }

        .qr-section {
            margin-top: 2.5mm;
        }

        .qr-block {
            text-align: center;
            padding: 2mm 0;
            page-break-inside: avoid;
            break-inside: avoid;
        }

        .qr-block + .qr-block {
            border-top: 1px dashed #000000;
            margin-top: 2mm;
            padding-top: 3mm;
        }

        .qr-heading {
            font-size: 12px;
            font-weight: 800;
            text-transform: uppercase;
            margin: 0 0 1mm;
        }

        .qr-sub {
            font-size: 11px;
            font-weight: 700;
            margin: 0 0 1.5mm;
        }

        .qr-img {
            display: block;
            width: 100%;
            max-width: 56mm;
            height: auto;
            margin: 1.5mm auto 2mm;
            object-fit: contain;
        }

        .bank-meta {
            font-size: 11px;
            line-height: 1.4;
            word-break: break-word;
        }

        .bank-meta p {
            margin: 0.5mm 0;
        }

        .footer {
            text-align: center;
            margin-top: 2mm;
            font-size: 11px;
        }

        .footer .policy {
            font-weight: 700;
            margin: 0 0 1mm;
        }

        .footer .thanks {
            margin: 0;
        }
    </style>
</head>
<body>
    <div class="receipt">
        <div class="center">
            <h1 class="store-name">{{ $storeName }}</h1>
            @if(($isMultiBranch ?? false) && !($hasMultipleBranchesInCart ?? false) && !empty($branchInvoices[0]['branch_name']))
                <p class="store-meta bold">{{ $branchInvoices[0]['branch_name'] }}</p>
            @endif
            @if(!empty($storeInfo['address']))
                <p class="store-meta">{{ $storeInfo['address'] }}</p>
            @endif
            @if(!empty($storeInfo['hotline']))
                <p class="store-meta">Hotline: {{ $storeInfo['hotline'] }}</p>
            @endif
        </div>

        <hr class="divider">

        <h2 class="receipt-title center">Hóa đơn thanh toán</h2>

        <div class="meta-row">
            <span>Thời gian:</span>
            <span class="bold">{{ $printedAt }}</span>
        </div>
        @if(!empty($cashierName))
            <div class="meta-row">
                <span>Thu ngân:</span>
                <span class="bold">{{ $cashierName }}</span>
            </div>
        @endif

        <hr class="divider">

        @foreach($branchInvoices as $branchInvoice)
            @if($hasMultipleBranchesInCart)
                <div class="branch-heading">{{ $branchInvoice['branch_name'] }}</div>
            @endif

            <table class="items-table">
                <thead>
                    <tr>
                        <th>Sản phẩm</th>
                        <th class="col-qty">SL</th>
                        <th class="col-price">Đ.giá</th>
                        <th class="col-total">T.tiền</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($branchInvoice['items'] as $item)
                        <tr>
                            <td>
                                <div class="item-name">{{ $item['name'] }}</div>
                                <div class="item-code">#{{ $item['public_id_display'] }}</div>
                            </td>
                            <td class="col-qty">{{ $item['quantity'] }}</td>
                            <td class="col-price">{{ number_format($item['unit_price'], 0, ',', '.') }}</td>
                            <td class="col-total bold">{{ number_format($item['line_total'], 0, ',', '.') }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>

            @if($hasMultipleBranchesInCart)
                <div class="branch-subtotal">
                    <span>Tạm tính {{ $branchInvoice['branch_name'] }} ({{ $branchInvoice['items_count'] }} SP):</span>
                    <span>{{ number_format($branchInvoice['subtotal'], 0, ',', '.') }} đ</span>
                </div>
            @endif
        @endforeach

        <hr class="divider">

        <div class="summary-row">
            <span>Tổng số lượng:</span>
            <span class="bold">{{ number_format($totalQuantity) }} SP</span>
        </div>
        <div class="summary-row summary-total">
            <span>TỔNG CỘNG:</span>
            <span>{{ number_format($grandTotal, 0, ',', '.') }} đ</span>
        </div>

        <hr class="divider">

        <div class="qr-section">
            @foreach($payments as $payment)
                <div class="qr-block">
                    <p class="qr-heading">Quét mã QR chuyển khoản</p>
                    @if($hasMultipleBranchesInCart)
                        <p class="qr-sub">{{ $payment['branch_name'] }} — {{ $payment['amount_text'] }}</p>
                    @endif
                    <img
                        src="{{ $payment['qr_url'] }}"
                        alt="QR chuyển khoản {{ $payment['branch_name'] ?? $storeName }}"
                        class="qr-img"
                    >
                    <div class="bank-meta">
                        <p class="bold">{{ $payment['bank_name'] }}</p>
                        <p>STK: <span class="bold">{{ $payment['account_number'] }}</span></p>
                        <p>Chủ TK: <span class="bold">{{ $payment['account_name'] }}</span></p>
                        <p>Số tiền: <span class="bold">{{ $payment['amount_text'] }}</span></p>
                        <p>Nội dung: <span class="bold">{{ $payment['payment_content'] }}</span></p>
                    </div>
                </div>
            @endforeach
        </div>

        <hr class="divider">

        <div class="footer">
            <p class="policy">Hàng đã mua không đổi trả</p>
            <p class="thanks">Cảm ơn quý khách và hẹn gặp lại!</p>
        </div>
    </div>
</body>
</html>
