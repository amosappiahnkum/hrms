{{--
    The page a staff ID card's QR code opens (StaffCardScanController). Public: anyone holding the card can scan it.
    Photo to compare with the holder, whether they still work here, staff number, department and job title, and a live
    clock so a screenshot stands out. Same look as SRMS's student card page.
--}}
@php
    $initials = collect([$employee?->first_name, $employee?->last_name])->filter()->map(fn ($part) => mb_strtoupper(mb_substr($part, 0, 1)))->implode('');
    $checkedAt = now('Africa/Accra');
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ $employee ? 'Staff ID check' : 'Card not recognised' }} · {{ $company }}</title>
    <style>
        *, *::before, *::after { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 20px 16px;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
            background: #eef1f5; color: #1a202c; -webkit-font-smoothing: antialiased; }
        .card { width: 100%; max-width: 380px; background: #fff; border-radius: 14px; overflow: hidden;
            box-shadow: 0 1px 2px rgba(16, 24, 40, .06), 0 8px 24px rgba(16, 24, 40, .08); }
        .head { display: flex; align-items: center; gap: 10px; padding: 14px 18px; background: #13294b; color: #fff; }
        .head img { width: 34px; height: 34px; object-fit: contain; }
        .head .company { font-size: 14px; font-weight: 600; line-height: 1.2; }
        .head .what { font-size: 11px; letter-spacing: .08em; text-transform: uppercase; opacity: .7; margin-top: 2px; }

        .status { display: flex; align-items: center; gap: 8px; padding: 11px 18px; font-size: 14px; font-weight: 600; }
        .status .dot { width: 9px; height: 9px; border-radius: 50%; background: currentColor; flex: none; }
        .status.ok { background: #ecfdf3; color: #067647; }
        .status.warn { background: #fffaeb; color: #b54708; }
        .status.fail { background: #fef3f2; color: #b42318; }

        .body { padding: 22px 18px 6px; text-align: center; }
        .photo { width: 132px; height: 160px; margin: 0 auto; border-radius: 10px; overflow: hidden; background: #e4e7ec;
            display: flex; align-items: center; justify-content: center; font-size: 40px; font-weight: 600; color: #667085; }
        .photo img { width: 100%; height: 100%; object-fit: cover; display: block; }
        .name { margin: 16px 0 2px; font-size: 19px; font-weight: 700; line-height: 1.3; }
        .number { font-size: 14px; color: #475467; font-variant-numeric: tabular-nums; }

        dl { margin: 18px 0 0; text-align: left; border-top: 1px solid #eaecf0; }
        dl div { display: flex; justify-content: space-between; gap: 16px; padding: 10px 0; border-bottom: 1px solid #eaecf0; font-size: 14px; }
        dl div:last-child { border-bottom: none; }
        dt { color: #667085; flex: none; }
        dd { margin: 0; text-align: right; font-weight: 500; }

        .foot { padding: 14px 18px 16px; background: #f9fafb; border-top: 1px solid #eaecf0; font-size: 12.5px; color: #475467; line-height: 1.5; }
        .clock { display: flex; align-items: center; gap: 6px; font-weight: 600; color: #1a202c; font-variant-numeric: tabular-nums; margin-bottom: 4px; }
        .clock .live { width: 7px; height: 7px; border-radius: 50%; background: #12b76a; animation: pulse 1.6s ease-in-out infinite; }
        @keyframes pulse { 50% { opacity: .25; } }
        .foot strong { color: #1a202c; }
        .message { padding: 26px 18px; text-align: center; font-size: 14px; color: #475467; line-height: 1.55; }
    </style>
</head>
<body>
<main class="card">
    <div class="head">
        @if ($logo)<img src="{{ $logo }}" alt="">@endif
        <div>
            <div class="company">{{ $company }}</div>
            <div class="what">Staff ID check</div>
        </div>
    </div>

    @if ($employee === null)
        <div class="status fail"><span class="dot"></span>Card not recognised</div>
        <div class="message">This code does not belong to any staff card issued by {{ $company }}. Treat the card as not valid.</div>
    @else
        @if ($current)
            <div class="status ok"><span class="dot"></span>Current staff</div>
        @else
            <div class="status warn"><span class="dot"></span>No longer works here</div>
        @endif

        <div class="body">
            <div class="photo" data-initials="{{ $initials }}">
                @if ($photo)
                    <img src="{{ $photo }}" alt="Photo of {{ $name }}" onerror="var box = this.parentNode; box.textContent = box.dataset.initials;">
                @else
                    {{ $initials }}
                @endif
            </div>
            <div class="name">{{ $name }}</div>
            @if ($employee->staff_id)<div class="number">Staff ID {{ $employee->staff_id }}</div>@endif

            @if ($current)
                <dl>
                    @if ($employee->department?->name)
                        <div><dt>Department</dt><dd>{{ $employee->department->name }}</dd></div>
                    @endif
                    @if ($jobTitle)
                        <div><dt>Job title</dt><dd>{{ $jobTitle }}</dd></div>
                    @endif
                </dl>
            @endif
        </div>
    @endif

    <div class="foot">
        <div class="clock"><span class="live"></span><span id="clock">Checked {{ $checkedAt->format('j M Y, H:i:s') }}</span></div>
        @if ($employee !== null)
            Compare the photo with the person holding the card.
        @endif
        Only trust this page at <strong>{{ request()->getHost() }}</strong>.
    </div>
</main>
<script>
    // A live clock: a screenshot of this page shows a time that has stopped.
    (function () {
        var el = document.getElementById('clock');
        var format = new Intl.DateTimeFormat('en-GB', { timeZone: 'Africa/Accra', day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: false });
        setInterval(function () { el.textContent = 'Checked ' + format.format(new Date()); }, 1000);
    })();
</script>
</body>
</html>
