<?php

namespace Tests\Unit\NonBanking;

use App\Models\NonBankingService\Study;
use App\Services\NonBanking\StatementChecks;
use Tests\TestCase;

/**
 * * فحوصات أمر non-banking:audit على أرقام صغيرة: كل فحص بيقارن حاجتين لازم يبقوا متساويين ، والفرق أكبر من 1
 * * بيطلع بالسطر والشهر والرقمين. مثال: غلطة التوريق (دراسة 163) كانت الـ Net Cash = 0 في شهر 11 والصفحة 160,919,916.
 */
class StatementChecksTest extends TestCase
{
	private const MONTHS = [0, 1, 2];

	private function only(array $findings, string $check): array
	{
		return array_values(array_filter($findings, fn (array $finding) => $finding['check'] === $check));
	}

	private function balanceSheet(array $checkErrors): array
	{
		return [14 => ['main_items' => [14 => ['options' => ['title' => __('Check Error')], 'data' => $checkErrors]]]];
	}

	/** a cash flow page: opening cash, the in and out lines (their totals are the sums, as the page adds them) */
	private function cashFlow(array $opening, array $in, array $out): array
	{
		$total = function (array $lines): array {
			$sum = [];
			foreach (self::MONTHS as $month) {
				$sum[$month] = array_sum(array_map(fn (array $line) => $line['data'][$month] ?? 0, $lines));
			}

			return $sum;
		};

		return [
			-1 => ['main_items' => ['cash-and-banks' => ['data' => $opening]]],
			0 => ['main_items' => ['cash-in-flow' => ['data' => $total($in)]], 'sub_items' => $in],
			1 => ['main_items' => ['cash-out-flow' => ['data' => $total($out)]], 'sub_items' => $out],
		];
	}

	public function test_a_month_whose_balance_sheet_is_out_by_more_than_1_is_reported(): void
	{
		$this->assertSame([], StatementChecks::balanceSheet($this->balanceSheet([0, 0.5, -0.99]), self::MONTHS));

		$findings = StatementChecks::balanceSheet($this->balanceSheet([0, 0.5, -160919916.47]), self::MONTHS);
		$this->assertCount(1, $findings);
		$this->assertSame(['balance_sheet', 2], [$findings[0]['check'], $findings[0]['month']]);
		$this->assertEqualsWithDelta(-160919916.47, $findings[0]['difference'], 0.001);
	}

	public function test_the_net_cash_is_the_opening_cash_plus_the_cash_in_less_the_cash_out_the_page_shows(): void
	{
		$cash = $this->cashFlow([0 => 100, 1 => 150, 2 => 150], [__('Leasing Collection') => ['data' => [0 => 80, 1 => 50]]], [__('Salaries Payments') => ['data' => [0 => 30, 1 => 50]]]);

		$this->assertSame([], StatementChecks::netCash($cash, ['net_cash_before_extra_capital_injection' => [0 => 150, 1 => 150, 2 => 150]], self::MONTHS));

		// the stored net cash is short of the page by 100 in month 1 (the shape of the securitization error)
		$findings = StatementChecks::netCash($cash, ['net_cash_before_extra_capital_injection' => [0 => 150, 1 => 50, 2 => 150]], self::MONTHS);
		$this->assertCount(1, $findings);
		$this->assertSame(1, $findings[0]['month']);
		$this->assertEqualsWithDelta(150, $findings[0]['page'], 0.001);
		$this->assertEqualsWithDelta(50, $findings[0]['stored'], 0.001);
	}

	public function test_each_cash_line_is_compared_with_the_stored_columns_the_net_cash_adds_up(): void
	{
		// the page shows the collections left after the sale; the net cash adds the whole collection less the sold part
		$cash = $this->cashFlow([], [__('Leasing Collection') => ['data' => [0 => 100, 1 => 70]]], []);
		$stored = ['cashflow' => ['leasing_collection' => [0 => 100, 1 => 100], 'securitization_reverse_collection' => [1 => 30]], 'income' => []];
		$this->assertSame([], StatementChecks::cashLines($cash, $stored, self::MONTHS));

		$stored['cashflow']['leasing_collection'][1] = 90;
		$findings = StatementChecks::cashLines($cash, $stored, self::MONTHS);
		$this->assertCount(1, $findings);
		$this->assertSame(['cash_line', 'Loans collection', 1], [$findings[0]['check'], $findings[0]['line'], $findings[0]['month']]);
		$this->assertEqualsWithDelta(10, $findings[0]['difference'], 0.001);
	}

	public function test_a_cash_line_the_page_shows_that_the_net_cash_does_not_add_up_is_reported(): void
	{
		// a consumer-finance disbursement is on the page, and the net cash has no column for it
		$cash = $this->cashFlow([], [], [__('Consumer Finance New Portfolio Disbursement') => ['data' => [0 => 500]], 'some-new-line' => ['data' => [0 => 1]]]);

		$findings = StatementChecks::cashLines($cash, ['cashflow' => [], 'income' => []], self::MONTHS);

		$lines = $this->only($findings, 'cash_line');
		$this->assertCount(1, $lines);
		$this->assertSame(['New portfolio disbursements', 0], [$lines[0]['line'], $lines[0]['month']]);
		$this->assertEqualsWithDelta(500, $lines[0]['page'], 0.001);
		$coverage = $this->only($findings, 'coverage');
		$this->assertCount(1, $coverage);
		$this->assertSame('cash flow: some-new-line', $coverage[0]['line']);
	}

	public function test_every_column_the_net_cash_and_the_tax_add_up_has_a_page_line(): void
	{
		$this->assertSame([], StatementChecks::storedColumnsWithoutAPageLine());
		$this->assertContains('securitization_npv', Study::CASHFLOW_CASH_IN_COLUMNS);
		$this->assertContains('securitization_gain_or_loss', Study::TAX_REVENUE_COLUMNS);
	}

	public function test_the_profit_the_tax_is_calculated_on_is_the_ebt_of_the_income_statement(): void
	{
		$income = [11 => ['main_items' => ['ebt' => ['data' => [0 => 1000, 1 => 2000, 2 => 0]]]]];
		$stored = ['leasing_revenue' => [0 => 1500, 1 => 2500], 'total_general-expense' => [0 => 500, 1 => 500]];
		$this->assertSame([], StatementChecks::taxBase($income, $stored, self::MONTHS));

		// 163: 2027 was taxed without the gain of its sales
		$stored['securitization_gain_or_loss'] = [1 => -400];
		$findings = StatementChecks::taxBase($income, $stored, self::MONTHS);
		$this->assertCount(1, $findings);
		$this->assertSame(1, $findings[0]['month']);
		$this->assertEqualsWithDelta(400, $findings[0]['difference'], 0.001);
	}

	public function test_each_income_statement_line_is_compared_with_the_stored_columns_the_tax_adds_up(): void
	{
		// the bank interest on the page is the loans' interest less what was sold
		$income = [1 => ['sub_items' => ['New Portfolio Interest Expense' => ['data' => [0 => 50, 1 => 20]]]]];
		$stored = ['income' => ['leasing_bank_interest' => [0 => 50, 1 => 50], 'securitization_reverse_loan_interest_expense' => [1 => -30]], 'cashflow' => []];
		$this->assertSame([], StatementChecks::incomeLines($income, $stored, self::MONTHS));

		$stored['income']['leasing_bank_interest'][0] = 45;
		$findings = StatementChecks::incomeLines($income, $stored, self::MONTHS);
		$this->assertCount(1, $findings);
		$this->assertSame(['income_line', 'New portfolio interest expense', 0], [$findings[0]['check'], $findings[0]['line'], $findings[0]['month']]);
	}

	public function test_the_oda_statement_rolls_forward_month_by_month(): void
	{
		$oda = [
			'oda_opening_balances' => [0 => 1000, 1 => 1110, 2 => 1110],
			'oda_withdrawals' => [0 => 200, 1 => 0, 2 => 0],
			'settlements' => [0 => 100, 1 => 0, 2 => 0],
			'total_dues' => [0 => 1100, 1 => 1110, 2 => 1110],
			'oda_interests' => [0 => 10, 1 => 0, 2 => 0],
			'extra_odas_withdrawal' => [0 => 0, 1 => 0, 2 => 0],
			'end_balance' => [0 => 1110, 1 => 1110, 2 => 1110],
		];
		$this->assertSame([], StatementChecks::odaStatement(['oda_statements' => $oda, 'extra_capital_injection' => [0, 0, 0]], self::MONTHS));

		// month 2 starts from 900, not from month 1's 1,110 (its own month adds up)
		[$oda['oda_opening_balances'][2], $oda['total_dues'][2], $oda['end_balance'][2]] = [900, 900, 900];
		$findings = StatementChecks::odaStatement(['oda_statements' => $oda, 'extra_capital_injection' => [0, 0, 0]], self::MONTHS);
		$this->assertCount(1, $findings);
		$this->assertSame(['oda', 'ODA opening = last month end', 2], [$findings[0]['check'], $findings[0]['line'], $findings[0]['month']]);
	}

	public function test_the_cash_carries_from_one_month_to_the_next(): void
	{
		$cash = [
			'opening_cash' => 100, 'has_manual_equity_injection' => true, 'manual_equity_injection' => [0 => 0, 1 => 25, 2 => 0],
			'cash_and_bank_beginning_balances' => [0 => 100, 1 => 175, 2 => 160],
			'net_cash_before_extra_capital_injection' => [0 => 140, 1 => 160, 2 => 170],
			'extra_capital_injection' => [0 => 10, 1 => 0, 2 => 0],
			'cash_end_balances' => [0 => 150, 1 => 160, 2 => 170],
		];
		$this->assertSame([], StatementChecks::cashChain($cash, self::MONTHS));

		$cash['cash_end_balances'][2] = 175;
		$findings = StatementChecks::cashChain($cash, self::MONTHS);
		$this->assertSame(['cash_chain', 'cash end = net cash + extra', 2], [$findings[0]['check'], $findings[0]['line'], $findings[0]['month']]);
	}

	public function test_a_year_total_that_is_not_the_sum_nor_the_first_nor_the_last_month_is_for_review(): void
	{
		$yearWithItsMonths = [0 => [0 => '2026-01-01', 1 => '2026-02-01', 2 => '2026-03-01']];
		$tables = [0 => ['sub_items' => [
			'flow' => ['data' => [1, 2, 3], 'year_total' => [2 => 6]],
			'balance' => ['data' => [1, 2, 3], 'year_total' => [2 => 3]],
			'opening' => ['data' => [1, 2, 3], 'year_total' => [2 => 1]],
			'wrong' => ['data' => [1, 2, 3], 'year_total' => [2 => 9]],
		]]];

		$findings = StatementChecks::yearTotals('cash flow', $tables, $yearWithItsMonths);

		$this->assertCount(1, $findings);
		$this->assertSame(['year_total', 'cash flow: wrong', 2, 'review'], [$findings[0]['check'], $findings[0]['line'], $findings[0]['month'], $findings[0]['severity']]);
	}
}
