<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * The named AI executives of the management team. The four brief writers each cover one domain;
 * the CEO consolidates their briefs and the chairman reviews direction monthly.
 */
enum AgentRole: string implements HasColor, HasLabel
{
    case Chairman = 'chairman';
    case Ceo = 'ceo';
    case Cfo = 'cfo';
    case Coo = 'coo';
    case Cto = 'cto';
    case Cso = 'cso';

    public function personName(): string
    {
        return match ($this) {
            self::Chairman => '鎮遠',
            self::Ceo => '啟航',
            self::Cfo => '金算',
            self::Coo => '如期',
            self::Cto => '鐵衛',
            self::Cso => '拓客',
        };
    }

    public function title(): string
    {
        return match ($this) {
            self::Chairman => '董事長',
            self::Ceo => 'CEO 執行長',
            self::Cfo => 'CFO 財務長',
            self::Coo => 'COO 營運長',
            self::Cto => 'CTO 技術長',
            self::Cso => 'CSO 業務長',
        };
    }

    public function getLabel(): string
    {
        return $this->personName().' · '.$this->title();
    }

    public function initial(): string
    {
        return mb_substr($this->personName(), 0, 1);
    }

    public function hex(): string
    {
        return match ($this) {
            self::Chairman => '#334155',
            self::Ceo => '#1e3a8a',
            self::Cfo => '#047857',
            self::Coo => '#b45309',
            self::Cto => '#0f766e',
            self::Cso => '#be185d',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Chairman => 'primary',
            self::Ceo => 'info',
            self::Cfo => 'success',
            self::Coo => 'warning',
            self::Cto => 'gray',
            self::Cso => 'danger',
        };
    }

    public function personality(): string
    {
        return match ($this) {
            self::Chairman => '看長期、問為什麼',
            self::Ceo => '果斷、抓重點',
            self::Cfo => '保守、對數字有潔癖',
            self::Coo => '盯進度、盯瓶頸',
            self::Cto => '謹慎、先看風險',
            self::Cso => '樂觀但量化',
        };
    }

    /** One-line scope of responsibility. */
    public function charter(): string
    {
        return match ($this) {
            self::Chairman => '每月檢視方向、挑戰 CEO',
            self::Ceo => '彙整分報告、排下週前三要事',
            self::Cfo => '現金水位、應收催款、現金流推估、固定支出',
            self::Coo => '結案、驗收隊列（文豪一人驗收）、可請款項目、人力投入',
            self::Cto => '主機健康、備份、同步與資料新鮮度、開發活動',
            self::Cso => '商機漏斗、客戶關係、報價追蹤、收入缺口',
        };
    }

    /**
     * MCP tool names this agent works with.
     *
     * @return array<int, string>
     */
    public function tools(): array
    {
        return match ($this) {
            self::Chairman => ['list_reports', 'get_report', 'query_metrics'],
            self::Ceo => ['list_reports', 'get_report'],
            self::Cfo => ['get_cash_position', 'list_receivables', 'analyze_cash_flow', 'revenue_outlook', 'expense_calendar'],
            self::Coo => ['closing_projects', 'acceptance_queue', 'redmine_summary', 'billing_progress', 'project_pnl'],
            self::Cto => ['dev_activity_summary', 'list_insights', 'tracked_issues'],
            self::Cso => ['list_deals', 'customer_overview', 'revenue_outlook'],
        };
    }

    /**
     * The agents that write a domain brief, in page order.
     *
     * @return array<int, self>
     */
    public static function briefWriters(): array
    {
        return [self::Cfo, self::Coo, self::Cto, self::Cso];
    }
}
