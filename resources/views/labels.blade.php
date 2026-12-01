@php
    $w = $size['w']; $h = $size['h']; $fs = $size['fs']; $isSheet = $size['cols'] > 1;
@endphp
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <title>ملصقات الباركود</title>
    <style>
        @if ($isSheet)
            @page { size: A4; margin: 0; }
        @else
            @page { size: {{ $w }}mm {{ $h }}mm; margin: 0; }
        @endif
        * { box-sizing: border-box; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        body { margin: 0; font-family: Tahoma, Arial, sans-serif; color: #000; background: #fff; }
        .toolbar { padding: 10px; text-align: center; background: #f4f4f5; border-bottom: 1px solid #ddd; }
        .toolbar button { padding: 6px 18px; font-size: 14px; cursor: pointer; }
        .warn { margin: 8px auto; max-width: 600px; padding: 8px 12px; background: #fef3c7; border: 1px solid #f59e0b; color: #92400e; font-size: 13px; }
        .sheet { @if ($isSheet) display: grid; grid-template-columns: repeat({{ $size['cols'] }}, {{ $w }}mm); @endif }
        .label {
            width: {{ $w }}mm; height: {{ $h }}mm; padding: 1.2mm 1.6mm; overflow: hidden;
            display: flex; flex-direction: column; justify-content: space-between;
            font-size: {{ $fs }}px; line-height: 1.15;
            @if (! $isSheet) page-break-after: always; break-after: page; @endif
        }
        .store { text-align: center; font-size: .8em; color: #333; }
        .name { font-weight: bold; text-align: center; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
        .bars { flex: 1; min-height: 0; margin: 1mm 0 .5mm; }
        .code { text-align: center; font-family: 'Courier New', monospace; font-size: .95em; letter-spacing: .08em; }
        .price { text-align: center; font-size: 1.6em; font-weight: bold; }
        @media print { .toolbar, .warn { display: none; } }
    </style>
</head>
<body>
    <div class="toolbar">
        <button onclick="window.print()">🖨️ طباعة ({{ count($labels) }} ملصق)</button>
        <span style="margin-inline-start:12px;color:#555">{{ $size['name'] }} — اضبط الطابعة على نفس المقاس وبدون هوامش</span>
    </div>

    @if ($skipped)
        <div class="warn">لم تُطبع ملصقات لهذه الأصناف: {{ implode('، ', $skipped) }}</div>
    @endif

    <div class="sheet">
        @foreach ($labels as $l)
            <div class="label">
                @if ($store)<div class="store">{{ $store }}</div>@endif
                <div class="name">{{ $l['name'] }}</div>
                <div class="bars">{!! $l['svg'] !!}</div>
                <div class="code">{{ $l['text'] }}</div>
                @if ($showPrice)<div class="price">₪{{ number_format($l['price'], 2) }}</div>@endif
            </div>
        @endforeach
    </div>

    @if (count($labels))
        <script>window.addEventListener('load', function () { setTimeout(function () { window.print(); }, 400); });</script>
    @endif
</body>
</html>
