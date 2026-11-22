<?php

namespace Tests\Feature\NonBanking;

use App\Http\Controllers\NonBankingServices\IncomeStatementController;
use App\Models\NonBankingService\EquityOpeningBalance;
use App\Models\NonBankingService\FixedAssetOpeningBalance;
use App\Models\NonBankingService\Study;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * * التوريق: الـ NPV وسداد البنك والسداد المبكر ومصاريف التوريق والربح/الخسارة بتتسجل في شهر كل توريق.
 * * قبل كده calculateSecuritizationLoans كان بيجمعهم كلهم على شهر واحد: شهر بيع آخر قرض متباع ، فالـ Net Cash Before
 * * Extra Capital Injection والضريبة كانوا على الشهر ده بس ، وصفحات Cash In/Out وقائمة الدخل (اللي بتحسب كل توريق على
 * * شهره) والميزانية مكانوش متطابقين.
 * *
 * * مثال (دراسة 163 ، تبدأ يناير 2027): 9 توريقات في شهر 11 و23 و35 ، والـ NPV كله (2,047,674,984.74) كان على شهر 35.
 * * الكاش كان ناقص 160,919,916.47 من ديسمبر 2027 ، و442,422,875.85 من ديسمبر 2028 ، فالـ check error مكانش صفر ، وضريبة
 * * 2027 اتحسبت على 106,239,157.82 بدل 148,211,285.78 (ربح الصفحة قبل الضريبة).
 * * ولو مفيش ولا قرض متباع (توريق على شهر مفيهوش صرف ، عليه مصاريف بس) الشهر كان شهر آخر قرض خالص ، وده null لو مش
 * * متباع ، فالمصاريف كانت بتضيع.
 */
class SecuritizationCashPerSaleMonthTest extends NonBankingTestCase
{
	private const CHECK_ERROR_TAB = 14;

	private function nb()
	{
		return DB::connection(NON_BANKING_SERVICE_CONNECTION_NAME);
	}

	/** income statement (it runs the cash flow first) → cash flow → ODA → balance sheet, as the pages run them */
	private function statements(Study $study): array
	{
		$is = (new IncomeStatementController())->index($this->companyOf($study), Study::findOrFail($study->id), true)['tableDataFormatted'];
		$fresh = Study::findOrFail($study->id);
		$cf = $fresh->getCashInOutFlowViewVars()['tableDataFormatted'];
		$fresh->cashFlowForOdas($fresh->getCashInOutFlowViewVars()['netCashBeforeWorking']);
		$bs = Study::findOrFail($study->id)->getBalanceSheetViewVars(true)['tableDataFormatted'];

		return [$is, $cf, $bs];
	}

	private function stored(string $table, Study $study, string $column): array
	{
		return (array) json_decode((string) $this->nb()->table($table)->where('study_id', $study->id)->value($column), true);
	}

	private function assertSameMonths(array $expected, array $actual, string $what, array $months): void
	{
		foreach ($months as $month) {
			$this->assertEqualsWithDelta((float) ($expected[$month] ?? 0), (float) ($actual[$month] ?? 0), 0.01, "{$what}, month {$month}");
		}
	}

	/** what the statements stored = what the Cash In/Out and Income Statement pages show, month by month */
	private function assertStoredMatchesThePages(Study $study, array $is, array $cf, array $months): void
	{
		$cashLines = [
			'securitization_npv' => [0, __('Securitization Net Present Value')],
			'securitization_bank_settlement' => [1, __('Securitization Bank Loan Settlements')],
			'securitization_early_settlement_expense' => [1, __('Securitization Bank Early Settlement Expense')],
			'securitization_expense' => [1, __('Securitization Expenses')],
		];
		foreach ($cashLines as $column => [$tab, $title]) {
			$this->assertSameMonths($cf[$tab]['sub_items'][$title]['data'] ?? [], $this->stored('cashflow_statement_reports', $study, $column), "cash flow {$column}", $months);
		}
		$incomeLines = [
			'securitization_gain_or_loss' => [0, 'securitization-gain-or-loss'],
			'securitization_early_settlement_expense' => [1, __('Securitization Bank Early Settlement Expense')],
			'securitization_expense' => [1, __('Securitization Expenses')],
		];
		foreach ($incomeLines as $column => [$tab, $key]) {
			$this->assertSameMonths($is[$tab]['sub_items'][$key]['data'] ?? [], $this->stored('income_statement_reports', $study, $column), "income statement {$column}", $months);
		}
	}

	/** study 140 with its opening balances saved again with the current code, as the page's Save does (CashTaxAndDistributionsPhaseFiveTest) */
	private function study140(): Study
	{
		$study = $this->loadStudyFixture('study_140');
		foreach (EquityOpeningBalance::where('study_id', $study->id)->get() as $equity) {
			$equity->save();
		}
		foreach (FixedAssetOpeningBalance::where('study_id', $study->id)->get() as $asset) {
			$asset->save();
		}

		return $study;
	}

	private function securitize(Study $study, string $revenueStreamType, int $disbursementMonth, int $saleMonth, float $expense): void
	{
		$this->nb()->table('securitizations')->insert([
			'revenue_stream_type' => $revenueStreamType, 'disbursement_date' => $disbursementMonth, 'securitization_date' => $saleMonth,
			'discount_rate' => 18, 'collection_revenue_rate' => 0, 'early_settlements_expense_rate' => 1, 'expense_amount' => $expense,
			'study_id' => $study->id, 'company_id' => $study->company_id,
		]);
	}

	private function assertBalanced(array $bs, array $months): void
	{
		$this->assertSame(__('Check Error'), $bs[self::CHECK_ERROR_TAB]['main_items'][self::CHECK_ERROR_TAB]['options']['title']);
		foreach ($months as $month) {
			$this->assertEqualsWithDelta(0, (float) ($bs[self::CHECK_ERROR_TAB]['main_items'][self::CHECK_ERROR_TAB]['data'][$month] ?? 0), 1, "check error, month {$month}");
		}
	}

	public function test_the_client_study_163_records_each_of_its_nine_securitizations_in_its_own_month_and_balances(): void
	{
		$study = $this->loadStudyFixture('study_163');
		$months = range(0, 35);
		[$is, $cf, $bs] = $this->statements($study);

		// three sales of microfinance loans in each of December 2027, 2028 and 2029 (the sum of their schedules)
		$this->assertSameMonths([11 => 513198001.78, 23 => 681989770.20, 35 => 852487212.76], $this->stored('cashflow_statement_reports', $study, 'securitization_npv'), 'NPV', $months);
		$this->assertSameMonths([11 => 342278085.30, 23 => 385486810.84, 35 => 481858513.55], $this->stored('cashflow_statement_reports', $study, 'securitization_bank_settlement'), 'bank settlement', $months);
		$this->assertSameMonths([11 => 10000000, 23 => 15000000, 35 => 15000000], $this->stored('cashflow_statement_reports', $study, 'securitization_expense'), 'expenses', $months);
		$this->assertSameMonths([11 => 51972127.96, 23 => 68911126.86, 35 => 86138908.57], $this->stored('income_statement_reports', $study, 'securitization_gain_or_loss'), 'gain', $months);
		$this->assertStoredMatchesThePages($study, $is, $cf, $months);
		// the balance sheet was out by −160,919,916.47 from month 11 and −442,422,875.85 from month 23 to 34
		$this->assertBalanced($bs, $months);

		// each year's tax is on that year's profit before tax as the income statement shows it (2027 was taxed on
		// 106,239,157.82 while the page showed 148,211,285.78: the gain of its sales was taxed in 2029)
		$ebt = $this->ebtOf($is);
		$taxes = $this->stored('income_statement_reports', $study, 'corporate_taxes');
		$rate = (float) Study::findOrFail($study->id)->corporate_taxes_rate / 100;
		foreach ([2027 => range(0, 11), 2028 => range(12, 23), 2029 => range(24, 35)] as $year => $yearMonths) {
			$yearEbt = array_sum(array_map(fn (int $month) => (float) ($ebt[$month] ?? 0), $yearMonths));
			$this->assertGreaterThan(0, $yearEbt, "{$year} makes a profit, so no loss is carried forward");
			$this->assertEqualsWithDelta($yearEbt * $rate, array_sum(array_map(fn (int $month) => (float) ($taxes[$month] ?? 0), $yearMonths)), 1, "corporate tax {$year}");
		}
	}

	private function ebtOf(array $incomeStatement): array
	{
		foreach ($incomeStatement as $tab) {
			if (isset($tab['main_items']['ebt'])) {
				return (array) $tab['main_items']['ebt']['data'];
			}
		}
		$this->fail('the income statement has no EBT line');
	}

	public function test_sales_in_different_months_are_each_recorded_in_their_own_month(): void
	{
		$study = $this->study140();
		// leasing loans in September, October and December 2026, 60 % funded by the bank at 20 %
		[$september, $october, $november, $december] = [8, 9, 10, 11];
		$loanMonths = [$september => 1000000, $october => 2000000, $december => 500000];
		$categoryId = (int) $this->nb()->table('leasing_categories')->where('company_id', $study->company_id)->value('id');
		$this->nb()->table('leasing_revenue_stream_breakdowns')->insert([
			'category_id' => $categoryId, 'loan_nature' => 'fixed-at-end', 'loan_type' => 'normal', 'tenor' => 12, 'grace_period' => 0,
			'margin_rate' => 18, 'sensitivity_margin_rate' => 0, 'installment_interval' => 'quarterly', 'step_up' => 0, 'step_down' => 0,
			'step_interval' => 'annually', 'loan_amounts' => json_encode($loanMonths), 'monthly_loan_amounts' => json_encode($loanMonths),
			'study_id' => $study->id, 'company_id' => $study->company_id,
		]);
		$everyLoanMonth = fn (float $value) => json_encode(array_fill_keys(array_keys($loanMonths), $value));
		$this->nb()->table('ecl_and_new_portfolio_funding_rates')->insert([
			'revenue_stream_type' => Study::LEASING, 'study_id' => $study->id, 'company_id' => $study->company_id,
			'admin_fees_rates' => $everyLoanMonth(0), 'ecl_rates' => $everyLoanMonth(0),
			'equity_funding_rates' => $everyLoanMonth(40), 'equity_funding_values' => $everyLoanMonth(0),
			'new_loans_funding_rates' => $everyLoanMonth(60), 'new_loans_funding_values' => json_encode(array_map(fn ($amount) => $amount * 0.6, $loanMonths)),
			'monthly_new_loans_funding_values' => json_encode([]), 'monthly_admin_fees_amounts' => json_encode([]),
		]);
		$margins = json_decode((string) $this->nb()->table('general_and_reserve_assumptions')->where('study_id', $study->id)->value('bank_lending_margin_rates'), true);
		$margins['leasing'] = array_fill_keys(array_keys($margins['leasing']), 20);
		$this->nb()->table('general_and_reserve_assumptions')->where('study_id', $study->id)->update(['bank_lending_margin_rates' => json_encode($margins)]);
		Study::findOrFail($study->id)->storeFixedLoans(new Request(), Study::LEASING, 'leasingRevenueStreamBreakdown');
		// September's loans sold in November and October's in December (with a fee and an early settlement fee), December's
		// kept. Both sales used to go to December, the sale month of the last loan sold
		$this->securitize($study, Study::LEASING, $september, $november, 100000);
		$this->securitize($study, Study::LEASING, $october, $december, 250000);

		$months = range(0, 11);
		[$is, $cf, $bs] = $this->statements($study);

		$sales = $this->nb()->table('securitization_loan_schedules')->join('securitizations', 'securitizations.id', '=', 'securitization_loan_schedules.securitization_id')
			->where('securitization_loan_schedules.study_id', $study->id)->pluck('securitization_loan_schedules.net_present_value', 'securitizations.securitization_date');
		$this->assertGreaterThan(0, (float) $sales[$november]);
		$this->assertGreaterThan(0, (float) $sales[$december]);
		$this->assertSameMonths([$november => $sales[$november], $december => $sales[$december]], $this->stored('cashflow_statement_reports', $study, 'securitization_npv'), 'NPV', $months);
		$this->assertSameMonths([$november => 100000, $december => 250000], $this->stored('cashflow_statement_reports', $study, 'securitization_expense'), 'expenses', $months);
		$this->assertStoredMatchesThePages($study, $is, $cf, $months);
		$this->assertBalanced($bs, $months);
	}

	public function test_the_expenses_of_a_sale_with_no_loan_sold_are_not_lost(): void
	{
		// a leasing sale for September, when the study disburses no leasing loan: only its 100,000 fee, in November. With no
		// loan sold, the month came from the last loan of all (study 140's December microfinance loan, not sold: null), so the
		// fee was stored as {"": 100000} and the cash never paid it (the balance sheet was out by 100,000 from November)
		$study = $this->study140();
		[$september, $november] = [8, 10];
		$this->securitize($study, Study::LEASING, $september, $november, 100000);

		$months = range(0, 11);
		[$is, $cf, $bs] = $this->statements($study);

		$this->assertArrayNotHasKey('', $this->stored('cashflow_statement_reports', $study, 'securitization_expense'), 'nothing stored without a month');
		$this->assertSameMonths([$november => 100000], $this->stored('cashflow_statement_reports', $study, 'securitization_expense'), 'cash flow expenses', $months);
		$this->assertSameMonths([$november => 100000], $this->stored('income_statement_reports', $study, 'securitization_expense'), 'income statement expenses', $months);
		$this->assertStoredMatchesThePages($study, $is, $cf, $months);
		$this->assertBalanced($bs, $months);
	}
}
