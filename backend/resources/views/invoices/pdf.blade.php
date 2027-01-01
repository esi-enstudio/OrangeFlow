<!doctype html>
<html>
<head>
    <meta charset="utf-8">
    <title>{{ $invoice->invoice_number }}</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; color: #18181b; font-size: 12px; margin: 32px; }
        .header { border-bottom: 2px solid #ea580c; padding-bottom: 16px; margin-bottom: 24px; }
        .title { font-size: 28px; font-weight: bold; color: #ea580c; }
        .grid { width: 100%; border-collapse: collapse; }
        .grid td { width: 50%; vertical-align: top; padding: 4px 0; }
        table.items { width: 100%; border-collapse: collapse; margin-top: 24px; }
        table.items th { background: #18181b; color: #fff; text-align: left; padding: 10px; }
        table.items td { border-bottom: 1px solid #e4e4e7; padding: 10px; }
        .totals { width: 320px; margin-left: auto; margin-top: 16px; }
        .totals td { padding: 6px 8px; }
        .total { border-top: 2px solid #18181b; font-size: 16px; font-weight: bold; }
        .muted { color: #71717a; }
    </style>
</head>
<body>
    <div class="header">
        <div class="title">{{ $invoice->distributor_name }}</div>
        <div class="muted">Invoice {{ $invoice->invoice_number }}</div>
    </div>

    <table class="grid">
        <tr>
            <td>
                <strong>Bill To</strong><br>
                {{ $invoice->house_snapshot['name'] ?? 'House' }}<br>
                {{ $invoice->house_snapshot['address'] ?? '' }}<br>
                {{ $invoice->house_snapshot['email'] ?? '' }}
            </td>
            <td>
                <strong>Invoice Details</strong><br>
                Invoice Date: {{ $invoice->issued_at?->format('Y-m-d') }}<br>
                Payment Date: {{ $invoice->payment_date?->format('Y-m-d') }}<br>
                Transaction ID: {{ $invoice->transaction_id }}
            </td>
        </tr>
    </table>

    <table class="items">
        <thead>
            <tr>
                <th>Plan</th>
                <th>Billing Period</th>
                <th>Amount</th>
            </tr>
        </thead>
        <tbody>
            <tr>
                <td>{{ $invoice->plan_snapshot['name'] ?? 'Subscription plan' }}</td>
                <td>
                    {{ $invoice->billing_period_start?->format('Y-m-d') }} -
                    {{ $invoice->billing_period_end?->format('Y-m-d') }}
                </td>
                <td>{{ $invoice->currency }} {{ number_format((float) $invoice->subtotal, 2) }}</td>
            </tr>
        </tbody>
    </table>

    <table class="totals">
        <tr><td>Subtotal</td><td>{{ $invoice->currency }} {{ number_format((float) $invoice->subtotal, 2) }}</td></tr>
        <tr><td>Discount</td><td>- {{ $invoice->currency }} {{ number_format((float) $invoice->discount, 2) }}</td></tr>
        <tr><td>Tax</td><td>{{ $invoice->currency }} {{ number_format((float) $invoice->tax, 2) }}</td></tr>
        <tr class="total"><td>Total</td><td>{{ $invoice->currency }} {{ number_format((float) $invoice->total, 2) }}</td></tr>
        <tr><td>Paid Amount</td><td>{{ $invoice->currency }} {{ number_format((float) $invoice->paid_amount, 2) }}</td></tr>
    </table>

    <p class="muted">
        Payment Method: {{ $invoice->payment_method_snapshot['name'] ?? 'Manual payment' }}
    </p>
</body>
</html>
