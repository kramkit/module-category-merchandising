<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Model;

class ExperimentResults
{
    private const Z_95 = 1.959963984540054;
    private const Z_80 = 0.841621233572914;
    private const CHI_SQUARE_01 = 6.6348966010212145;

    public const METRICS = [
        'buyers' => ['buyers', 'exposed'],
        'clickers' => ['clickers', 'exposed'],
        'cart_users' => ['cart_users', 'exposed'],
        'returned_buyers' => ['returned_buyers', 'exposed'],
        'buyer_returns' => ['returned_buyers', 'buyers']
    ];

    /**
     * Calculate planning and results without persisting request data.
     *
     * @param ExperimentInput $input
     */
    public function calculate(ExperimentInput $input): array
    {
        $plan = $input->baseline === null ? null : $this->plan($input->baseline, $input->mde);
        if ($input->action === 'plan') {
            return ['plan' => $plan];
        }

        $randomized = $input->comparison === 'randomized';
        $control = $input->groups['control'];
        $treatment = $input->groups['treatment'];
        $metrics = [];
        foreach (self::METRICS as $name => [$numerator, $denominator]) {
            $metrics[$name] = $this->metric(
                $control[$numerator],
                $control[$denominator],
                $treatment[$numerator],
                $treatment[$denominator],
                $randomized && ($name === 'buyers' || $name === 'returned_buyers')
            );
        }

        $balance = $randomized ? $this->balance($control['exposed'], $treatment['exposed']) : null;
        $guardrail = $randomized ? $this->guardrail($metrics['returned_buyers'], $input->returnLimit) : null;
        $status = match (true) {
            !$randomized => 'descriptive',
            $guardrail === 'breach' => 'stop_review',
            $balance === 'imbalanced' => 'sample_imbalance',
            $plan['sample_per_arm'] === null => 'target_out_of_range',
            min($control['exposed'], $treatment['exposed']) < $plan['sample_per_arm'] => 'below_target',
            !$input->reviewComplete => 'window_open',
            $metrics['buyers']['upper'] < 0 => 'lower_conversion',
            $metrics['buyers']['lower'] <= 0 => 'inconclusive',
            $guardrail !== 'clear' => 'guardrail_uncertain',
            default => 'higher_conversion'
        };
        return [
            'plan' => $plan,
            'comparison' => $input->comparison,
            'review_complete' => $randomized ? $input->reviewComplete : null,
            'return_limit' => $input->returnLimit,
            'control_exposed' => $control['exposed'],
            'treatment_exposed' => $treatment['exposed'],
            'metrics' => $metrics,
            'balance' => $balance,
            'guardrail' => $guardrail,
            'status' => $status
        ];
    }

    /**
     * Normal approximation for comparing two independent proportions at a fixed horizon.
     *
     * Use at least ten expected events and non-events in both planned groups.
     *
     * @param float $baseline
     * @param float $mde
     */
    private function plan(float $baseline, float $mde): array
    {
        $p = $baseline / 100;
        $lift = $mde / 100;
        $q = ($baseline + $mde) / 100;
        $mean = ($p + $q) / 2;
        $sdNull = sqrt(2 * $mean * (1 - $mean));
        $sdAlternative = sqrt($p * (1 - $p) + $q * (1 - $q));
        $n = ceil(max(
            ((self::Z_95 * $sdNull + self::Z_80 * $sdAlternative) / $lift) ** 2,
            10 / min($p, 1 - $q)
        ));
        return [
            'baseline' => $baseline,
            'mde' => $mde,
            'sample_per_arm' => $n <= ExperimentInput::MAX_COUNT ? (int)$n : null
        ];
    }

    /**
     * Compare rates and optionally calculate their difference interval.
     *
     * @param int $controlCount
     * @param int $controlSize
     * @param int $treatmentCount
     * @param int $treatmentSize
     * @param bool $interval
     */
    private function metric(
        int $controlCount,
        int $controlSize,
        int $treatmentCount,
        int $treatmentSize,
        bool $interval
    ): array {
        $control = $controlSize ? $controlCount / $controlSize : null;
        $treatment = $treatmentSize ? $treatmentCount / $treatmentSize : null;
        $difference = $control !== null && $treatment !== null ? $treatment - $control : null;
        $lower = $upper = null;
        if ($interval && $difference !== null) {
            [$controlLow, $controlHigh] = $this->wilson($control, $controlSize);
            [$treatmentLow, $treatmentHigh] = $this->wilson($treatment, $treatmentSize);
            $lower = max(-1, $difference - hypot($treatment - $treatmentLow, $controlHigh - $control));
            $upper = min(1, $difference + hypot($treatmentHigh - $treatment, $control - $controlLow));
        }
        return [
            'control_count' => $controlCount,
            'control_size' => $controlSize,
            'control_rate' => $control,
            'treatment_count' => $treatmentCount,
            'treatment_size' => $treatmentSize,
            'treatment_rate' => $treatment,
            'difference' => $difference,
            'lower' => $lower,
            'upper' => $upper
        ];
    }

    /**
     * Wilson score limits are combined without a pooled variance (Newcombe's method).
     *
     * @param float $rate
     * @param int $size
     */
    private function wilson(float $rate, int $size): array
    {
        $zSquared = self::Z_95 ** 2;
        $weight = 1 + $zSquared / $size;
        $center = $rate + $zSquared / (2 * $size);
        $margin = self::Z_95 * sqrt($rate * (1 - $rate) / $size + $zSquared / (4 * $size ** 2));
        return [max(0, ($center - $margin) / $weight), min(1, ($center + $margin) / $weight)];
    }

    /**
     * Check the 50/50 sample split with a one-degree-of-freedom chi-square statistic.
     *
     * @param int $control
     * @param int $treatment
     */
    private function balance(int $control, int $treatment): string
    {
        $total = $control + $treatment;
        if ($total < 10) {
            return 'too_small';
        }
        $chiSquare = ($treatment - $control) ** 2 / $total;
        return $chiSquare > self::CHI_SQUARE_01 ? 'imbalanced' : 'within_expectation';
    }

    /**
     * Compare return rate uncertainty to the preselected tolerance.
     *
     * @param array $metric
     * @param float $limit
     */
    private function guardrail(array $metric, float $limit): string
    {
        if ($metric['difference'] === null) {
            return 'unavailable';
        }
        $threshold = $limit / 100;
        if ($metric['lower'] > $threshold) {
            return 'breach';
        }
        return $metric['upper'] <= $threshold ? 'clear' : 'uncertain';
    }
}
