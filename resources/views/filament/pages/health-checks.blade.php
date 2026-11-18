@php
    use App\Domain\Infra\Health\HealthCheckReport;

    $summary = $report['summary'];
    $isEmpty = $report['servers'] === [] && $report['wafs'] === [];
    $badge = fn ($status) => 'hc-badge hc-'.($status->getColor());
    $levelClass = fn (?string $level) => match ($level) { 'critical' => 'hc-cell-danger', 'warning' => 'hc-cell-warning', default => '' };
    $sparkline = function (array $series): string {
        $values = array_values($series);
        $max = max(1, ...array_map(fn ($v) => (int) $v, $values));
        $points = [];
        foreach ($values as $i => $v) {
            if ($v !== null) {
                $points[] = round($i * (100 / max(1, count($values) - 1)), 1).','.round(22 - ($v / $max) * 20, 1);
            }
        }
        return implode(' ', $points);
    };
@endphp

<x-filament-panels::page>
    <style>
        .hc-root { display: grid; gap: 1.25rem; min-width: 0; }
        .hc-nav { display: flex; align-items: center; gap: 0.75rem; flex-wrap: wrap; }
        .hc-nav a { padding: 0.25rem 0.75rem; border-radius: 0.5rem; box-shadow: inset 0 0 0 1px color-mix(in oklab, var(--gray-500) 30%, transparent); text-decoration: none; color: inherit; }
        .hc-nav a:hover { background: color-mix(in oklab, var(--gray-500) 10%, transparent); }
        .hc-nav .hc-off { opacity: 0.35; padding: 0.25rem 0.75rem; }
        .hc-cards { display: grid; grid-template-columns: repeat(auto-fit, minmax(9rem, 1fr)); gap: 0.75rem; }
        .hc-card { padding: 0.75rem 1rem; border-radius: 0.75rem; box-shadow: inset 0 0 0 1px color-mix(in oklab, var(--gray-500) 25%, transparent); }
        .hc-card small { display: block; font-size: 0.75rem; opacity: 0.65; }
        .hc-card strong { font-size: 1.5rem; font-variant-numeric: tabular-nums; }
        .hc-card .hc-bad { color: var(--danger-600); }
        .dark .hc-card .hc-bad { color: var(--danger-400); }
        .hc-section { min-width: 0; }
        .hc-section h3 { font-weight: 600; margin-bottom: 0.5rem; }
        .hc-scroll { overflow-x: auto; max-width: 100%; border-radius: 0.75rem; box-shadow: inset 0 0 0 1px color-mix(in oklab, var(--gray-500) 25%, transparent); }
        .hc-table { width: 100%; border-collapse: collapse; font-size: 0.875rem; }
        .hc-table th { padding: 0.5rem 0.75rem; text-align: right; font-size: 0.75rem; font-weight: 500; opacity: 0.65; white-space: nowrap; }
        .hc-table td { padding: 0.5rem 0.75rem; border-top: 1px solid color-mix(in oklab, var(--gray-500) 18%, transparent); text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
        .hc-table th:first-child, .hc-table td:first-child { text-align: left; }
        .hc-row { cursor: pointer; }
        .hc-row:hover { background: color-mix(in oklab, var(--gray-500) 8%, transparent); }
        .hc-row:focus-visible { outline: 2px solid var(--primary-500); outline-offset: -2px; }
        .hc-sub { display: block; font-size: 0.75rem; opacity: 0.6; }
        .hc-mean { display: block; font-size: 0.6875rem; opacity: 0.55; }
        .hc-cell-warning { background: color-mix(in oklab, var(--warning-500) 22%, transparent); font-weight: 600; }
        .hc-cell-danger { background: color-mix(in oklab, var(--danger-500) 22%, transparent); font-weight: 600; }
        .hc-badge { display: inline-block; padding: 0.0625rem 0.5rem; border-radius: 999px; font-size: 0.75rem; white-space: nowrap; }
        .hc-badge-inline { display: none; margin-left: 0.375rem; vertical-align: 0.0625rem; }
        @media (max-width: 640px) {
            .hc-badge-inline { display: inline-block; }
            .hc-status-col { display: none; }
        }
        .hc-success { background: color-mix(in oklab, var(--success-500) 20%, transparent); }
        .hc-warning { background: color-mix(in oklab, var(--warning-500) 25%, transparent); }
        .hc-danger { background: color-mix(in oklab, var(--danger-500) 25%, transparent); }
        .hc-gray { background: color-mix(in oklab, var(--gray-500) 20%, transparent); }
        .hc-detail td { text-align: left; white-space: normal; background: color-mix(in oklab, var(--gray-500) 5%, transparent); }
        .hc-detail ul { margin: 0.25rem 0 0.75rem 1.25rem; list-style: disc; }
        .hc-detail h4 { font-weight: 600; font-size: 0.8125rem; margin-top: 0.5rem; }
        .hc-detail code { font-size: 0.75rem; word-break: break-all; }
        .hc-spark { width: 6rem; height: 1.5rem; display: block; margin-left: auto; }
        .hc-spark polyline { fill: none; stroke: var(--primary-500); stroke-width: 1.5; vector-effect: non-scaling-stroke; }
        .hc-note { font-size: 0.8125rem; opacity: 0.75; }
        [x-cloak] { display: none !important; }
    </style>

    <div class="hc-root">
        <div class="hc-nav">
            <a href="{{ $prevUrl }}" wire:navigate aria-label="前一天">◀</a>
            <strong>{{ $day->toDateString() }}</strong>
            @if ($nextUrl)
                <a href="{{ $nextUrl }}" wire:navigate aria-label="後一天">▶</a>
            @else
                <span class="hc-off" aria-hidden="true">▶</span>
            @endif
        </div>

        @if ($isEmpty)
            <div class="hc-card"><p>{{ $day->toDateString() }} 沒有巡檢資料</p></div>
        @else
            <div class="hc-cards">
                <div class="hc-card"><small>機器</small><strong>{{ $summary['servers'] }}</strong></div>
                <div class="hc-card"><small>機器異常</small><strong class="{{ $summary['abnormal'] ? 'hc-bad' : '' }}">{{ $summary['abnormal'] }}</strong></div>
                <div class="hc-card"><small>無法巡檢</small><strong class="{{ $summary['unreachable'] ? 'hc-bad' : '' }}">{{ $summary['unreachable'] }}</strong></div>
                <div class="hc-card"><small>WAF</small><strong>{{ $summary['wafs'] }}</strong></div>
                <div class="hc-card"><small>WAF 異常</small><strong class="{{ $summary['waf_abnormal'] ? 'hc-bad' : '' }}">{{ $summary['waf_abnormal'] }}</strong></div>
            </div>

            <section class="hc-section">
                <h3>機器</h3>
                <div class="hc-scroll">
                    <table class="hc-table">
                        <thead>
                            <tr>
                                <th>機器</th>
                                <th class="hc-status-col">狀態</th>
                                @foreach ($columns as $label)
                                    <th>{{ $label }}</th>
                                @endforeach
                            </tr>
                        </thead>
                        @forelse ($report['servers'] as $server)
                            <tbody x-data="{ open: false }" wire:key="server-{{ $server['instance_id'] }}">
                                <tr class="hc-row" tabindex="0" role="button" x-on:click="open = ! open" x-on:keydown.enter="open = ! open" x-bind:aria-expanded="open">
                                    <td>
                                        {{ $server['label'] }}
                                        <span class="{{ $badge($server['status']) }} hc-badge-inline">{{ $server['status']->getLabel() }}</span>
                                        <span class="hc-sub">{{ collect([$server['instance_id'], $server['account']])->filter()->implode(' · ') }}</span>
                                    </td>
                                    <td class="hc-status-col"><span class="{{ $badge($server['status']) }}">{{ $server['status']->getLabel() }}</span></td>
                                    @foreach ($columns as $key => $label)
                                        <td class="{{ $levelClass($server['levels'][$key] ?? null) }}">
                                            {{ $server['counts'][$key] === null ? '—' : number_format($server['counts'][$key]) }}
                                            @if ($server['means'][$key] !== null)
                                                <span class="hc-mean">平時 {{ $server['means'][$key] }}</span>
                                            @endif
                                        </td>
                                    @endforeach
                                </tr>
                                <tr class="hc-detail" x-show="open" x-cloak>
                                    <td colspan="{{ 2 + count($columns) }}">
                                        @if ($server['error'])
                                            <p>{{ $server['error'] }}</p>
                                        @endif
                                        @if ($server['findings'])
                                            <h4>發現</h4>
                                            <ul>
                                                @foreach ($server['findings'] as $finding)
                                                    <li>
                                                        {{ $finding['title'] }}
                                                        @if (($finding['streak_days'] ?? 1) > 1) （持續 {{ $finding['streak_days'] }} 天） @endif
                                                    </li>
                                                @endforeach
                                            </ul>
                                        @endif
                                        @foreach ($server['samples'] as $heading => $rows)
                                            <h4>{{ $heading }}</h4>
                                            <ul>
                                                @foreach ($rows as $row)
                                                    <li><code>{{ $row }}</code></li>
                                                @endforeach
                                            </ul>
                                        @endforeach
                                        @if (! $server['error'] && ! $server['findings'] && ! $server['samples'])
                                            <p class="hc-note">沒有異常，也沒有樣本。</p>
                                        @endif
                                    </td>
                                </tr>
                            </tbody>
                        @empty
                            <tbody><tr><td colspan="{{ 2 + count($columns) }}">沒有機器資料</td></tr></tbody>
                        @endforelse
                    </table>
                </div>
            </section>

            <section class="hc-section">
                <h3>WAF（統計日 {{ $day->subDay()->toDateString() }}）</h3>
                <div class="hc-scroll">
                    <table class="hc-table">
                        <thead>
                            <tr>
                                <th>Web ACL</th>
                                <th class="hc-status-col">狀態</th>
                                <th>放行</th>
                                <th>封鎖</th>
                                <th>近 7 天封鎖</th>
                            </tr>
                        </thead>
                        @forelse ($report['wafs'] as $waf)
                            <tbody x-data="{ open: false }" wire:key="waf-{{ $waf['account'] }}-{{ $waf['name'] }}">
                                <tr class="hc-row" tabindex="0" role="button" x-on:click="open = ! open" x-on:keydown.enter="open = ! open" x-bind:aria-expanded="open">
                                    <td>
                                        {{ $waf['name'] }}
                                        <span class="{{ $badge($waf['status']) }} hc-badge-inline">{{ $waf['status']->getLabel() }}</span>
                                        <span class="hc-sub">{{ $waf['account'] }} · {{ $waf['scope'] }}</span>
                                    </td>
                                    <td class="hc-status-col"><span class="{{ $badge($waf['status']) }}">{{ $waf['status']->getLabel() }}</span></td>
                                    <td>{{ number_format($waf['allowed']) }}</td>
                                    <td class="{{ $levelClass(collect($waf['findings'])->firstWhere('key', 'waf_blocked')['level'] ?? null) }}">{{ number_format($waf['blocked']) }}</td>
                                    <td>
                                        <svg class="hc-spark" viewBox="0 0 100 24" preserveAspectRatio="none" role="img" aria-label="近 7 天封鎖：{{ collect($waf['series'])->map(fn ($v, $d) => substr($d, 5).' '.($v ?? '—'))->implode('、') }}">
                                            <polyline points="{{ $sparkline($waf['series']) }}" />
                                        </svg>
                                    </td>
                                </tr>
                                <tr class="hc-detail" x-show="open" x-cloak>
                                    <td colspan="5">
                                        @if ($waf['findings'])
                                            <h4>發現</h4>
                                            <ul>
                                                @foreach ($waf['findings'] as $finding)
                                                    <li>{{ $finding['title'] }}@if (($finding['streak_days'] ?? 1) > 1) （持續 {{ $finding['streak_days'] }} 天） @endif</li>
                                                @endforeach
                                            </ul>
                                        @endif
                                        @if ($waf['rules'])
                                            <h4>規則</h4>
                                            <ul>
                                                @foreach ($waf['rules'] as $rule)
                                                    <li><code>{{ $rule['rule'] }}</code> 放行 {{ number_format($rule['allowed']) }} · 封鎖 {{ number_format($rule['blocked']) }} · 計數 {{ number_format($rule['counted']) }}</li>
                                                @endforeach
                                            </ul>
                                        @endif
                                        @if ($waf['top'])
                                            <h4>封鎖 Top</h4>
                                            <ul>
                                                @foreach ($waf['top']['ips'] ?? [] as $row)
                                                    <li>IP <code>{{ $row['ip'] }}</code>{{ ($row['country'] ?? null) ? ' ('.$row['country'].')' : '' }} ×{{ number_format($row['n']) }}</li>
                                                @endforeach
                                                @foreach ($waf['top']['countries'] ?? [] as $row)
                                                    <li>國家 {{ $row['country'] }} ×{{ number_format($row['n']) }}</li>
                                                @endforeach
                                                @foreach ($waf['top']['uris'] ?? [] as $row)
                                                    <li>URI <code>{{ $row['uri'] }}</code> ×{{ number_format($row['n']) }}</li>
                                                @endforeach
                                                @foreach ($waf['top']['rules'] ?? [] as $row)
                                                    <li>規則 <code>{{ $row['rule'] }}</code> ×{{ number_format($row['n']) }}</li>
                                                @endforeach
                                            </ul>
                                        @endif
                                        @if (! $waf['findings'] && ! $waf['rules'] && ! $waf['top'])
                                            <p class="hc-note">沒有異常，也沒有明細。</p>
                                        @endif
                                    </td>
                                </tr>
                            </tbody>
                        @empty
                            <tbody><tr><td colspan="5">沒有 WAF 資料</td></tr></tbody>
                        @endforelse
                    </table>
                </div>
            </section>
        @endif

        <p class="hc-note">
            未納入巡檢：{{ implode('、', $blindSpots) }}。容器內的 nginx（如 scm-app1）不在 5xx 統計內。
        </p>
    </div>
</x-filament-panels::page>
