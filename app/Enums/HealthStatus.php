<?php

namespace App\Enums;

use App\Domain\Infra\Health\Finding;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * Outcome of one daily health check of a server or WAF.
 */
enum HealthStatus: string implements HasColor, HasLabel
{
    case Ok = 'ok';
    case Warning = 'warning';
    case Critical = 'critical';
    case Unreachable = 'unreachable';
    case Unsupported = 'unsupported';
    case Stopped = 'stopped';

    /**
     * The worst level wins (critical > warning > ok); a notice alone still counts as ok.
     *
     * @param  array<int, Finding|array<string, mixed>>  $findings  Finding objects or their stored array form
     */
    public static function fromFindings(array $findings): self
    {
        $status = self::Ok;

        foreach ($findings as $finding) {
            $level = $finding instanceof Finding ? $finding->level : FindingLevel::from($finding['level']);

            if ($level === FindingLevel::Critical) {
                return self::Critical;
            }

            if ($level === FindingLevel::Warning) {
                $status = self::Warning;
            }
        }

        return $status;
    }

    public function getLabel(): string
    {
        return match ($this) {
            self::Ok => '正常',
            self::Warning => '注意',
            self::Critical => '異常',
            self::Unreachable => '無法巡檢',
            self::Unsupported => '不支援',
            self::Stopped => '已停機',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Ok => 'success',
            self::Warning => 'warning',
            self::Critical => 'danger',
            self::Unreachable, self::Unsupported, self::Stopped => 'gray',
        };
    }
}
