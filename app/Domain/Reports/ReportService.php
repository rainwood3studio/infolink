<?php

namespace App\Domain\Reports;

use App\Enums\AgentRole;
use App\Enums\ReportType;
use App\Enums\Source;
use App\Models\Report;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use InvalidArgumentException;

/**
 * The single write path for reports.
 *
 * Periodic reports are one per type and period: the period start is normalised to the type's granularity
 * (weekly → Monday, monthly → 1st) and the report is upserted under the external key `<type>:<period_start>`,
 * so re-running an analysis overwrites the report instead of adding another. Ad hoc reports are upserted by the
 * caller's external key when given, otherwise always created.
 */
class ReportService
{
    /**
     * @param  array{type: ReportType|string, period_start: CarbonInterface|string, period_end?: CarbonInterface|string|null, title: string, body: string, agent?: AgentRole|string|null, metrics_snapshot?: array<string, mixed>|null, notify?: bool, vault_ref?: string|null, notes?: string|null}  $attributes
     */
    public function save(array $attributes, Source $source = Source::Manual, ?string $externalKey = null): Report
    {
        $type = $attributes['type'] instanceof ReportType ? $attributes['type'] : ReportType::from($attributes['type']);
        $periodStart = $this->normalisePeriodStart($type, CarbonImmutable::parse($attributes['period_start']));
        $periodEnd = isset($attributes['period_end'])
            ? CarbonImmutable::parse($attributes['period_end'])->startOfDay()
            : $this->defaultPeriodEnd($type, $periodStart);

        $agent = $attributes['agent'] ?? null;
        $agent = is_string($agent) && $agent !== '' ? AgentRole::from($agent) : ($agent instanceof AgentRole ? $agent : null);

        if ($type === ReportType::AgentBrief && $agent === null) {
            throw new InvalidArgumentException('An agent_brief needs an agent.');
        }

        $attributes = [
            ...$attributes,
            'agent' => $agent,
            'type' => $type,
            'period_start' => $periodStart,
            'period_end' => $periodEnd,
        ];

        if ($type !== ReportType::Adhoc) {
            $externalKey = self::periodKey($type, $periodStart, $agent);
        }

        if (blank($externalKey)) {
            return Report::query()->create([...$attributes, 'source' => $source]);
        }

        return Report::upsertFromSource($source, $externalKey, $attributes);
    }

    /**
     * The idempotency key of a periodic report.
     */
    public static function periodKey(ReportType $type, CarbonInterface $periodStart, ?AgentRole $agent = null): string
    {
        if ($type === ReportType::AgentBrief) {
            return $type->value.':'.$agent?->value.':'.$periodStart->toDateString();
        }

        return $type->value.':'.$periodStart->toDateString();
    }

    public function normalisePeriodStart(ReportType $type, CarbonImmutable $date): CarbonImmutable
    {
        $date = $date->startOfDay();

        return match ($type) {
            ReportType::WeeklyRedmine, ReportType::WeeklyCompany, ReportType::AgentBrief => $date->startOfWeek(CarbonInterface::MONDAY),
            ReportType::MonthlyFinance, ReportType::BoardMonthly => $date->startOfMonth(),
            ReportType::DailyBrief, ReportType::DevReview, ReportType::Advisor, ReportType::Adhoc => $date,
        };
    }

    protected function defaultPeriodEnd(ReportType $type, CarbonImmutable $periodStart): ?CarbonImmutable
    {
        return match ($type) {
            ReportType::DailyBrief, ReportType::DevReview, ReportType::Advisor => $periodStart,
            ReportType::WeeklyRedmine, ReportType::WeeklyCompany, ReportType::AgentBrief => $periodStart->addDays(6),
            ReportType::MonthlyFinance, ReportType::BoardMonthly => $periodStart->endOfMonth()->startOfDay(),
            ReportType::Adhoc => null,
        };
    }
}
