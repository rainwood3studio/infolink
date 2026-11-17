<?php

namespace App\Enums;

/**
 * Severity of a single health-check finding.
 */
enum FindingLevel: string
{
    case Notice = 'notice';
    case Warning = 'warning';
    case Critical = 'critical';
}
