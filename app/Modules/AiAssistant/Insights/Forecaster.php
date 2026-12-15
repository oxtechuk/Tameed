<?php

declare(strict_types=1);

namespace App\Modules\AiAssistant\Insights;

/**
 * Small, deterministic monthly forecaster (no external service, no LLM).
 *
 * - Fewer than 4 points: flat average.
 * - Otherwise: damped Holt (level + trend), parameters chosen by the lowest one-step error.
 * - 24+ points: monthly seasonal indices are removed before fitting and applied again after.
 *
 * Bands are an 80% range from the one-step errors, widening with the horizon.
 * The model never makes up these numbers: the assistant only explains them.
 */
final class Forecaster
{
    private const ALPHAS = [0.2, 0.35, 0.5, 0.65, 0.8];

    private const BETAS = [0.05, 0.15, 0.3];

    private const PHI = 0.9;

    private const Z80 = 1.2816;

    /**
     * @param  list<float|int>  $values  oldest first, one per month, complete months only
     * @param  list<int>  $calendarMonths  1-12 for each value (for seasonality); empty = no seasonality
     * @param  list<int>  $futureMonths  1-12 for each forecast step
     * @return array{method: string, points: list<array{value: float, low: float, high: float}>, fit_error: ?float}
     */
    public function forecast(array $values, int $horizon, array $calendarMonths = [], array $futureMonths = []): array
    {
        $values = array_values(array_map('floatval', $values));
        $horizon = max(1, $horizon);
        $n = count($values);

        if ($n === 0) {
            return ['method' => 'no_data', 'points' => array_fill(0, $horizon, ['value' => 0.0, 'low' => 0.0, 'high' => 0.0]), 'fit_error' => null];
        }

        if ($n < 4) {
            $mean = array_sum($values) / $n;
            $spread = $n > 1 ? $this->stdDev($values) : $mean * 0.3;

            return [
                'method' => 'average',
                'points' => array_map(fn () => $this->point($mean, $spread * self::Z80), range(1, $horizon)),
                'fit_error' => null,
            ];
        }

        $seasonal = $n >= 24 && count($calendarMonths) === $n && count($futureMonths) >= $horizon
            ? $this->seasonalIndices($values, $calendarMonths)
            : null;

        $series = $seasonal
            ? array_map(fn (float $value, int $month) => $value / $seasonal[$month], $values, $calendarMonths)
            : $values;

        [$level, $trend, $errors] = $this->bestHolt($series);
        $sigma = $errors !== [] ? sqrt(array_sum(array_map(fn (float $e) => $e * $e, $errors)) / count($errors)) : 0.0;

        $points = [];
        $damped = 0.0;
        for ($h = 1; $h <= $horizon; $h++) {
            $damped += self::PHI ** $h;
            $value = $level + $damped * $trend;
            $band = self::Z80 * $sigma * sqrt($h);
            if ($seasonal) {
                $index = $seasonal[$futureMonths[$h - 1]];
                $value *= $index;
                $band *= $index;
            }
            $points[] = $this->point($value, $band);
        }

        return [
            'method' => $seasonal ? 'holt_damped_seasonal' : 'holt_damped',
            'points' => $points,
            'fit_error' => round($sigma, 2),
        ];
    }

    /**
     * @param  list<float>  $series
     * @return array{0: float, 1: float, 2: list<float>}
     */
    private function bestHolt(array $series): array
    {
        $best = null;
        foreach (self::ALPHAS as $alpha) {
            foreach (self::BETAS as $beta) {
                $fit = $this->holt($series, $alpha, $beta);
                $sse = array_sum(array_map(fn (float $e) => $e * $e, $fit[2]));
                if ($best === null || $sse < $best[0]) {
                    $best = [$sse, $fit];
                }
            }
        }

        return $best[1];
    }

    /**
     * @param  list<float>  $series
     * @return array{0: float, 1: float, 2: list<float>}
     */
    private function holt(array $series, float $alpha, float $beta): array
    {
        $level = $series[0];
        $trend = $series[1] - $series[0];
        $errors = [];

        for ($i = 1, $n = count($series); $i < $n; $i++) {
            $forecast = $level + self::PHI * $trend;
            $errors[] = $series[$i] - $forecast;
            $previousLevel = $level;
            $level = $alpha * $series[$i] + (1 - $alpha) * $forecast;
            $trend = $beta * ($level - $previousLevel) + (1 - $beta) * self::PHI * $trend;
        }

        return [$level, $trend, $errors];
    }

    /**
     * Average ratio of each calendar month to its year's mean, clamped to a sane range.
     *
     * @param  list<float>  $values
     * @param  list<int>  $months
     * @return array<int, float>
     */
    private function seasonalIndices(array $values, array $months): array
    {
        $ratios = [];
        foreach (array_chunk(array_keys($values), 12) as $year) {
            if (count($year) < 12) {
                continue;
            }
            $mean = array_sum(array_map(fn (int $i) => $values[$i], $year)) / 12;
            if ($mean <= 0) {
                continue;
            }
            foreach ($year as $i) {
                $ratios[$months[$i]][] = $values[$i] / $mean;
            }
        }

        $indices = [];
        foreach (range(1, 12) as $month) {
            $list = $ratios[$month] ?? [];
            $indices[$month] = $list === [] ? 1.0 : max(0.5, min(1.5, array_sum($list) / count($list)));
        }

        // Normalise so the indices average 1 (seasonality moves values between months, not the total).
        $mean = array_sum($indices) / 12;

        return array_map(fn (float $index) => $index / $mean, $indices);
    }

    /**
     * @param  list<float>  $values
     */
    private function stdDev(array $values): float
    {
        $mean = array_sum($values) / count($values);

        return sqrt(array_sum(array_map(fn (float $v) => ($v - $mean) ** 2, $values)) / max(1, count($values) - 1));
    }

    /**
     * @return array{value: float, low: float, high: float}
     */
    private function point(float $value, float $band): array
    {
        $value = max(0.0, $value);

        return [
            'value' => round($value, 2),
            'low' => round(max(0.0, $value - $band), 2),
            'high' => round($value + $band, 2),
        ];
    }
}
