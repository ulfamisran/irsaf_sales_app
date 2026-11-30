@unless(!empty($embedded))
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ __('Invoice') }} {{ $sale->invoice_number }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
@endunless
    <style>
        @media print {
            .no-print { display: none !important; }
            body { background: white !important; }
        }

        /* Print-friendly invoice layout (match requested format) */
        :root{
            --ink:#000000;
            --muted:#000000;
            --border:#000000;
            --light:#f3f4f6;
            --paid:#000000;
            --unpaid:#000000;
            --font-scale: 1.35;
            --font-weight-base: 700;
            --print-font: "Arial", "Helvetica Neue", "Segoe UI", sans-serif;
        }
        /* Continuous paper landscape: 11.5in x 9.5in — margin cukup besar agar tidak terpotong printer */
        @if(empty($embedded))
        @page { size: 11.5in 9.5in; margin: 14mm 12mm; }
        @endif
        body { color: var(--ink); }
        .inv-page{
            width: 100%;
            max-width: 11.5in;
            margin: 0 auto;
            background: #fff;
            padding: 0;
            font-family: var(--print-font);
        }
        .inv-page, .inv-page *{
            font-family: var(--print-font) !important;
            font-weight: var(--font-weight-base);
        }
        .inv-card{
            border: 1px solid #e5e7eb;
            border-radius: 12px;
            background: #fff;
            padding: 14px 14px 12px;
        }
        @media print{
            .inv-card{ border: none; border-radius: 0; padding: 0; }
            :root{ --font-scale: 2.2; }
            html, body{
                margin: 0 !important;
                padding: 0 !important;
                width: 100% !important;
                max-width: 100% !important;
            }
            body{
                margin: 0 !important;
                color: #000 !important;
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
                font-family: "Arial", "Helvetica Neue", "Segoe UI", sans-serif !important;
            }
            .inv-page, .inv-page *{
                font-family: "Arial", "Helvetica Neue", "Segoe UI", sans-serif !important;
                font-weight: 700 !important;
                color: #000 !important;
            }
            .inv-page{
                padding: 0 !important;
                width: 100% !important;
                max-width: 100% !important;
                margin: 0 auto !important;
                padding-left: 0 !important;
                padding-right: 0 !important;
            }
            .inv-card{
                min-height: auto;
                display: block;
            }
            /* Let browser decide where to break pages (target: max 2 pages). */
            .inv-section{ page-break-before: auto; }
            .inv-header-duplicate{
                display: block;
                page-break-before: always;
                padding-top: 6mm;
                break-inside: avoid;
            }
            /* Ensure content can flow across multiple printed pages */
            table{ page-break-inside: auto; break-inside: auto; }
            tr{ page-break-inside: avoid; break-inside: avoid; }
            .inv-table th, .inv-table td{
                padding: 0.25px 0.8px;
                line-height: 0.88;
                vertical-align: top;
                height: auto;
            }
            /* Hard-force: some printers/browsers ignore vertical-align unless !important */
            .inv-table th, .inv-table td,
            .inv-table td.center, .inv-table td.num{
                vertical-align: top !important;
            }
            .inv-totals td{ padding: 2px 2px; }
            .inv-pay-summary .row{ padding: 1px 0; }
            .inv-sign{ margin-top: 10px; }

            /* Make terbilang text more prominent (but keep overall invoice sizing stable). */
            .inv-terbilang .label{ font-size: calc(12px * var(--font-scale)); }
            .inv-terbilang .words{ font-size: calc(12px * var(--font-scale)); line-height: 1.1; }

            /* Move "Terbilang" block to the next printed page. */
            .inv-bottom{
                display: block;
                flex-direction: column;
                gap: 6px;
            }
            .inv-totals{
                order: 1;
                width: 100%;
                flex: 0 0 auto;
            }
            .inv-terbilang{
                order: 2;
                width: 100%;
                display: block;
                page-break-before: auto;
                break-before: auto;
            }

            /* Make description lines tighter (reduce extra height). */
            .inv-desc{
                line-height: 0.88;
                padding-top: 0 !important;
                padding-bottom: 0 !important;
                white-space: normal;
            }
            .inv-extra-desc{
                white-space: pre-line;
            }
            .inv-desc > div{
                margin: 0 !important;
                padding: 0 !important;
                line-height: 0.88;
            }
            .inv-desc .sku,
            .inv-desc .muted,
            .inv-desc .sku div{
                line-height: 0.88;
            }
            .inv-desc .sku,
            .inv-desc .muted{
                display: block;
                min-height: 0;
            }
        }
        .inv-top{
            display:flex;
            align-items:flex-start;
            justify-content:space-between;
            gap: 14px;
            margin-bottom: 6px;
        }
        .inv-header-duplicate{
            display: none;
        }
        .inv-company{
            display:flex;
            flex-direction: column;
            gap: 0;
            align-items:flex-start;
            min-width: 55%;
        }
        .inv-logo{
            width: auto;
            height: auto;
            border: 0;
            background: transparent;
            display:flex;
            align-items:center;
            justify-content:center;
            font-weight: 900;
            letter-spacing: .5px;
            color:#000;
            flex: 0 0 auto;
        }
        .inv-logo img{ max-width: 100%; max-height: 42px; display:block; }
        .inv-co-name{ font-weight: 800; font-size: calc(15px * var(--font-scale)); line-height: 1.1; color: var(--ink); }
        .inv-co-line{ font-size: calc(11px * var(--font-scale)); color: var(--ink); line-height: 1.15; }
        .inv-co-muted{ font-size: calc(11px * var(--font-scale)); color: var(--muted); line-height: 1.15; }

        .inv-meta{
            text-align:right;
            min-width: 40%;
        }
        .inv-meta .title{ font-weight: 900; font-size: calc(16px * var(--font-scale)); letter-spacing: .5px; }
        .inv-meta .invno{ font-weight: 800; font-size: calc(12px * var(--font-scale)); margin-top: 1px; }
        .inv-meta .row{ font-size: calc(11px * var(--font-scale)); color: var(--ink); line-height: 1.2; }
        .inv-meta .row span{ color: var(--muted); font-weight: 700; }
        .inv-meta .status-box{
            margin-top: 4px;
            display:inline-block;
            padding: 6px 16px;
            border: 2px solid #000;
            color: #000;
            font-weight: 900;
            background: #fff;
            border-radius: 2px;
            font-size: calc(12px * var(--font-scale));
        }
        .inv-meta .status-box.unpaid{
            border-color: #000;
            color: #000;
            background: #fff;
        }
        .inv-meta .status-box.cancelled{
            border-color: #000;
            color: #000;
            background: #fff;
        }

        .inv-customer{
            font-size: calc(11px * var(--font-scale));
            margin: 6px 0 6px;
        }
        .inv-customer table{
            width: 100%;
            border-collapse: collapse;
        }
        .inv-customer td{ padding: 0; vertical-align: top; line-height: 1.2; }
        .inv-customer .lbl{ width: 62px; color: var(--ink); }
        .inv-customer .colon{ width: 10px; }
        .inv-customer .val{ color: var(--ink); }
        .inv-customer .trx{ margin-top: 3px; font-weight: 700; color: var(--ink); }
        .inv-customer .trx .muted{ font-weight: 700; color: var(--muted); }

        .inv-table{
            width: 100%;
            border-collapse: collapse;
            font-size: calc(11px * var(--font-scale));
        }
        .inv-table th, .inv-table td{
            border: 1px solid var(--border);
            padding: 4px 5px;
            line-height: 1.15;
        }
        .inv-table thead th{
            background: #fff;
            font-weight: 800;
            text-align: center;
        }
        .inv-table .num{ text-align: right; white-space: nowrap; }
        .inv-table .center{ text-align: center; }
        .inv-desc{ white-space: pre-line; }
        .inv-desc .sku{ font-weight: 700; }
        .inv-desc .muted{ color: var(--muted); font-weight: 700; }

        .inv-bottom{
            display:flex;
            gap: 12px;
            margin-top: 6px;
            align-items: stretch;
        }
        .inv-terbilang{
            flex: 1 1 auto;
            border: 1px solid var(--border);
            padding: 6px;
            min-height: 54px;
        }
        .inv-terbilang .label{ font-weight: 800; margin-bottom: 6px; }
        .inv-terbilang .words{ font-style: normal; font-weight: 700; }
        .inv-totals{
            flex: 0 0 40%;
        }
        .inv-totals table{
            width: 100%;
            border-collapse: collapse;
            font-size: calc(11px * var(--font-scale));
        }
        .inv-totals td{
            border: 1px solid var(--border);
            padding: 3px 5px;
            line-height: 1.15;
        }
        .inv-totals td.lbl{ color: var(--ink); }
        .inv-totals td.val{ text-align: right; white-space: nowrap; }

        .inv-section{
            margin-top: 6px;
        }
        .inv-section .label{
            font-weight: 800;
            margin-bottom: 4px;
            font-size: calc(11px * var(--font-scale));
        }
        .inv-pay-summary{
            display:flex;
            justify-content:flex-end;
            margin-top: 4px;
            font-size: calc(11px * var(--font-scale));
        }
        .inv-pay-summary .box{
            width: 280px;
        }
        .inv-pay-summary .row{
            display:flex;
            justify-content:space-between;
            padding: 2px 0;
        }
        .inv-sign{
            display:flex;
            justify-content:space-between;
            margin-top: 10px;
            font-size: calc(11px * var(--font-scale));
        }
        .inv-sign .col{
            width: 46%;
            text-align: left;
        }
        .inv-sign .col.right{
            text-align: right;
        }
        .inv-sign .name{
            margin-top: 26px;
            font-weight: 800;
        }
        /* keep name alignment following column */
    </style>
@unless(!empty($embedded))
</head>
<body class="bg-slate-100">
    <div class="no-print max-w-4xl mx-auto px-4 py-4 flex items-center justify-between">
        <a href="{{ route('sales.show', $sale) }}" class="inline-flex items-center gap-2 px-4 py-2 rounded-lg bg-slate-200 text-slate-800 hover:bg-slate-300">
            {{ __('Kembali') }}
        </a>
        <button onclick="window.print()" class="inline-flex items-center gap-2 px-4 py-2 rounded-lg bg-indigo-600 text-white hover:bg-indigo-700">
            {{ __('Print') }}
        </button>
    </div>
@endunless
    @php
        $sub = $sale->saleDetails->sum(fn($d) => (float) $d->quantity * (float) $d->price);
        $discount = (float) ($sale->discount_amount ?? 0);
        $adjustment = (float) ($sale->tax_amount ?? 0); // tampil sebagai "Penyesuaian" mengikuti format
        $exchangeDiff = $sale->releasedUnitExchangeDifference();
        $releasedExchanges = ($sale->relationLoaded('unitExchanges') ? $sale->unitExchanges : collect())
            ->filter(fn ($exchange) => $exchange->status === \App\Models\UnitExchange::STATUS_RELEASED)
            ->values();
        $grandTotal = (float) ($sale->total ?? 0);

        $totalPaid = (float) ($sale->total_paid ?? ($sale->payments?->sum(fn($p) => (float) $p->amount) ?? 0) + ($sale->tradeIns?->sum('trade_in_value') ?? 0));
        $change = max(0, $totalPaid - $grandTotal);
        $isPaid = $sale->status === \App\Models\Sale::STATUS_RELEASED && $totalPaid + 0.00001 >= $grandTotal;
        $statusText = $sale->status === \App\Models\Sale::STATUS_CANCEL ? 'DIBATALKAN' : (($sale->status === \App\Models\Sale::STATUS_OPEN || !$isPaid) ? 'BELUM LUNAS' : 'LUNAS');
        $isCancelled = $sale->status === \App\Models\Sale::STATUS_CANCEL;

        // In invoice, do not show detail lines whose price is 0.
        $detailLines = ($sale->saleDetails ?? collect())
            ->filter(fn ($d) => (float) ($d->price ?? 0) > 0)
            ->values();

        $trxAt = $sale->released_at ?? $sale->created_at ?? now();

        if (!function_exists('irsaf_terbilang')) {
            function irsaf_terbilang(int $nilai): string
            {
                $nilai = abs($nilai);
                $huruf = ["", "satu", "dua", "tiga", "empat", "lima", "enam", "tujuh", "delapan", "sembilan", "sepuluh", "sebelas"];
                if ($nilai < 12) return $huruf[$nilai];
                if ($nilai < 20) return irsaf_terbilang($nilai - 10) . " belas";
                if ($nilai < 100) return irsaf_terbilang(intdiv($nilai, 10)) . " puluh" . (($nilai % 10) ? " " . irsaf_terbilang($nilai % 10) : "");
                if ($nilai < 200) return "seratus" . (($nilai - 100) ? " " . irsaf_terbilang($nilai - 100) : "");
                if ($nilai < 1000) return irsaf_terbilang(intdiv($nilai, 100)) . " ratus" . (($nilai % 100) ? " " . irsaf_terbilang($nilai % 100) : "");
                if ($nilai < 2000) return "seribu" . (($nilai - 1000) ? " " . irsaf_terbilang($nilai - 1000) : "");
                if ($nilai < 1000000) return irsaf_terbilang(intdiv($nilai, 1000)) . " ribu" . (($nilai % 1000) ? " " . irsaf_terbilang($nilai % 1000) : "");
                if ($nilai < 1000000000) return irsaf_terbilang(intdiv($nilai, 1000000)) . " juta" . (($nilai % 1000000) ? " " . irsaf_terbilang($nilai % 1000000) : "");
                if ($nilai < 1000000000000) return irsaf_terbilang(intdiv($nilai, 1000000000)) . " miliar" . (($nilai % 1000000000) ? " " . irsaf_terbilang($nilai % 1000000000) : "");
                return irsaf_terbilang(intdiv($nilai, 1000000000000)) . " triliun" . (($nilai % 1000000000000) ? " " . irsaf_terbilang($nilai % 1000000000000) : "");
            }
        }

        $terbilang = trim(irsaf_terbilang((int) round($grandTotal)));

        $logoPath = public_path('images/logo.png');
        $fallbackLogoPath = public_path('images/invoice-logo.png');
        $logoUrl = null;
        if (file_exists($logoPath)) {
            $logoUrl = asset('images/logo.png');
        } elseif (file_exists($fallbackLogoPath)) {
            $logoUrl = asset('images/invoice-logo.png');
        }
    @endphp
    <div class="inv-page px-4 pb-8">
        <div class="inv-card">
            <div class="inv-top">
                <div class="inv-company">
                    <div class="inv-logo" aria-label="Logo">
                        @if ($logoUrl)
                            <img src="{{ $logoUrl }}" alt="{{ config('app.name', 'Logo') }}">
                        @else
                            IT
                        @endif
                    </div>
                    <div>
                        @if ($sale->isWarehouseSale())
                            <div class="inv-co-name">{{ $sale->warehouse?->name ?? config('app.name', 'IRSAF') }}</div>
                            @if ($sale->warehouse?->address)
                                <div class="inv-co-line">{{ $sale->warehouse->address }}</div>
                            @endif
                            <div class="inv-co-line">{{ __('Telepon') }}: {{ $sale->warehouse?->phone ?? '-' }}</div>
                        @else
                            <div class="inv-co-name">{{ $sale->branch?->name ?? config('app.name', 'IRSAF') }}</div>
                            @if ($sale->branch?->address)
                                <div class="inv-co-line">{{ $sale->branch->address }}</div>
                            @endif
                            <div class="inv-co-line">{{ __('Telepon') }}: {{ $sale->branch?->phone ?? '-' }}</div>
                        @endif
                    </div>
                </div>

                <div class="inv-meta">
                    <div class="title">INVOICE</div>
                    <div class="invno">{{ $sale->invoice_number }}</div>
                    <div class="row"><span>Status Bayar:</span> <strong>{{ $statusText }}</strong></div>
                    <div class="row"><span>Termin:</span> -</div>
                    <div class="row"><span>Jatuh Tempo:</span> -</div>
                    <div class="status-box {{ $isCancelled ? 'cancelled' : ($isPaid ? '' : 'unpaid') }}">{{ $isCancelled ? 'DIBATALKAN' : ($isPaid ? 'LUNAS' : 'BELUM LUNAS') }}</div>
                </div>
            </div>

            <div class="inv-customer">
                <table>
                    <tr>
                        <td class="lbl">Nama</td><td class="colon">:</td>
                        <td class="val">{{ $sale->customer?->name ?? '-' }}</td>
                    </tr>
                    <tr>
                        <td class="lbl">No. Telp</td><td class="colon">:</td>
                        <td class="val">{{ $sale->customer?->phone ?? '-' }}</td>
                    </tr>
                    <tr>
                        <td class="lbl">Alamat</td><td class="colon">:</td>
                        <td class="val">{{ $sale->customer?->address ?? '-' }}</td>
                    </tr>
                </table>
                <div class="trx">
                    <span class="muted">Transaksi</span>
                    : {{ $trxAt->translatedFormat('d F Y H:i:s') }}
                </div>
            </div>

            <table class="inv-table">
                <thead>
                    <tr>
                        <th style="width:40px;">No</th>
                        <th>Deskripsi</th>
                        <th style="width:55px;">Qty</th>
                        <th style="width:105px;">Harga Satuan</th>
                        <th style="width:75px;">Diskon</th>
                        <th style="width:105px;">Total</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($detailLines as $i => $d)
                        @php
                            $lineTotal = (float) $d->quantity * (float) $d->price;
                            $serialText = trim((string) ($d->serial_numbers ?? ''));
                        @endphp
                        <tr>
                            <td class="center">{{ $i + 1 }}</td>
                            <td class="inv-desc">
                                <div class="sku">
                                    {{ $d->product?->sku ?? '-' }}
                                    {{ $d->product?->brand ? $d->product->brand : '' }}
                                    {{ $d->product?->series ? $d->product->series : '' }}
                                </div>
                                @if ($serialText !== '')
                                    <div class="muted">{{ $serialText }}</div>
                                @endif
                                @if ($loop->first && $sale->description)
                                    <div class="inv-extra-desc">{{ $sale->description }}</div>
                                @endif
                            </td>
                            <td class="num">{{ number_format((float) $d->quantity, 2, ',', '.') }}</td>
                            <td class="num">Rp {{ number_format((float) $d->price, 0, ',', '.') }}</td>
                            <td class="num">Rp 0</td>
                            <td class="num">Rp {{ number_format($lineTotal, 0, ',', '.') }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="center">-</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>

            <div class="inv-bottom">
                <div class="inv-terbilang">
                    <div class="label">Terbilang</div>
                    <div class="words">"{{ $terbilang === '' ? '-' : $terbilang }} rupiah"</div>
                </div>
                <div class="inv-totals">
                    <table>
                        <tr>
                            <td class="lbl">Subtotal</td>
                            <td class="val">Rp {{ number_format($sub, 0, ',', '.') }}</td>
                        </tr>
                        <tr>
                            <td class="lbl">Diskon</td>
                            <td class="val">Rp {{ number_format($discount, 0, ',', '.') }}</td>
                        </tr>
                        <tr>
                            <td class="lbl">Penyesuaian</td>
                            <td class="val">Rp {{ number_format($adjustment, 0, ',', '.') }}</td>
                        </tr>
                        @if (abs($exchangeDiff) >= 0.01)
                            <tr>
                                <td class="lbl">Perubahan tukar unit</td>
                                <td class="val">Rp {{ number_format($exchangeDiff, 0, ',', '.') }}</td>
                            </tr>
                        @endif
                        <tr>
                            <td class="lbl"><strong>Total</strong></td>
                            <td class="val"><strong>Rp {{ number_format($grandTotal, 0, ',', '.') }}</strong></td>
                        </tr>
                    </table>
                </div>
            </div>

            <div class="inv-header-duplicate">
                <div class="inv-top">
                    <div class="inv-company">
                        <div class="inv-logo" aria-label="Logo">
                            @if ($logoUrl)
                                <img src="{{ $logoUrl }}" alt="{{ config('app.name', 'IRSAF') }}">
                            @else
                                IT
                            @endif
                        </div>
                        <div>
                            @if ($sale->isWarehouseSale())
                                <div class="inv-co-name">{{ $sale->warehouse?->name ?? config('app.name', 'IRSAF') }}</div>
                                @if ($sale->warehouse?->address)
                                    <div class="inv-co-line">{{ $sale->warehouse->address }}</div>
                                @endif
                                <div class="inv-co-line">{{ __('Telepon') }}: {{ $sale->warehouse?->phone ?? '-' }}</div>
                            @else
                                <div class="inv-co-name">{{ $sale->branch?->name ?? config('app.name', 'IRSAF') }}</div>
                                @if ($sale->branch?->address)
                                    <div class="inv-co-line">{{ $sale->branch->address }}</div>
                                @endif
                                <div class="inv-co-line">{{ __('Telepon') }}: {{ $sale->branch?->phone ?? '-' }}</div>
                            @endif
                        </div>
                    </div>

                    <div class="inv-meta">
                        <div class="title">INVOICE</div>
                        <div class="invno">{{ $sale->invoice_number }}</div>
                        <div class="row"><span>Status Bayar:</span> <strong>{{ $statusText }}</strong></div>
                        <div class="row"><span>Termin:</span> -</div>
                        <div class="row"><span>Jatuh Tempo:</span> -</div>
                        <div class="status-box {{ $isCancelled ? 'cancelled' : ($isPaid ? '' : 'unpaid') }}">{{ $isCancelled ? 'DIBATALKAN' : ($isPaid ? 'LUNAS' : 'BELUM LUNAS') }}</div>
                    </div>
                </div>
            </div>

            <div class="inv-section">
                <div class="label">Pembayaran</div>
                <table class="inv-table">
                    <thead>
                        <tr>
                            <th style="width:40px;">No</th>
                            <th style="width:170px;">Tanggal Pembayaran</th>
                            <th>Metode Pembayaran</th>
                            <th style="width:120px;">Nominal</th>
                        </tr>
                    </thead>
                    <tbody>
                        @php
                            $payDate = $sale->released_at ?? $sale->created_at ?? now();
                            $payIdx = 0;
                        @endphp
                        @foreach (($sale->payments ?? collect()) as $p)
                            @php
                                $pm = $p->paymentMethod;
                                $method = $pm ? strtoupper($pm->display_label) : '-';
                                $pDate = $p->created_at ?? $payDate;
                            @endphp
                            <tr>
                                <td class="center">{{ ++$payIdx }}</td>
                                <td class="center">{{ $pDate->translatedFormat('d F Y') }}</td>
                                <td>{{ $method }}</td>
                                <td class="num">Rp {{ number_format((float) $p->amount, 0, ',', '.') }}</td>
                            </tr>
                        @endforeach
                        @foreach ($sale->tradeIns ?? [] as $ti)
                            <tr>
                                <td class="center">{{ ++$payIdx }}</td>
                                <td class="center">{{ $payDate->translatedFormat('d F Y') }}</td>
                                <td>TUKAR TAMBAH ({{ $ti->brand ?? '-' }} {{ $ti->serial_number }})</td>
                                <td class="num">Rp {{ number_format((float) $ti->trade_in_value, 0, ',', '.') }}</td>
                            </tr>
                        @endforeach
                        @foreach ($releasedExchanges as $exchange)
                            @foreach ($exchange->cashFlows as $flow)
                                @php
                                    $signed = $flow->type === \App\Models\CashFlow::TYPE_OUT ? -1 * (float) $flow->amount : (float) $flow->amount;
                                    $method = $flow->paymentMethod ? strtoupper($flow->paymentMethod->display_label) : '-';
                                    $flowDate = $flow->transaction_date ?? $exchange->exchange_date ?? $payDate;
                                @endphp
                                <tr>
                                    <td class="center">{{ ++$payIdx }}</td>
                                    <td class="center">{{ $flowDate->translatedFormat('d F Y') }}</td>
                                    <td>TUKAR UNIT {{ $exchange->exchange_number }} ({{ $method }})</td>
                                    <td class="num">Rp {{ number_format($signed, 0, ',', '.') }}</td>
                                </tr>
                            @endforeach
                        @endforeach
                        @if ($payIdx === 0)
                            <tr>
                                <td colspan="4" class="center">-</td>
                            </tr>
                        @endif
                    </tbody>
                </table>

                <div class="inv-pay-summary">
                    <div class="box">
                        <div class="row"><span>Total Bayar</span><strong>Rp {{ number_format($totalPaid, 0, ',', '.') }}</strong></div>
                        <div class="row"><span>Kembali</span><strong>Rp {{ number_format($change, 0, ',', '.') }}</strong></div>
                    </div>
                </div>
            </div>

            <div class="inv-sign">
                <div class="col">
                    Customer,
                    <div class="name">{{ $sale->customer?->name ?? '-' }}</div>
                </div>
                <div class="col right">
                    Hormat Kami,
                    <div class="name">{{ $sale->user?->name ?? '-' }}</div>
                </div>
            </div>
        </div>
    </div>
@unless(!empty($embedded))
</body>
</html>
@endunless
@if (!empty($forReport))
<style>
    :root { --font-scale: 2.2 !important; }
    .inv-card { border: none !important; border-radius: 0 !important; padding: 0 !important; box-shadow: none !important; }
    .inv-header-duplicate { display: none !important; page-break-before: auto !important; break-before: auto !important; }
    @media print {
        .inv-page { width: 11.5in !important; max-width: 11.5in !important; }
    }
</style>
@endif

