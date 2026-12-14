<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <style>
        @page { margin: 16mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 10pt; color: #14171A; }
        h1 { font-size: 16pt; margin: 0 0 2px; }
        h2 { font-size: 10.5pt; margin: 14px 0 4px; }
        .muted { color: #565E64; font-size: 8.5pt; }
        .head { border-bottom: 2px solid #0E6E4E; padding-bottom: 8px; margin-bottom: 14px; }
        table { width: 100%; border-collapse: collapse; margin-bottom: 12px; }
        th { text-align: left; font-size: 8pt; text-transform: uppercase; color: #565E64; border-bottom: 1px solid #D8D8D0; padding: 5px 0; }
        td { padding: 6px 0; border-bottom: 1px solid #ECECE7; vertical-align: top; }
        .right { text-align: right; }
        .num { font-family: DejaVu Sans Mono, monospace; }
        .total { font-size: 14pt; font-weight: bold; color: #0E6E4E; }
        .box { border: 1px solid #D8D8D0; border-radius: 6px; padding: 8px 10px; margin-bottom: 12px; }
        .badge { display: inline-block; padding: 2px 8px; border-radius: 10px; background: #E3F1EA; color: #0E6E4E; font-size: 8.5pt; font-weight: bold; }
    </style>
</head>
<body>
@php
    $fmt = fn ($value) => '$ '.number_format((int) $value, 0, ',', '.');
    $date = fn ($value) => $value?->copy()->timezone('America/Bogota')->format('d/m/Y');
    $buyer = $invoice->buyer ?? [];
    $balance = $invoice->balance();
@endphp

<div class="head">
    <h1>Factura de membresía {{ $invoice->number }}</h1>
    <div class="muted">{{ $platformName }} · Membresía de la plataforma</div>
</div>

<table>
    <tr>
        <td style="width: 55%">
            <div class="muted">Facturado a</div>
            <strong>{{ $buyer['name'] ?? ($invoice->company->legal_name ?: $invoice->company->name) }}</strong><br>
            @if (! empty($buyer['id_number']))
                {{ $buyer['id_type'] ?? 'NIT' }} {{ $buyer['id_number'] }}{{ ! empty($buyer['check_digit']) ? '-'.$buyer['check_digit'] : '' }}<br>
            @endif
            @if (! empty($buyer['address']))
                {{ $buyer['address'] }}{{ ! empty($buyer['municipality']['name']) ? ', '.$buyer['municipality']['name'] : '' }}<br>
            @endif
            {{ $buyer['email'] ?? $invoice->company->email }}
        </td>
        <td class="right">
            <div class="muted">Emitida el</div>
            {{ $date($invoice->issued_at) }}<br>
            @if ($invoice->due_at)
                <span class="muted">Vence el</span> {{ $date($invoice->due_at) }}<br>
            @endif
            <span class="badge">{{ $invoice->statusLabel() }}</span>
        </td>
    </tr>
</table>

<table>
    <thead>
        <tr>
            <th>Concepto</th>
            <th>Periodo</th>
            <th class="right">Valor</th>
        </tr>
    </thead>
    <tbody>
        <tr>
            <td>{{ $invoice->concept }}</td>
            <td>
                @if ($invoice->period_starts_at && $invoice->period_ends_at)
                    {{ $date($invoice->period_starts_at) }} al {{ $date($invoice->period_ends_at->copy()->subDay()) }}
                @else
                    —
                @endif
            </td>
            <td class="right num">{{ $fmt($invoice->total) }}</td>
        </tr>
    </tbody>
</table>

<table>
    <tr>
        <td class="right" style="border: 0">Base</td>
        <td class="right num" style="border: 0; width: 30%">{{ $fmt($invoice->subtotal) }}</td>
    </tr>
    <tr>
        <td class="right" style="border: 0">IVA ({{ rtrim(rtrim(number_format((float) $invoice->tax_rate, 2, ',', '.'), '0'), ',') }} %)</td>
        <td class="right num" style="border: 0">{{ $fmt($invoice->tax_total) }}</td>
    </tr>
    <tr>
        <td class="right" style="border: 0">Total ({{ $invoice->currency }})</td>
        <td class="right total num" style="border: 0">{{ $fmt($invoice->total) }}</td>
    </tr>
</table>

@if ($charges->isNotEmpty())
    <h2>Pagos</h2>
    <table>
        <thead>
            <tr>
                <th>Fecha</th>
                <th>Medio</th>
                <th>Referencia</th>
                <th class="right">Valor</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($charges as $charge)
                <tr>
                    <td>{{ $date($charge->paid_at) }}</td>
                    <td>{{ $charge->meansLabel() ?? (\App\Models\MembershipCharge::METHOD_LABELS[$charge->method] ?? $charge->method) }}</td>
                    <td class="num">{{ $charge->external_reference ?: $charge->reference }}</td>
                    <td class="right num">{{ $fmt($charge->amount) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
@endif

@if ($notes->isNotEmpty())
    <h2>Notas crédito</h2>
    <table>
        <thead>
            <tr>
                <th>Número</th>
                <th>Motivo</th>
                <th class="right">Valor</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($notes as $note)
                <tr>
                    <td class="num">{{ $note->number }}</td>
                    <td>{{ $note->modeLabel() }} · {{ $note->reason }}</td>
                    <td class="right num">{{ $fmt($note->amount) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
@endif

<table>
    <tr>
        <td class="right" style="border: 0">{{ $balance < 0 ? 'Por devolver' : 'Saldo pendiente' }}</td>
        <td class="right total num" style="border: 0; width: 30%">{{ $fmt(abs($balance)) }}</td>
    </tr>
</table>

<div class="box muted">
    @if ($document && $document->full_number)
        Factura electrónica {{ $document->full_number }} · {{ $document->statusLabel() }}
        @if ($document->cufe)
            <br>CUFE: <span class="num">{{ $document->cufe }}</span>
        @endif
        <br>
    @else
        Este documento resume el cobro de la membresía. La factura electrónica la entrega el proveedor tecnológico cuando queda validada.
        <br>
    @endif
    @if ($supportEmail)
        Dudas: {{ $supportEmail }}.
    @endif
</div>
</body>
</html>
