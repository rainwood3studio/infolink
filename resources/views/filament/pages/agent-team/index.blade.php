@php
    $light = [
        'red' => ['color' => 'danger', 'label' => '需處理'],
        'yellow' => ['color' => 'warning', 'label' => '注意'],
        'green' => ['color' => 'success', 'label' => '正常'],
    ];
@endphp

<x-filament-panels::page>
    <style>
        .at-muted { opacity: 0.65; }
        .at-link { color: inherit; text-decoration: none; }
        .at-link:hover { text-decoration: underline; }
        a.at-card:focus-visible { outline: 2px solid var(--primary-500); outline-offset: 4px; border-radius: 0.5rem; }
        .at-wrap { overflow-wrap: anywhere; }
        .at-avatar { flex: none; display: inline-flex; align-items: center; justify-content: center; width: 2.5rem; height: 2.5rem; border-radius: 9999px; color: #fff; font-weight: 700; }
        .at-plan { counter-reset: at; display: flex; flex-direction: column; gap: 0.5rem; margin: 0; padding: 0; list-style: none; }
        .at-plan li { counter-increment: at; display: flex; gap: 0.75rem; align-items: baseline; font-size: 0.9375rem; }
        .at-plan li::before { content: counter(at); flex: none; width: 1.5rem; height: 1.5rem; border-radius: 9999px; display: inline-flex; align-items: center; justify-content: center; font-size: 0.8125rem; font-weight: 600; background: color-mix(in oklab, var(--primary-500) 18%, transparent); }
    </style>

    <div style="display: flex; flex-wrap: wrap; align-items: center; justify-content: flex-end; gap: 0.5rem;">
        <x-filament::badge :color="$permission === 'L1' ? 'warning' : 'gray'">V2 標準版 · 權限 {{ $permission }}</x-filament::badge>
    </div>

    @if (! $hasReports)
        <x-filament::section>
            <x-filament::empty-state
                heading="還沒有主管報告"
                description="團隊排程啟用後，四位部門主管每週日 21:00 各交一份分報告，執行長週一 09:00 整合。下面是團隊成員，每位在第一份報告交出前顯示「尚未報告」。"
                :icon="\Filament\Support\Icons\Heroicon::OutlinedUserGroup"
            />
        </x-filament::section>
    @endif

    @if ($summary)
        <x-filament::section :icon="\Filament\Support\Icons\Heroicon::OutlinedSparkles">
            <x-slot name="heading">啟航 · 本週摘要</x-slot>
            <x-slot name="description">{{ $summary['report']->period_start->format('Y-m-d') }} 的週報</x-slot>
            <div style="display: flex; flex-direction: column; gap: 1rem;">
                @if ($summary['headline'] !== '')
                    <div class="at-wrap" style="font-size: 1.0625rem; font-weight: 600; line-height: 1.5;">{{ $summary['headline'] }}</div>
                @endif

                @if ($summary['plan'] !== [])
                    <div>
                        <div class="at-muted" style="font-size: 0.8125rem; margin-bottom: 0.5rem;">下週前三件事</div>
                        <ol class="at-plan">
                            @foreach (array_slice($summary['plan'], 0, 3) as $item)
                                <li><span>{{ $item['text'] }}</span></li>
                            @endforeach
                        </ol>
                    </div>
                @endif

                <div style="display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 0.5rem 1rem;">
                    @if (count($summary['decisions']) > 0)
                        <x-filament::badge color="warning">需要你決定 · {{ count($summary['decisions']) }} 件</x-filament::badge>
                    @else
                        <span></span>
                    @endif
                    <a href="{{ $summaryUrl }}" class="at-link" style="font-size: 0.875rem;">完整週報 →</a>
                </div>
            </div>
        </x-filament::section>
    @endif

    @foreach ($roster as $group => $cards)
        <div style="display: flex; flex-direction: column; gap: 0.75rem;" wire:key="team-group-{{ $loop->index }}">
            <div class="at-muted" style="font-size: 0.8125rem; font-weight: 600;">{{ $group }}</div>
            <div style="display: grid; grid-template-columns: repeat(auto-fill, minmax(17rem, 1fr)); gap: 1rem;">
                @foreach ($cards as $card)
                    @php
                        $agent = $card['agent'];
                        $state = $light[$card['status']] ?? null;
                        $url = $this->profileUrl($agent);
                        $tag = $url ? 'a' : 'div';
                    @endphp
                    <x-filament::section compact wire:key="team-card-{{ $agent->value }}">
                        <{{ $tag }} @if ($url) href="{{ $url }}" @endif class="at-link {{ $url ? 'at-card' : '' }}" style="display: flex; flex-direction: column; gap: 0.75rem;">
                            <div style="display: flex; align-items: center; justify-content: space-between; gap: 0.75rem;">
                                <span style="display: inline-flex; align-items: center; gap: 0.75rem;">
                                    <span class="at-avatar" style="background: {{ $agent->hex() }};">{{ $agent->initial() }}</span>
                                    <span style="display: flex; flex-direction: column;">
                                        <span style="font-weight: 600;">{{ $agent->personName() }}</span>
                                        <span class="at-muted" style="font-size: 0.8125rem;">{{ $agent->title() }}</span>
                                    </span>
                                </span>
                                @if ($state)
                                    <x-filament::badge :color="$state['color']" size="sm">{{ $state['label'] }}</x-filament::badge>
                                @else
                                    <x-filament::badge color="gray" size="sm">{{ $card['report'] ? '沒有評估' : '尚未報告' }}</x-filament::badge>
                                @endif
                            </div>
                            <div class="at-wrap" style="font-size: 0.9375rem; line-height: 1.5;">{{ $card['headline'] ?? ($card['report'] ? '這份報告沒有一句話結論。' : '還沒有交出報告。') }}</div>
                            <div class="at-muted" style="font-size: 0.75rem; display: flex; flex-wrap: wrap; justify-content: space-between; gap: 0.25rem 0.75rem;">
                                <span>{{ $card['cadence'] }}</span>
                                <span>{{ $card['report'] ? '上次報告 '.$card['report']->period_start->format('m/d') : '尚未報告' }}</span>
                            </div>
                        </{{ $tag }}>
                    </x-filament::section>
                @endforeach
            </div>
        </div>
    @endforeach

    @if ($activity->isNotEmpty())
        <x-filament::section compact>
            <x-slot name="heading">最近動態</x-slot>
            <div style="display: flex; flex-direction: column; gap: 0.5rem; font-size: 0.875rem;">
                @foreach ($activity as $row)
                    <div style="display: flex; flex-wrap: wrap; align-items: baseline; gap: 0.25rem 0.75rem;" wire:key="team-activity-{{ $loop->index }}">
                        <span class="at-muted">{{ $row['when']->format('m/d H:i') }}</span>
                        <span style="font-weight: 600;">{{ $row['agent']->personName() }}</span>
                        <x-filament::badge color="gray" size="sm">{{ $row['kind'] }}</x-filament::badge>
                        @if ($row['url'])
                            <a href="{{ $row['url'] }}" class="at-link at-wrap">{{ $row['title'] }}</a>
                        @else
                            <span class="at-wrap">{{ $row['title'] }}</span>
                        @endif
                    </div>
                @endforeach
            </div>
        </x-filament::section>
    @endif
</x-filament-panels::page>
