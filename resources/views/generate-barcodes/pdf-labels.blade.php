<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>{{ $batch->batch_code }}</title>
    <style>
        @page { margin: 2mm; }
        * { box-sizing: border-box; }
        body { margin: 0; padding: 0; font-family: DejaVu Sans, sans-serif; }
        .label {
            width: 100%;
            height: 100%;
            page-break-after: always;
            display: table;
            text-align: center;
        }
        .label:last-child { page-break-after: auto; }
        .inner {
            display: table-cell;
            vertical-align: middle;
            padding: 1.5mm;
        }
        .barcode img {
            max-width: 95%;
            height: auto;
            max-height: {{ max(8, (float) $template->height_mm * 0.55) }}mm;
        }
        .serial {
            margin-top: 1.2mm;
            font-size: {{ max(7, min(11, (float) $template->height_mm * 0.22)) }}pt;
            font-weight: bold;
            letter-spacing: 0.3px;
            word-break: break-all;
        }
    </style>
</head>
<body>
@foreach ($items as $item)
    <div class="label">
        <div class="inner">
            <div class="barcode">
                <img src="{{ $item['barcode'] }}" alt="{{ $item['serial'] }}">
            </div>
            <div class="serial">{{ $item['serial'] }}</div>
        </div>
    </div>
@endforeach
</body>
</html>
