<?php

namespace ControleOnline\Service;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * A maintenance routine provided by another package (e.g. controleonline/mcp). It shows up with the built-in
 * routines in the "maintenance-routines" config of the main company, where it is enabled and given a cron
 * expression, and app:maintenance:run executes it when due (ControleOnline/app-community#1818).
 */
#[AutoconfigureTag(self::TAG)]
interface MaintenanceRoutineInterface
{
    public const TAG = 'controleonline.maintenance_routine';

    /** Unique key, e.g. "ai_handoff_review". */
    public function key(): string;

    public function title(): string;

    public function description(): string;

    /** @return array<string, mixed> summary for the maintenance log */
    public function run(): array;
}
