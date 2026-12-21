<?php

namespace App\Mcp\Resources;

use App\Mcp\Concerns\ChecksMcpEnabled;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Cacheable;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\MimeType;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Uri;
use Laravel\Mcp\Server\Resource;

#[Name('splitline-glossary')]
#[Description('Concise reference of Splitline telemetry field definitions, canonical MCP metric/SI units, physiological thresholds, and metrics Splitline does not record.')]
#[Uri('splitline://glossary')]
#[MimeType('text/markdown')]
#[Cacheable(ttlMs: 300_000)]
class SplitlineGlossaryResource extends Resource
{
    use ChecksMcpEnabled;

    public function handle(): Response
    {
        $markdown = <<<'MARKDOWN'
# Splitline Telemetry Glossary

## Canonical MCP Units (Metric / SI)
All Splitline MCP tools and resources return **canonical metric/SI units** regardless of the web UI display preference (`unit_system` is exposed in `splitline://overview` and `get-athlete-state` so clients can convert when presenting answers):
- **Distance:** `km` (or explicitly `_m` for meters in elevation and stream windows)
- **Elevation:** `m`
- **Speed:** `km/h` (raw database columns store `m/s`; MCP converts to `km/h` and `sec/km`)
- **Pace:** `sec/km` (lower is faster; `300 sec/km` = `5:00 /km`)
- **Mass / Weight:** `kg`
- **Temperature:** `°C`
- **Hydration / Sweat Loss:** `ml` and `ml/hour`
- **Power:** `W` (watts)
- **Heart Rate:** `bpm`
- **HRV:** `ms` (overnight RMSSD average)

## Aerobic Efficiency & Decoupling
- **Efficiency Factor (EF):** Output divided by average heart rate.
  - **Power basis (`power`):** Normalized Power / avg HR (`W/bpm`).
  - **Speed / GAP basis (`speed` or `gap`):** Time-weighted speed in `m/min` / avg HR (`(m/min)/bpm`).
  - **Important:** `W/bpm` and `(m/min)/bpm` are on different scales and are **never pooled** in Splitline MCP comparisons or aggregations; responses always declare `ef_basis` (`power` or `speed`).
- **Aerobic Decoupling (`decoupling_pct`):** Percentage drop in EF from the first half to the second half of a steady aerobic session (`(ef1 - ef2) / ef1 * 100`):
  - `< 5%`: `well_coupled` (strong aerobic durability)
  - `5–10%`: `moderate_drift` (some cardiac drift / heat / fatigue)
  - `> 10%`: `high_drift` (significant cardiovascular drift or pacing fade)

## Training Load (PMC) & ACWR
- **Load Priority:** TSS > Garmin Exercise Load > HR-zone hrTSS / Banister TRIMP.
- **CTL (Chronic Training Load / Fitness):** 42-day EWMA of daily training load.
- **ATL (Acute Training Load / Fatigue):** 7-day EWMA of daily training load.
- **TSB (Training Stress Balance / Form):** Previous day's `CTL - ATL` (TrainingPeaks convention):
  - `< -30`: High Risk (deep overload)
  - `-30 to -10`: Optimal Training (productive build)
  - `-10 to +5`: Grey Zone (maintenance)
  - `+5 to +25`: Fresh (primed for racing)
  - `> +25`: Transition (extended rest / detraining risk)
- **ACWR (Acute:Chronic Workload Ratio, `ATL / CTL` when `CTL >= 5`):**
  - `< 0.8`: Undertraining
  - `0.8–1.3`: Sweet Spot (steady adaptation, lower injury risk)
  - `1.3–1.5`: Caution (rapid ramp)
  - `> 1.5`: High Risk (acute load spike)
- **Training Effect (`aerobic_te`, `anaerobic_te`):** Garmin `0.0–5.0` scale (`0–1` no benefit, `1–2` minor, `2–3` maintaining, `3–4` improving, `4–5` highly improving, `5.0` overreaching).

## Polarized Heart-Rate Split
- Computed from activity HR zone durations:
  - `hr_low_pct`: Zones 1–2 (easy/aerobic base)
  - `hr_moderate_pct`: Zone 3 (tempo/threshold grey zone)
  - `hr_high_pct`: Zones 4–5 (threshold/VO2 max intensity)

## Sleep Efficiency & Travel-Day Normalization
- **Sleep Efficiency (`sleep_efficiency_pct`):** `round((sleep_seconds / (sleep_seconds + awake_seconds)) * 100, 1)`.
- **Travel Days (`is_travel_day`):** Past days shorter than `23h` (`>= 4h`) or any day longer than `25h` caused by timezone shifts. Daily calories (`total_calories`, `active_calories`, `bmr_calories`) are normalized to a 24h equivalent on travel days.

## Data Exclusions & Scope
- **Excluded Activities:** Activities soft-excluded by the user (`excluded_at IS NOT NULL`) are automatically omitted by `NotExcludedScope` from all MCP tools, baselines, aggregations, and PRs.
- **Excluded Best-Effort Rows:** Individual best-effort rows manually marked `is_excluded = true` are omitted by default from `list-best-efforts` and `get-best-effort-history`, and can be included via `include_excluded: true` (excluded activities still remain hidden).
- **Metrics NOT Recorded by Splitline:**
  - Sleep onset latency (time to fall asleep)
  - Blood / clinical laboratory panels and biomarkers
  - Fasting windows, meal timing, or full daily macronutrient logs
  - Subjective injury journals, illnesses, or medication logs
  - Race registration dates or external training plans
  Provide these directly in conversation so the assistant can contextualize them against Splitline telemetry.
MARKDOWN;

        return Response::text($markdown);
    }
}
