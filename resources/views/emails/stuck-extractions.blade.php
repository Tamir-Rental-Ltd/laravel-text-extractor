<p>The following document extractions are still unfinished after every automatic retry (or hit the Koncile usage limit) and need manual investigation. Each one is listed again every {{ $reminderIntervalDays }} days until it is handled:</p>

<table border="1" cellpadding="8" cellspacing="0" style="border-collapse: collapse; width: 100%;">
    <thead>
        <tr style="background-color: #f2f2f2;">
            <th>ID</th>
            <th>Type</th>
            <th>Status</th>
            <th>Retries</th>
            <th>External Task ID</th>
            <th>Filename</th>
            <th>Created At</th>
            <th>Updated At</th>
        </tr>
    </thead>
    <tbody>
        @foreach ($extractions as $extraction)
            <tr>
                <td>{{ $extraction->id }}</td>
                <td>{{ $extraction->type }}</td>
                <td>{{ $extraction->status->value }}</td>
                <td>{{ $extraction->retry_attempts }}</td>
                <td>{{ $extraction->external_task_id ?? '-' }}</td>
                <td>{{ $extraction->filename }}</td>
                <td>{{ $extraction->created_at->format('Y-m-d H:i:s') }}</td>
                <td>{{ $extraction->updated_at->format('Y-m-d H:i:s') }}</td>
            </tr>
        @endforeach
    </tbody>
</table>

<p style="margin-top: 16px;">Total: {{ $total }} extraction(s)</p>

@if ($total > $extractions->count())
    <p>Only the {{ $extractions->count() }} oldest are listed above.</p>
@endif
