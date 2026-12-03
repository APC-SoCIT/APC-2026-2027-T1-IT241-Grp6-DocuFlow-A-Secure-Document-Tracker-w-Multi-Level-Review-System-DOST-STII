<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>DocuFlow – Audit Trail</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #111; }
        h1 { font-size: 16px; margin: 0 0 6px; }
        p { margin: 0 0 4px; }
        table { width: 100%; border-collapse: collapse; margin-top: 10px; }
        th, td { border: 1px solid #bbb; padding: 4px 6px; text-align: left; vertical-align: top; }
        th { background: #eee; }
    </style>
</head>
<body>
    <h1>DocuFlow – Audit Trail</h1>
    <p>Filters: {{ $filters }}</p>
    <p>Exported: {{ $exportedAt }}</p>
    <table>
        <thead>
            <tr>
                <th>Date and time</th>
                <th>Account name</th>
                <th>Role</th>
                <th>Action</th>
                <th>Affected Account or Document</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($rows as $row)
                <tr>
                    @foreach ($row as $cell)
                        <td>{{ $cell }}</td>
                    @endforeach
                </tr>
            @empty
                <tr><td colspan="5">No records found.</td></tr>
            @endforelse
        </tbody>
    </table>
</body>
</html>
