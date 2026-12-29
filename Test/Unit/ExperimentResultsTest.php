<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Test\Unit;

use KramKit\CategoryMerchandising\Model\ExperimentInput;
use KramKit\CategoryMerchandising\Model\ExperimentResults;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ExperimentResultsTest extends TestCase
{
    /**
     * Check the normal-approximation sample target, sparse-outcome floor and supported limit.
     */
    public function testPlansPerArmAndHandlesSparseAndImpracticallyLargeDesigns(): void
    {
        self::assertSame(2213, $this->plan(5, 2));
        self::assertSame(10000, $this->plan(0.1, 10));
        self::assertNull($this->plan(5, 0.000001));
    }

    /**
     * Validate point estimates, confidence bounds and the return denominator.
     */
    public function testCalculatesIndependentDifferencesAndTwoSidedInterval(): void
    {
        $result = $this->calculate(self::holdout());
        $purchase = $result['metrics']['buyers'];
        self::assertSame('higher_conversion', $result['status']);
        self::assertSame('clear', $result['guardrail']);
        self::assertSame('within_expectation', $result['balance']);
        self::assertEqualsWithDelta(0.025, $purchase['difference'], 1e-12);
        self::assertEqualsWithDelta(0.01277470955, $purchase['lower'], 1e-10);
        self::assertEqualsWithDelta(0.03732799644, $purchase['upper'], 1e-10);
        self::assertEqualsWithDelta(0.002, $result['metrics']['returned_buyers']['difference'], 1e-12);
        self::assertEqualsWithDelta(0.0, $result['metrics']['buyer_returns']['difference'], 1e-12);
        self::assertNull($result['metrics']['buyer_returns']['lower']);
        self::assertNull($result['metrics']['clickers']['lower']);
        self::assertNull($result['metrics']['cart_users']['upper']);
    }

    /**
     * A sufficiently harmful return-rate interval surfaces even during follow-up.
     */
    public function testFlagsReturnBreachDuringReviewWindow(): void
    {
        $data = self::holdout();
        $data['treatment']['returned_buyers'] = 90;
        $data['review_complete'] = false;
        $result = $this->calculate($data);
        self::assertSame('stop_review', $result['status']);
        self::assertSame('breach', $result['guardrail']);
        self::assertGreaterThan(0.01, $result['metrics']['returned_buyers']['lower']);
    }

    /**
     * Keep decisions conservative across incomplete and uncertain results.
     *
     * @param array $changes
     * @param string $status
     */
    #[DataProvider('decisionCases')]
    public function testClassifiesDecision(array $changes, string $status): void
    {
        $result = $this->calculate(array_replace_recursive(self::holdout(), $changes));
        self::assertSame($status, $result['status']);
    }

    /**
     * Changes to the randomized fixture and the expected assessment.
     */
    public static function decisionCases(): iterable
    {
        yield 'imbalanced' => [['treatment' => ['exposed' => 3400]], 'sample_imbalance'];
        yield 'one arm short' => [
            ['control' => ['exposed' => 2212], 'treatment' => ['exposed' => 2213]],
            'below_target'
        ];
        yield 'window open' => [['review_complete' => false], 'window_open'];
        yield 'inconclusive conversion' => [['treatment' => ['buyers' => 150]], 'inconclusive'];
        yield 'unresolved return risk' => [['treatment' => ['returned_buyers' => 32]], 'guardrail_uncertain'];
        yield 'lower conversion' => [['treatment' => ['buyers' => 100]], 'lower_conversion'];
        yield 'out of range design' => [['mde' => 0.000001], 'target_out_of_range'];
    }

    /**
     * Historical contrasts have neither allocation checks nor experimental inference.
     */
    public function testHistoricalResultsOnlyDescribeObservedRates(): void
    {
        $groups = self::holdout();
        $result = $this->calculate([
            'action' => 'analyze', 'comparison' => 'historical',
            'control' => $groups['control'], 'treatment' => $groups['treatment']
        ]);
        self::assertSame('descriptive', $result['status']);
        self::assertNull($result['guardrail']);
        self::assertNull($result['balance']);
        self::assertNull($result['plan']);
        self::assertEqualsWithDelta(0.025, $result['metrics']['buyers']['difference'], 1e-12);
        self::assertNull($result['metrics']['buyers']['lower']);
    }

    /**
     * A zero denominator leaves the corresponding comparisons unavailable.
     */
    public function testHandlesMissingDenominators(): void
    {
        $data = self::holdout();
        $data['control'] = $data['treatment'] = array_fill_keys(ExperimentInput::COUNTS, 0);
        $result = $this->calculate($data);
        self::assertSame('below_target', $result['status']);
        self::assertSame('unavailable', $result['guardrail']);
        self::assertSame('too_small', $result['balance']);
        self::assertNull($result['metrics']['buyers']['control_rate']);
        self::assertNull($result['metrics']['buyer_returns']['difference']);
    }

    /**
     * Zero events yield a nonzero uncertainty band in small samples.
     */
    public function testZeroEventsRetainUncertainty(): void
    {
        $data = self::holdout();
        $data['control'] = $data['treatment'] = array_fill_keys(ExperimentInput::COUNTS, 0);
        $data['control']['exposed'] = $data['treatment']['exposed'] = 10;
        $result = $this->calculate($data);
        $purchase = $result['metrics']['buyers'];
        self::assertSame('uncertain', $result['guardrail']);
        self::assertEqualsWithDelta(-0.2775327999, $purchase['lower'], 1e-9);
        self::assertEqualsWithDelta(0.2775327999, $purchase['upper'], 1e-9);
    }

    /**
     * Representative concurrent category cohorts.
     */
    private static function holdout(): array
    {
        return [
            'action' => 'analyze', 'comparison' => 'randomized', 'baseline' => 5, 'mde' => 2,
            'return_limit' => 1, 'review_complete' => true,
            'control' => array_combine(ExperimentInput::COUNTS, [3000, 900, 400, 150, 12]),
            'treatment' => array_combine(ExperimentInput::COUNTS, [3000, 1050, 510, 225, 18])
        ];
    }

    /**
     * Run the planning action through payload validation.
     *
     * @param float $baseline
     * @param float $mde
     */
    private function plan(float $baseline, float $mde): ?int
    {
        return $this->calculate(['action' => 'plan', 'baseline' => $baseline, 'mde' => $mde])['plan']['sample_per_arm'];
    }

    /**
     * Run calculation on the same accepted input shape as the controller.
     *
     * @param array $data
     */
    private function calculate(array $data): array
    {
        return (new ExperimentResults())->calculate(new ExperimentInput(json_encode($data, JSON_THROW_ON_ERROR)));
    }
}
