@php
    // Stunden wie im bisherigen Blatt: Komma, leere Zelle statt 0.
    $h = fn (float $value, bool $always = false): string => ($value == 0.0 && ! $always)
        ? ''
        : rtrim(rtrim(number_format($value, 2, ',', ''), '0'), ',');
    $signed = fn (float $value): string => ($value > 0 ? '+' : '').($h($value, true));
@endphp
<!doctype html>
<html lang="de">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Arbeitszeit {{ $employee->name }} {{ $monthLabel }}</title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; print-color-adjust: exact; -webkit-print-color-adjust: exact; }
        body { font-family: system-ui, -apple-system, 'Segoe UI', sans-serif; font-size: 11px; color: #1e293b; padding: 16px; max-width: 210mm; margin: 0 auto; }
        h1 { font-size: 18px; margin-bottom: 2px; }
        .subtitle { font-size: 12px; color: #64748b; margin-bottom: 10px; }
        .toolbar { position: fixed; top: 12px; right: 16px; }
        .toolbar button { font-size: 14px; padding: 8px 14px; border: 1px solid #cbd5e1; border-radius: 6px; background: #0f172a; color: #fff; cursor: pointer; }
        .head { display: flex; justify-content: space-between; gap: 24px; margin-bottom: 10px; font-size: 12px; }
        .head dt { color: #64748b; display: inline; }
        .head dd { display: inline; font-weight: 600; margin-right: 14px; }
        table { width: 100%; border-collapse: collapse; }
        th, td { border: 1px solid #cbd5e1; padding: 2.5px 4px; text-align: right; white-space: nowrap; }
        th { background: #f1f5f9; font-size: 10px; text-align: center; }
        td.text, th.text { text-align: left; }
        td.note { text-align: left; white-space: normal; font-size: 10px; }
        tr.weekend td { background: #f8fafc; color: #64748b; }
        tr.week-end td { border-bottom: 2px solid #64748b; }
        td.sum { font-weight: 600; }
        tr.total td { font-weight: 700; background: #f1f5f9; border-top: 2px solid #334155; }
        .negative { color: #b91c1c; }
        .signatures { display: flex; gap: 40px; margin-top: 34px; }
        .signatures div { flex: 1; border-top: 1px solid #334155; padding-top: 4px; font-size: 10px; color: #64748b; }
        .legend { margin-top: 10px; font-size: 9.5px; color: #64748b; }
        @page { size: A4 portrait; margin: 10mm; }
        @media print {
            body { padding: 0; }
            .toolbar { display: none; }
        }
    </style>
</head>
<body>
    <div class="toolbar">
        <button type="button" onclick="window.print()">Drucken / Als PDF speichern</button>
    </div>

    <h1>Arbeitszeitaufzeichnung</h1>
    <p class="subtitle">{{ $company }}</p>

    <dl class="head">
        <div>
            <dt>Name:</dt> <dd>{{ $employee->name }}</dd>
            @if ($employee->started_on)
                <dt>Eintrittsdatum:</dt> <dd>{{ $employee->started_on->format('d.m.Y') }}</dd>
            @endif
        </div>
        <div>
            <dt>Monat:</dt> <dd>{{ $monthLabel }}</dd>
            <dt>Arbeitszeit:</dt> <dd>{{ $h($sheet['weekly_target'], true) }} Std / Woche</dd>
        </div>
    </dl>

    <table>
        <thead>
            <tr>
                <th class="text" colspan="2">Tag</th>
                <th>Beginn</th>
                <th>Ende</th>
                <th>Istzeit</th>
                <th>Pause</th>
                <th>Feiert.</th>
                <th>Urlaub</th>
                <th>Krank</th>
                <th>S.Abw.</th>
                <th class="text">Anmerkung</th>
                <th>Summe</th>
                <th>Soll</th>
                <th>+/-</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($sheet['days'] as $day)
                <tr class="{{ $day['weekend'] ? 'weekend' : '' }} {{ $day['week'] ? 'week-end' : '' }}">
                    <td class="text">{{ $day['weekday'] }}</td>
                    <td>{{ (int) substr($day['date'], 8, 2) }}.</td>
                    <td>{{ $day['starts_at'] }}</td>
                    <td>{{ $day['ends_at'] }}</td>
                    <td>{{ $h($day['actual']) }}</td>
                    <td>{{ $h($day['break_hours']) }}</td>
                    <td>{{ $h($day['holiday']) }}</td>
                    <td>{{ $h($day['vacation']) }}</td>
                    <td>{{ $h($day['sick']) }}</td>
                    <td>{{ $h($day['other']) }}</td>
                    <td class="note">{{ $day['note'] ?? ($day['holiday'] > 0 ? $day['holiday_name'] : ($day['vacation'] > 0 ? trim('Urlaub '.$day['vacation_note']) : '')) }}</td>
                    @if ($day['week'])
                        <td class="sum">{{ $h($day['week']['total'], true) }}</td>
                        <td class="sum">{{ $h($day['week']['target'], true) }}</td>
                        <td class="sum {{ $day['week']['diff'] < 0 ? 'negative' : '' }}">{{ $signed($day['week']['diff']) }}</td>
                    @else
                        <td></td>
                        <td>{{ $h($day['target']) }}</td>
                        <td></td>
                    @endif
                </tr>
            @endforeach
            <tr class="total">
                <td class="text" colspan="4">Monat gesamt</td>
                <td>{{ $h($sheet['totals']['actual'], true) }}</td>
                <td></td>
                <td>{{ $h($sheet['totals']['holiday']) }}</td>
                <td>{{ $h($sheet['totals']['vacation']) }}</td>
                <td>{{ $h($sheet['totals']['sick']) }}</td>
                <td>{{ $h($sheet['totals']['other']) }}</td>
                <td></td>
                <td>{{ $h($sheet['totals']['total'], true) }}</td>
                <td>{{ $h($sheet['totals']['target'], true) }}</td>
                <td class="{{ $sheet['totals']['diff'] < 0 ? 'negative' : '' }}">{{ $signed($sheet['totals']['diff']) }}</td>
            </tr>
        </tbody>
    </table>

    <p class="legend">
        Istzeit = Ende − Beginn − Pause. Summe = Istzeit + Feiertag + Urlaub + Krank + sonstige Abwesenheit, je Woche gegen die Sollstunden.
        Alle Angaben in Stunden.
    </p>

    <div class="signatures">
        <div>Datum, Unterschrift Mitarbeiter</div>
        <div>Datum, Unterschrift Arbeitgeber</div>
    </div>
</body>
</html>
