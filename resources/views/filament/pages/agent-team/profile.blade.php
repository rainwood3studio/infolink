@php
    $light = [
        'red' => ['color' => 'danger', 'label' => '需處理'],
        'yellow' => ['color' => 'warning', 'label' => '注意'],
        'green' => ['color' => 'success', 'label' => '正常'],
    ];
    $state = $light[$card['status']] ?? null;
    $markdown = fn (string $body): string => \Illuminate\Support\Str::markdown($body, ['html_input' => 'escape', 'allow_unsafe_links' => false]);
    $levels = ['L0' => ['只讀', '只看資料、只寫報告（save_report）'], 'L1' => ['可寫待辦／注意事項', '另可 raise_insight、create_action_item，寫進 infolink、不對外'], 'L2' => ['可產生對外草稿', '本版未開放'], 'L3' => ['自己執行', '本版未開放，也不建議']];
@endphp

<x-filament-panels::page>
    <style>
        .at-muted { opacity: 0.65; }
        .at-wrap { overflow-wrap: anywhere; }
        .at-link { color: inherit; text-decoration: none; }
        .at-link:hover { text-decoration: underline; }
        .at-link:focus-visible { outline: 2px solid var(--primary-500); outline-offset: 2px; }
        .at-avatar { flex: none; display: inline-flex; align-items: center; justify-content: center; width: 4.5rem; height: 4.5rem; border-radius: 9999px; color: #fff; font-weight: 700; font-size: 1.875rem; }
        .at-code { font-family: ui-monospace, Menlo, monospace; font-size: 0.75rem; padding: 0.125rem 0.5rem; border-radius: 0.375rem; background: color-mix(in oklab, currentColor 10%, transparent); }
        .at-cols { display: flex; flex-wrap: wrap; gap: 1.25rem; align-items: flex-start; }
        .at-main { flex: 2 1 28rem; min-width: 0; display: flex; flex-direction: column; gap: 1.25rem; }
        .at-side { flex: 1 1 18rem; min-width: 0; display: flex; flex-direction: column; gap: 1.25rem; }
    </style>

    <x-filament::section>
        <div style="display: flex; flex-wrap: wrap; gap: 1.25rem; align-items: center;">
            <span class="at-avatar" style="background: {{ $role->hex() }};">{{ $role->initial() }}</span>
            <div style="flex: 1 1 18rem; display: flex; flex-direction: column; gap: 0.375rem;">
                <div style="display: flex; flex-wrap: wrap; align-items: center; gap: 0.5rem 0.75rem;">
                    <span style="font-size: 1.5rem; font-weight: 700;">{{ $role->personName() }}</span>
                    <span class="at-muted">{{ $role->title() }}</span>
                    @if ($state)
                        <x-filament::badge :color="$state['color']">{{ $state['label'] }}</x-filament::badge>
                    @else
                        <x-filament::badge color="gray">{{ $card['report'] ? '沒有評估' : '尚未報告' }}</x-filament::badge>
                    @endif
                </div>
                <div style="font-size: 0.9375rem; line-height: 1.6;">個性：{{ $role->personality() }}</div>
                <div style="font-size: 0.9375rem; line-height: 1.6;">負責：{{ $role->charter() }}</div>
            </div>
            <div class="at-muted" style="font-size: 0.8125rem; display: flex; flex-direction: column; gap: 0.25rem;">
                <span>排程：{{ $card['cadence'] }}</span>
                @if ($card['report'])
                    <span>上次報告：{{ $card['report']->period_start->format('Y-m-d') }}</span>
                @endif
            </div>
        </div>
    </x-filament::section>

    <div class="at-cols">
        <div class="at-main">
            <x-filament::section>
                <x-slot name="heading">最新報告{{ $latestLabel ? ' · '.$latestLabel : '' }}</x-slot>
                @if ($latest)
                    <div style="display: flex; flex-direction: column; gap: 1rem;">
                        <div class="at-wrap" style="font-size: 1.0625rem; font-weight: 600; line-height: 1.5;">{{ $brief['headline'] ?? '這份報告沒有一句話結論。' }}</div>
                        @if ($writesBrief && $brief['findings'] !== [])
                            <ul style="margin: 0; padding-left: 1.25rem; line-height: 1.8;" class="at-wrap">
                                @foreach ($brief['findings'] as $line)
                                    <li>{{ $line }}</li>
                                @endforeach
                            </ul>
                        @endif
                        @if ($writesBrief && $brief['recommendations'] !== [])
                            <div style="border: 1px solid color-mix(in oklab, var(--warning-500) 45%, transparent); border-radius: 0.625rem; padding: 0.75rem 1rem; line-height: 1.6;" class="at-wrap">
                                <strong>建議：</strong>
                                @foreach ($brief['recommendations'] as $line)
                                    <div>{{ $line }}</div>
                                @endforeach
                            </div>
                        @endif
                        @if ($latest->body !== '')
                            <div class="fi-prose at-wrap" style="max-width: none;">{!! $markdown($latest->body) !!}</div>
                        @endif
                        <a href="{{ $latestUrl }}" class="at-link" style="font-size: 0.875rem;">開啟完整報告 →</a>
                    </div>
                @else
                    <div class="at-muted">還沒有交出報告。</div>
                @endif
            </x-filament::section>

            <x-filament::section compact>
                <x-slot name="heading">最近 14 天寫進 infolink 的東西</x-slot>
                @forelse ($written as $row)
                    <div style="display: flex; flex-wrap: wrap; align-items: baseline; gap: 0.25rem 0.75rem; font-size: 0.875rem; padding: 0.25rem 0;" wire:key="written-{{ $loop->index }}">
                        <span class="at-muted">{{ $row['when']->format('m/d H:i') }}</span>
                        <x-filament::badge color="gray" size="sm">{{ $row['kind'] }}</x-filament::badge>
                        @if ($row['url'])
                            <a href="{{ $row['url'] }}" class="at-link at-wrap">{{ $row['title'] }}</a>
                        @else
                            <span class="at-wrap">{{ $row['title'] }}</span>
                        @endif
                    </div>
                @empty
                    <div class="at-muted" style="font-size: 0.875rem;">近 14 天沒有寫進任何東西。</div>
                @endforelse
            </x-filament::section>
        </div>

        <div class="at-side">
            <x-filament::section compact>
                <x-slot name="heading">權限 {{ $permission }}</x-slot>
                <div style="display: flex; flex-direction: column; gap: 0.5rem; font-size: 0.875rem;">
                    @foreach ($levels as $code => [$name, $desc])
                        <div style="display: flex; gap: 0.5rem; align-items: baseline; {{ $code === $permission ? 'font-weight: 600;' : 'opacity: 0.65;' }}" wire:key="level-{{ $code }}">
                            <span style="width: 1.75rem; flex: none;">{{ $code }}</span>
                            <span><span>{{ $name }}</span>@if ($code === $permission) <x-filament::badge size="sm" color="primary">目前</x-filament::badge>@endif<br><span class="at-muted" style="font-weight: 400; font-size: 0.8125rem;">{{ $desc }}</span></span>
                        </div>
                    @endforeach
                    <div class="at-muted" style="font-size: 0.8125rem; line-height: 1.5;">這裡只顯示、不能切換。要改等級，請修改環境變數 <code class="at-code">AGENT_TEAM_PERMISSION</code>（L0 或 L1），並重啟排程。</div>
                </div>
            </x-filament::section>

            <x-filament::section compact>
                <x-slot name="heading">可用的資料（infolink MCP）</x-slot>
                <div style="display: flex; flex-wrap: wrap; gap: 0.375rem;">
                    @foreach ($role->tools() as $tool)
                        <code class="at-code">{{ $tool }}</code>
                    @endforeach
                </div>
            </x-filament::section>
        </div>
    </div>

    <x-filament::section compact>
        <x-slot name="heading">過去報告</x-slot>
        @forelse ($history as $row)
            <div style="display: flex; flex-wrap: wrap; align-items: center; gap: 0.25rem 1rem; padding: 0.5rem 0; font-size: 0.875rem;" wire:key="history-{{ $loop->index }}">
                <span style="width: 5.5rem; flex: none;"><strong>{{ $row['label'] }}</strong> <span class="at-muted">{{ $row['date'] }}</span></span>
                @if (isset($light[$row['status']]))
                    <x-filament::badge :color="$light[$row['status']]['color']" size="sm">{{ $light[$row['status']]['label'] }}</x-filament::badge>
                @else
                    <x-filament::badge color="gray" size="sm">沒有評估</x-filament::badge>
                @endif
                <a href="{{ $row['url'] }}" class="at-link at-wrap" style="flex: 1 1 14rem;">{{ $row['headline'] ?? '（沒有一句話結論）' }}</a>
            </div>
        @empty
            <div class="at-muted" style="font-size: 0.875rem;">沒有更早的報告。</div>
        @endforelse
    </x-filament::section>
</x-filament-panels::page>
