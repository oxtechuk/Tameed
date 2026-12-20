<?php

declare(strict_types=1);

namespace App\Modules\AiAssistant\Tools\Internal;

use App\Services\Edition;

/**
 * Data tools of the internal assistant. Forecasts, campaign predictions and PDF
 * reports exist only on the enterprise edition (SITEKIT_EDITION=enterprise).
 */
class InternalToolRegistry
{
    /** @var list<class-string<InternalTool>> */
    private const TOOLS = [
        GetReportTool::class,
        PipelineTool::class,
        LeadProfileTool::class,
        LostReasonsTool::class,
        CampaignPerformanceTool::class,
        ExportExcelTool::class,
        ForecastTool::class,
        PredictCampaignTool::class,
        GeneratePdfReportTool::class,
    ];

    /** @var array<string, InternalTool>|null */
    private ?array $resolved = null;

    /**
     * @return array<string, InternalTool>
     */
    public function enabled(): array
    {
        if ($this->resolved === null) {
            $this->resolved = [];
            foreach (self::TOOLS as $class) {
                /** @var InternalTool $tool */
                $tool = app($class);
                if (! $tool->enterpriseOnly() || Edition::isEnterprise()) {
                    $this->resolved[$tool->name()] = $tool;
                }
            }
        }

        return $this->resolved;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function declarations(): array
    {
        return array_values(array_map(fn (InternalTool $tool) => $tool->declaration(), $this->enabled()));
    }

    public function find(string $name): ?InternalTool
    {
        return $this->enabled()[$name] ?? null;
    }
}
