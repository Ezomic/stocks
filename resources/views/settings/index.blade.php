@extends('layout')
@section('title', 'Settings')
@section('content')
<h1>Settings</h1>

<div class="card" style="max-width:600px">
    <h2>Automated trading</h2>
    <div style="display:flex;align-items:center;gap:16px">
        <span class="badge {{ $tradingEnabled ? 'badge-green' : 'badge-red' }}">
            {{ $tradingEnabled ? 'Running' : 'Paused' }}
        </span>
        <p style="font-size:13px;color:var(--muted);margin:0;flex:1">
            @if($tradingEnabled)
                Rules are evaluated every minute and orders are placed automatically.
            @else
                No orders will be placed. Prices and order statuses keep syncing.
            @endif
        </p>
        <form method="POST" action="{{ route('settings.trading') }}" style="margin:0">
            @csrf
            <input type="hidden" name="trading_enabled" value="{{ $tradingEnabled ? '0' : '1' }}">
            <button type="submit" class="btn {{ $tradingEnabled ? 'btn-danger' : 'btn-primary' }}"
                    @if($tradingEnabled) onclick="return confirm('Pause automated trading? No orders will be placed until you resume.')" @endif>
                {{ $tradingEnabled ? 'Pause trading' : 'Resume trading' }}
            </button>
        </form>
    </div>
</div>

<div class="card" style="max-width:600px">
    <h2>Dry run</h2>
    <div style="display:flex;align-items:center;gap:16px">
        <span class="badge {{ $dryRun ? 'badge-orange' : '' }}">{{ $dryRun ? 'On' : 'Off' }}</span>
        <p style="font-size:13px;color:var(--muted);margin:0;flex:1">
            @if($dryRun)
                Triggered rules record a simulated order instead of sending anything to IBKR.
            @else
                Triggered rules place real orders through IBKR.
            @endif
        </p>
        <form method="POST" action="{{ route('settings.dry-run') }}" style="margin:0">
            @csrf
            <input type="hidden" name="dry_run" value="{{ $dryRun ? '0' : '1' }}">
            <button type="submit" class="btn {{ $dryRun ? 'btn-primary' : '' }}"
                    @unless($dryRun) onclick="return confirm('Turn on dry run? No further orders will reach IBKR until you turn it off.')" @endunless>
                {{ $dryRun ? 'Turn off dry run' : 'Turn on dry run' }}
            </button>
        </form>
    </div>

    @if($simulatedOrderCount > 0)
    <div style="display:flex;align-items:center;gap:16px;border-top:1px solid var(--border);margin-top:16px;padding-top:12px">
        <p style="font-size:13px;color:var(--muted);margin:0;flex:1">
            {{ $simulatedOrderCount }} simulated {{ Str::plural('order', $simulatedOrderCount) }} recorded.
            @if($dryRun)
                Each one stops its position triggering again, so clear them to re-run the simulation after changing thresholds.
            @else
                They are history now and do not affect real trading.
            @endif
        </p>
        <form method="POST" action="{{ route('settings.dry-run.clear') }}" style="margin:0"
              onsubmit="return confirm('Delete {{ $simulatedOrderCount }} simulated {{ Str::plural('order', $simulatedOrderCount) }}? Real orders are not touched.')">
            @csrf
            <button type="submit" class="btn btn-sm btn-danger">Clear simulated orders</button>
        </form>
    </div>
    @endif
</div>

<div class="card" style="max-width:600px">
    <h2>IBKR connection</h2>
    <table style="margin-bottom:0">
        <tr><td style="color:var(--muted);width:160px">Mode</td><td><span class="badge {{ $mode === 'paper' ? 'badge-orange' : 'badge-red' }}">{{ strtoupper($mode) }}</span></td></tr>
        <tr><td style="color:var(--muted)">Paper gateway</td><td>{{ $paperGatewayUrl }}</td></tr>
        <tr><td style="color:var(--muted)">Paper account</td><td>{{ $paperAccountId ?: '—' }}</td></tr>
        <tr><td style="color:var(--muted)">Live gateway</td><td>{{ $liveGatewayUrl }}</td></tr>
        <tr><td style="color:var(--muted)">Live account</td><td>{{ $liveAccountId ?: '—' }}</td></tr>
    </table>
    <p style="font-size:12px;color:var(--muted);margin-top:12px">To change mode or credentials, edit <code>.env</code> and restart the scheduler.</p>
</div>

<div class="card" style="max-width:600px">
    <h2>Manual triggers</h2>
    <div style="display:flex;flex-direction:column;gap:12px">
        <form method="POST" action="/settings/sync-prices">
            @csrf
            <button type="submit" class="btn">Sync prices now</button>
            <span style="color:var(--muted);font-size:12px;margin-left:10px">Fetch latest prices from IBKR</span>
        </form>
        <form method="POST" action="/settings/evaluate-rules">
            @csrf
            <button type="submit" class="btn">Evaluate rules now</button>
            <span style="color:var(--muted);font-size:12px;margin-left:10px">Check all thresholds against current prices</span>
        </form>
        <form method="POST" action="/settings/sync-orders">
            @csrf
            <button type="submit" class="btn">Sync order status now</button>
            <span style="color:var(--muted);font-size:12px;margin-left:10px">Update placed order statuses from IBKR</span>
        </form>
    </div>
</div>

<div class="card" style="max-width:600px">
    <h2>Two-factor authentication</h2>

    @error('code')
        <div class="alert alert-error">{{ $message }}</div>
    @enderror

    @error('password', 'twoFactor')
        <div class="alert alert-error">{{ $message }}</div>
    @enderror

    @if($twoFactorConfirmed)
        <div style="display:flex;align-items:center;gap:16px">
            <span class="badge badge-green">On</span>
            <p style="font-size:13px;color:var(--muted);margin:0;flex:1">
                A code from your authenticator app is required after your password.
            </p>
        </div>

        <div style="display:flex;flex-direction:column;gap:8px;margin-top:16px">
            <details>
                <summary style="cursor:pointer;font-size:13px">Show recovery codes</summary>
                <form method="POST" action="{{ route('two-factor.show-recovery-codes') }}"
                      style="display:flex;gap:8px;margin-top:8px">
                    @csrf
                    <input type="password" name="password" placeholder="Your password"
                           autocomplete="current-password" style="flex:1">
                    <button type="submit" class="btn btn-sm">Show</button>
                </form>
            </details>

            <details>
                <summary style="cursor:pointer;font-size:13px">Generate new recovery codes</summary>
                <p style="font-size:12px;color:var(--muted);margin:8px 0 0">The current codes stop working.</p>
                <form method="POST" action="{{ route('two-factor.recovery-codes') }}"
                      style="display:flex;gap:8px;margin-top:8px">
                    @csrf
                    <input type="password" name="password" placeholder="Your password"
                           autocomplete="current-password" style="flex:1">
                    <button type="submit" class="btn btn-sm">Regenerate</button>
                </form>
            </details>

            <details>
                <summary style="cursor:pointer;font-size:13px;color:var(--red)">Turn off two-factor authentication</summary>
                <p style="font-size:12px;color:var(--muted);margin:8px 0 0">
                    Your password becomes the only thing protecting an account that can place trades.
                </p>
                <form method="POST" action="{{ route('two-factor.destroy') }}"
                      style="display:flex;gap:8px;margin-top:8px">
                    @csrf @method('DELETE')
                    <input type="password" name="password" placeholder="Your password"
                           autocomplete="current-password" style="flex:1">
                    <button type="submit" class="btn btn-danger">Turn off</button>
                </form>
            </details>
        </div>
    @elseif($twoFactorPending)
        <p style="font-size:13px;color:var(--muted);margin-top:0">
            Scan this with your authenticator app, then enter a code to finish.
        </p>
        <div style="display:flex;gap:20px;align-items:flex-start;flex-wrap:wrap">
            <div style="background:#fff;padding:8px;border-radius:var(--radius);line-height:0">{!! $twoFactorQr !!}</div>
            <div style="flex:1;min-width:220px">
                <div style="font-size:12px;color:var(--muted)">Or enter this key by hand</div>
                <code style="display:block;word-break:break-all;background:var(--bg);border:1px solid var(--border);border-radius:var(--radius);padding:8px;font-size:12px;margin:6px 0 16px">{{ $twoFactorSecret }}</code>
                <form method="POST" action="{{ route('two-factor.confirm') }}" style="display:flex;gap:8px">
                    @csrf
                    <input type="text" name="code" placeholder="123456" inputmode="numeric"
                           autocomplete="one-time-code" style="flex:1">
                    <button type="submit" class="btn btn-primary">Confirm</button>
                </form>
            </div>
        </div>
    @else
        <div style="display:flex;align-items:center;gap:16px">
            <span class="badge badge-red">Off</span>
            <p style="font-size:13px;color:var(--muted);margin:0;flex:1">
                Your password is the only thing standing between the internet and an account that can place trades.
            </p>
        </div>
        <form method="POST" action="{{ route('two-factor.store') }}"
              style="display:flex;gap:8px;margin-top:12px">
            @csrf
            <input type="password" name="password" placeholder="Your password"
                   autocomplete="current-password" style="flex:1">
            <button type="submit" class="btn btn-primary">Turn on</button>
        </form>
    @endif

    @if($twoFactorRecoveryCodes !== [])
        <div style="border-top:1px solid var(--border);margin-top:16px;padding-top:12px">
            <div style="font-size:12px;color:var(--muted);margin-bottom:8px">
                Recovery codes. Each one works once, for when you lose the authenticator.
                @if($twoFactorConfirmed) Store them now, they are not shown again without your password. @endif
            </div>
            <div style="display:grid;grid-template-columns:repeat(2,1fr);gap:6px">
                @foreach($twoFactorRecoveryCodes as $recoveryCode)
                    <code style="background:var(--bg);border:1px solid var(--border);border-radius:var(--radius);padding:6px;font-size:12px">{{ $recoveryCode }}</code>
                @endforeach
            </div>
        </div>
    @endif
</div>

<div class="card" style="max-width:600px">
    <h2>API tokens</h2>
    <p style="font-size:13px;color:var(--muted);margin-top:0">Personal access tokens authenticate requests to the API. Treat them like passwords.</p>

    @if(session('createdToken'))
        <div class="alert alert-success" style="display:flex;flex-direction:column;gap:8px;align-items:flex-start">
            <strong>Token "{{ session('createdToken')['name'] }}" created</strong>
            <span style="font-size:12px">Copy it now. You will not be able to see it again.</span>
            <code style="width:100%;overflow-x:auto;background:var(--bg);border:1px solid var(--border);border-radius:var(--radius);padding:8px;font-size:12px">{{ session('createdToken')['plainText'] }}</code>
        </div>
    @endif

    <form method="POST" action="{{ route('api-tokens.store') }}" style="display:flex;gap:8px;align-items:flex-start;margin-bottom:16px">
        @csrf
        <div style="flex:1">
            <input type="text" name="name" placeholder="e.g. CI pipeline" value="{{ old('name') }}" autocomplete="off" style="width:100%">
            @error('name')
                <span style="color:var(--red);font-size:12px">{{ $message }}</span>
            @enderror
        </div>
        <button type="submit" class="btn">Create token</button>
    </form>

    @forelse($tokens as $token)
        <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;padding:10px 0;border-top:1px solid var(--border)">
            <div style="min-width:0">
                <div style="font-weight:500">{{ $token['name'] }}</div>
                <div style="font-size:12px;color:var(--muted)">
                    Created {{ $token['createdAtDiff'] }} ·
                    {{ $token['lastUsedAtDiff'] ? 'last used '.$token['lastUsedAtDiff'] : 'never used' }}
                </div>
            </div>
            <form method="POST" action="{{ route('api-tokens.destroy', $token['id']) }}"
                  onsubmit="return confirm('Revoke the token &quot;{{ $token['name'] }}&quot;? Anything using it will stop working.')">
                @csrf
                @method('DELETE')
                <button type="submit" class="btn btn-danger">Revoke</button>
            </form>
        </div>
    @empty
        <p style="font-size:13px;color:var(--muted);border-top:1px solid var(--border);padding-top:12px;margin-bottom:0">No API tokens yet.</p>
    @endforelse
</div>

<div class="card" style="max-width:600px">
    <h2>Crontab</h2>
    <p style="font-size:13px;color:var(--muted)">Add this to your crontab (<code>crontab -e</code>) to enable the scheduler:</p>
    <pre style="background:var(--bg);border:1px solid var(--border);border-radius:var(--radius);padding:12px;font-size:12px;overflow-x:auto">* * * * * cd {{ base_path() }} &amp;&amp; php artisan schedule:run &gt;&gt; /dev/null 2&gt;&amp;1</pre>
</div>
@endsection
