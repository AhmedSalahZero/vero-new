<?php

namespace Tests\Feature\NonBanking;

use App\Http\Controllers\NonBankingServices\IncomeStatementController;
use App\Models\NonBankingService\Study;
use Illuminate\Support\Facades\DB;

/**
 * * 3 غلطات طلعت من فحص non-banking:audit على الـ 54 دراسة (dump 2026-11-22): الصفحة بتحسب من المصدر ، والحساب ماشي بنسخة
 * * متخزنة قديمة أو فاضية. على دراسة 163 الحقيقية (Admin Fees الـ Microfinance = 6,624,000 في الشهر):
 * *   1. total_admin_fees في cashflow_statement_reports = NULL (32 دراسة قديمة ونسخها): الـ Net Cash من غير الرسوم والربح
 * *      بيها ، فالـ Balance Sheet بتختل بمجموع الرسوم (دراسة 111: −17,383,333.33 في شهر 1 وبيكبر كل شهر).
 * *   2. صف ECL لنوع تمويل مبقاش فيه قروض مكانش بيتحسب تاني: الـ Accumulated ECL القديم (12 شهر) بيختفي من الـ Balance Sheet
 * *      من غير ECL release في الربح (دراسة 122: 9,609,523.81 من يناير 2027).
 * *   3. oda_statements = NULL (الـ Income Statement عمره ما اتفتح): صفحة Cash In/Out بتقع (دراسات 88 و 91 و 131).
 */
class StaleStoredFiguresTest extends NonBankingTestCase
{
	private Study $study;

	protected function setUp(): void
	{
		parent::setUp();
		$this->study = $this->loadStudyFixture('study_163');
	}

	private function nb()
	{
		return DB::connection(NON_BANKING_SERVICE_CONNECTION_NAME);
	}

	/** the Income Statement (it calculates the cash flow and the tax again), the Cash In/Out with its ODA, the Balance Sheet */
	private function openThePages(): array
	{
		$income = (new IncomeStatementController())->index($this->companyOf($this->study), Study::findOrFail($this->study->id), true)['tableDataFormatted'];
		$study = Study::findOrFail($this->study->id);
		$cash = $study->getCashInOutFlowViewVars();
		$study->cashFlowForOdas($cash['netCashBeforeWorking']);
		$balanceSheet = Study::findOrFail($this->study->id)->getBalanceSheetViewVars(true)['tableDataFormatted'];

		return [$income, $cash['tableDataFormatted'], $balanceSheet];
	}

	private function assertBalanced(array $balanceSheet): void
	{
		$this->assertSame(__('Check Error'), $balanceSheet[14]['main_items'][14]['options']['title']);
		foreach (range(0, 35) as $month) {
			$this->assertEqualsWithDelta(0, (float) ($balanceSheet[14]['main_items'][14]['data'][$month] ?? 0), 1, "check error, month {$month}");
		}
	}

	private function stored(string $table, string $column, string $streamType = null): array
	{
		$query = $this->nb()->table($table)->where('study_id', $this->study->id);
		if ($streamType !== null) {
			$query->where('revenue_stream_type', $streamType);
		}

		return (array) json_decode((string) $query->value($column), true);
	}

	public function test_opening_the_income_statement_puts_the_admin_fees_in_the_net_cash_when_their_stored_copy_is_empty(): void
	{
		$this->nb()->table('cashflow_statement_reports')->where('study_id', $this->study->id)->update(['total_admin_fees' => null]);

		[, $cash, $balanceSheet] = $this->openThePages();

		// the Net Cash adds the same admin fees the page shows (6,624,000 in month 1); they were left out, and the Balance
		// Sheet was out by their running total
		$page = $cash[0]['sub_items']['monthly-admin-fees']['data'];
		$this->assertEqualsWithDelta(6624000, $page[0], 0.01);
		$stored = $this->stored('cashflow_statement_reports', 'total_admin_fees');
		foreach (range(0, 35) as $month) {
			$this->assertEqualsWithDelta((float) ($page[$month] ?? 0), (float) ($stored[$month] ?? 0), 0.01, "admin fees, month {$month}");
		}
		$this->assertSame($stored, $this->stored('income_statement_reports', 'total_admin_fees'), 'the tax adds up the same admin fees');
		$this->assertBalanced($balanceSheet);
	}

	public function test_the_credit_loss_reserve_of_a_stream_with_no_loans_left_leaves_the_balance_sheet_through_the_income_statement(): void
	{
		// 163 has no reverse-factoring loan; its reverse-factoring ECL row keeps a reserve of 1,000 from an older calculation, for 12 months only
		$this->nb()->table('ecl_and_new_portfolio_funding_rates')->where('study_id', $this->study->id)->where('revenue_stream_type', Study::REVERSE_FACTORING)->update([
			'ecl_rates' => json_encode(array_fill(0, 12, 1)),
			'monthly_ecl_values' => json_encode([0 => 1000] + array_fill(1, 11, 0)),
			'accumulated_ecl_values' => json_encode(array_fill(0, 12, 1000)),
		]);

		[, , $balanceSheet] = $this->openThePages();

		// the reserve went from the Balance Sheet in month 13 with no ECL release in the profit (out by 1,000 from then)
		$this->assertBalanced($balanceSheet);
		$this->assertEqualsWithDelta(0, array_sum(array_map('abs', $this->stored('ecl_and_new_portfolio_funding_rates', 'accumulated_ecl_values', Study::REVERSE_FACTORING))), 0.01);
		$this->assertEqualsWithDelta(0, array_sum(array_map('abs', $this->stored('ecl_and_new_portfolio_funding_rates', 'monthly_ecl_values', Study::REVERSE_FACTORING))), 0.01);
	}

	public function test_a_reserve_for_loans_that_no_longer_exist_is_not_kept_even_when_it_covers_the_whole_study(): void
	{
		// the same old reverse-factoring reserve, for all 36 months: the Balance Sheet balances, but it carries a reserve and the profit an
		// expense for reverse-factoring loans the study does not have (leasing, ijara and microfinance are calculated again with every
		// cash flow, by calculateSecuritizationLoans, so it is the other streams: portfolio mortgage in study 122)
		$this->nb()->table('ecl_and_new_portfolio_funding_rates')->where('study_id', $this->study->id)->where('revenue_stream_type', Study::REVERSE_FACTORING)->update([
			'ecl_rates' => json_encode(array_fill(0, 12, 1)),
			'monthly_ecl_values' => json_encode([0 => 1000] + array_fill(1, 35, 0)),
			'accumulated_ecl_values' => json_encode(array_fill(0, 36, 1000)),
		]);

		[, , $balanceSheet] = $this->openThePages();

		$this->assertBalanced($balanceSheet);
		$this->assertEqualsWithDelta(0, array_sum(array_map('abs', $this->stored('ecl_and_new_portfolio_funding_rates', 'accumulated_ecl_values', Study::REVERSE_FACTORING))), 0.01);
	}

	/** the columns the Income Statement page writes, empty in studies 88, 91 and 131 (their statements were never calculated) */
	private const NEVER_CALCULATED = [
		'cashflow_statement_reports' => ['cash_and_bank_beginning_balances', 'cash_end_balances', 'cash_opening_balances', 'consumer-finance_loan_withdrawal_amount', 'corporate_taxes_end_balances', 'corporate_taxes_payments', 'existing_long_term_loans_payment', 'existing_other_creditors_payment', 'existing_other_debtors_collection', 'existing_other_long_term_liabilities_payment', 'existing_portfolio_collection', 'existing_portfolio_loans_payment', 'extra_capital_injection', 'ffe_loan_withdrawal', 'fixed_asset_loan_schedule_payments', 'fixed_asset_payments', 'interest_corridor_changes', 'loans_interest_corridor_changes', 'manual_capital_injection', 'manual_equity_injection', 'microfinance_disbursements', 'microfinance_loan_withdrawal_amount', 'net_cash_before_extra_capital_injection', 'new_branches_rent_payments', 'oda_statements', 'opening_dividend_payments', 'other_long_term_asset_collections', 'portfolio-mortgage_loan_withdrawal_amount', 'profit_distributions', 'rent_payment', 'salary_payments', 'salary_tax_social_insurance_payments', 'securitization_bank_settlement', 'securitization_collection_revenues', 'securitization_early_settlement_expense', 'securitization_expense', 'securitization_npv', 'securitization_reverse_collection', 'securitization_reverse_loan_payment', 'total_existing_long_term_loans_payment', 'total_existing_other_creditors_payment', 'total_existing_other_debtors_collection', 'total_existing_other_long_term_liabilities_payment', 'total_fixed_asset_replacement_costs', 'total_other_long_term_asset_collections'],
		'income_statement_reports' => ['corporate_taxes', 'corporate_taxes_end_balance', 'depreciation_expenses', 'existing_ecl_expenses', 'existing_interests_expense', 'existing_interests_revenues', 'existing_loans_interests_expense', 'fixed_asset_loan_interest_expenses', 'interest_cash_surplus', 'interest_corridor_changes', 'loans_interest_corridor_changes', 'manpower_expenses', 'new_branches_rent_amortization', 'new_branches_rent_interest', 'non_performing_existing_ecl_expenses', 'oda_interests', 'opening_depreciation_expenses', 'rent_interest', 'right_of_user_amortization', 'securitization_collection_revenues', 'securitization_early_settlement_expense', 'securitization_expense', 'securitization_gain_or_loss', 'securitization_reverse_interest_revenues', 'securitization_reverse_loan_interest_expense', 'total_manpower_expenses'],
	];

	public function test_the_cash_in_out_page_opens_before_the_income_statement_was_ever_opened(): void
	{
		// as studies 88, 91 and 131 are stored: the reports' rows exist, and nothing the Income Statement writes is in them
		foreach (self::NEVER_CALCULATED as $table => $columns) {
			$this->nb()->table($table)->where('study_id', $this->study->id)->update(array_fill_keys($columns, null));
		}
		$this->nb()->table('income_statements')->where('study_id', $this->study->id)->delete();

		// the page (CashInOutFlowController::view): the cash flow, then its ODA statement
		$study = Study::findOrFail($this->study->id);
		$cash = $study->getCashInOutFlowViewVars();
		$study->cashFlowForOdas($cash['netCashBeforeWorking']);

		$this->assertSame([], $cash['tableDataFormatted'][0]['sub_items'][__('ODAs Withdrawal Amount')]['data']);
		$this->assertSame([], $cash['tableDataFormatted'][1]['sub_items'][__('ODAs Settlements')]['data']);
		$this->assertSame([], $cash['tableDataFormatted'][0]['sub_items'][__('Cash Surplus Interest')]['data']);
		// and its "Go To Balance Sheet" button (BalanceSheetController::view): it stopped too, a TypeError on the corporate taxes
		$balanceSheet = Study::findOrFail($this->study->id)->getBalanceSheetViewVars()['tableDataFormatted'];
		$this->assertSame(__('Check Error'), $balanceSheet[14]['main_items'][14]['options']['title']);
	}
}
