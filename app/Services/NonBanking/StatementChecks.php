<?php

namespace App\Services\NonBanking;

use App\Models\NonBankingService\Study;

/**
 * * فحوصات أمر non-banking:audit. كل فحص بيقارن حاجتين لازم يبقوا متساويين ، وأي فرق أكبر من 1 بيطلع "finding" فيه
 * * الفحص والسطر والشهر ورقم الصفحة والرقم المتخزن والفرق (الصفحة − المتخزن).
 * *
 * * الصفحات بتحسب أغلب سطورها من جداول المصدر وقت فتحها ، والأرقام اللي بتتنقل بين التقارير (الـ Net Cash ، والضريبة ،
 * * والكاش في الميزانية) بتتحسب من أعمدة متخزنة: لو الاتنين اختلفوا ، العميل بيشوف رقم والحساب ماشي برقم تاني.
 * * مثال (دراسة 163 قبل 39e9daff): الصفحة فيها NPV التوريق في شهر 11 = 513,198,001.78 ، والعمود المتخزن 0 ، فالـ Net
 * * Cash كان ناقص 160,919,916.48 والميزانية مش متزنة.
 * *
 * * الفحوصات pure: بتاخد جداول الصفحات (tableDataFormatted) والصفوف المتخزنة كـ arrays ، ومفيش DB (StudyAudit بيجمعهم).
 */
final class StatementChecks
{
	public const TOLERANCE = 1.0;

	/** the revenue streams, as the statements spell them ('leasing' → the page's "Leasing Collection") */
	private const STREAMS = [
		Study::LEASING, Study::DIRECT_FACTORING, Study::REVERSE_FACTORING, Study::IJARA,
		Study::PORTFOLIO_MORTGAGE, Study::MICROFINANCE, Study::CONSUMER_FINANCE,
	];

	/** the income statement's expense tabs and the stored total of each (IncomeStatementController::index) */
	private const EXPENSE_TABS = [
		1 => 'total_cost-of-service',
		3 => 'total_other-operation-expense',
		4 => 'total_marketing-expense',
		5 => 'total_sales-expense',
		6 => 'total_general-expense',
	];

	private const RATIO_LINES = ['% Of Revenue', 'growth-rate', 'revenues-percentage'];

	/** 1. the balance sheet's Check Error, every month */
	public static function balanceSheet(array $balanceSheet, array $months): array
	{
		$checkErrors = null;
		foreach ($balanceSheet as $tab) {
			foreach ($tab['main_items'] ?? [] as $item) {
				if (($item['options']['title'] ?? null) === __('Check Error')) {
					$checkErrors = (array) ($item['data'] ?? []);
				}
			}
		}
		if ($checkErrors === null) {
			return [self::finding('balance_sheet', 'the balance sheet has no Check Error line', null, null, null)];
		}
		$findings = [];
		foreach ($months as $month) {
			$checkError = self::at($checkErrors, $month);
			if (abs($checkError) > self::TOLERANCE) {
				$findings[] = self::finding('balance_sheet', __('Check Error'), $month, $checkError, 0.0);
			}
		}

		return $findings;
	}

	/** 2. the stored Net Cash Before Extra Capital Injection = the page's opening cash + total cash in − total cash out */
	public static function netCash(array $cashFlow, array $storedCashflow, array $months): array
	{
		$opening = (array) ($cashFlow[-1]['main_items']['cash-and-banks']['data'] ?? []);
		$cashIn = (array) ($cashFlow[0]['main_items']['cash-in-flow']['data'] ?? []);
		$cashOut = (array) ($cashFlow[1]['main_items']['cash-out-flow']['data'] ?? []);
		$page = [];
		foreach ($months as $month) {
			$page[$month] = self::at($opening, $month) + self::at($cashIn, $month) - self::at($cashOut, $month);
		}

		return self::compare('net_cash', 'Net Cash Before Extra Capital Injection = Cash And Banks + Total CashIn − Total CashOut', $page, (array) ($storedCashflow['net_cash_before_extra_capital_injection'] ?? []), $months);
	}

	/**
	 * 3 + 4. every Cash In/Out line (or group of lines) = the stored columns the Net Cash adds up for it; a line no rule
	 * knows is reported (coverage)
	 *
	 * @param  array{cashflow: array, income: array}  $stored
	 */
	public static function cashLines(array $cashFlow, array $stored, array $months): array
	{
		return self::compareLines('cash_line', 'cash flow', $cashFlow, [0, 1], self::cashRules(), $stored, $months);
	}

	/**
	 * 5 (per line). every Income Statement line (or group of lines) = the stored columns the tax adds up for it
	 *
	 * @param  array{cashflow: array, income: array}  $stored
	 */
	public static function incomeLines(array $incomeStatement, array $stored, array $months): array
	{
		return self::compareLines('income_line', 'income statement', $incomeStatement, array_merge([0, 8, 10], array_keys(self::EXPENSE_TABS)), self::incomeRules(), $stored, $months);
	}

	/** 5. the profit before tax the tax is calculated on (the stored columns) = the income statement's EBT */
	public static function taxBase(array $incomeStatement, array $storedIncome, array $months): array
	{
		$stored = [];
		foreach ($months as $month) {
			$stored[$month] = 0.0;
			foreach (Study::TAX_REVENUE_COLUMNS as $column) {
				$stored[$month] += self::at((array) ($storedIncome[$column] ?? []), $month);
			}
			foreach (Study::TAX_EXPENSE_COLUMNS as $column) {
				$stored[$month] -= self::at((array) ($storedIncome[$column] ?? []), $month);
			}
		}

		return self::compare('tax_base', 'EBT = the profit before tax the corporate tax is calculated on', (array) ($incomeStatement[11]['main_items']['ebt']['data'] ?? []), $stored, $months);
	}

	/** 6. the ODA statement: each month adds up, and starts where the month before ended */
	public static function odaStatement(array $storedCashflow, array $months): array
	{
		$oda = (array) ($storedCashflow['oda_statements'] ?? []);
		if (! $oda) {
			return [];
		}
		$series = fn (string $key) => (array) ($oda[$key] ?? []);
		$dues = $end = $extra = $opening = [];
		$previousMonth = null;
		foreach ($months as $month) {
			$dues[$month] = self::at($series('oda_opening_balances'), $month) + self::at($series('oda_withdrawals'), $month) - self::at($series('settlements'), $month);
			$end[$month] = self::at($series('total_dues'), $month) + self::at($series('oda_interests'), $month) + self::at($series('extra_odas_withdrawal'), $month);
			$extra[$month] = self::at((array) ($storedCashflow['extra_capital_injection'] ?? []), $month);
			$opening[$month] = $previousMonth === null ? self::at($series('oda_opening_balances'), $month) : self::at($series('end_balance'), $previousMonth);
			$previousMonth = $month;
		}

		return array_merge(
			self::compare('oda', 'ODA total dues = opening + withdrawal − settlement', $dues, $series('total_dues'), $months),
			self::compare('oda', 'ODA end = total dues + interest + extra withdrawal', $end, $series('end_balance'), $months),
			self::compare('oda', 'ODA extra withdrawal = extra capital injection', $extra, $series('extra_odas_withdrawal'), $months),
			self::compare('oda', 'ODA opening = last month end', $opening, $series('oda_opening_balances'), $months),
		);
	}

	/** 7. the cash carries from one month to the next (recalculateCashflowStatement's loop) */
	public static function cashChain(array $storedCashflow, array $months): array
	{
		$series = fn (string $key) => (array) ($storedCashflow[$key] ?? []);
		$manualEquity = ! empty($storedCashflow['has_manual_equity_injection']) ? $series('manual_equity_injection') : [];
		$end = $opening = [];
		$previousMonth = null;
		foreach ($months as $month) {
			$end[$month] = self::at($series('net_cash_before_extra_capital_injection'), $month) + self::at($series('extra_capital_injection'), $month);
			$openingCash = $previousMonth === null ? (float) ($storedCashflow['opening_cash'] ?? 0) : self::at($series('cash_end_balances'), $previousMonth);
			$opening[$month] = $openingCash + self::at($manualEquity, $month);
			$previousMonth = $month;
		}

		return array_merge(
			self::compare('cash_chain', 'cash end = net cash + extra', $end, $series('cash_end_balances'), $months),
			self::compare('cash_chain', 'opening cash = last month end + manual equity', $opening, $series('cash_and_bank_beginning_balances'), $months),
		);
	}

	/** 8. a year total that is not the sum, the first or the last month of its year: for review, not an error */
	public static function yearTotals(string $report, array $tables, array $yearWithItsMonths): array
	{
		$findings = [];
		foreach ($tables as $tab) {
			foreach (array_merge($tab['main_items'] ?? [], $tab['sub_items'] ?? []) as $id => $item) {
				if (in_array((string) $id, self::RATIO_LINES, true) || ! empty($item['options']['is-percentage']) || ! isset($item['data'], $item['year_total'])) {
					continue;
				}
				$data = (array) $item['data'];
				foreach ($yearWithItsMonths as $yearMonths) {
					$monthsOfTheYear = array_keys((array) $yearMonths);
					$lastMonth = end($monthsOfTheYear);
					if ($lastMonth === false || ! array_key_exists($lastMonth, (array) $item['year_total'])) {
						continue;
					}
					$yearTotal = (float) $item['year_total'][$lastMonth];
					$sum = array_sum(array_map(fn ($month) => self::at($data, $month), $monthsOfTheYear));
					$candidates = [$sum, self::at($data, $lastMonth), self::at($data, $monthsOfTheYear[0])];
					if (min(array_map(fn (float $candidate) => abs($candidate - $yearTotal), $candidates)) > self::TOLERANCE) {
						$findings[] = self::finding('year_total', $report.': '.$id, $lastMonth, $yearTotal, $sum, 'review', 'the year total is neither the sum, the first nor the last month of the year');
					}
				}
			}
		}

		return $findings;
	}

	/** the columns the Net Cash or the tax add up that no page line is compared with (empty = every column is checked) */
	public static function storedColumnsWithoutAPageLine(): array
	{
		$covered = ['cashflow' => [], 'income' => []];
		foreach ([self::cashRules(), self::incomeRules()] as $rules) {
			foreach ($rules as $rule) {
				foreach ($rule['stored'] as [$source, $column]) {
					$covered[$source][$column] = true;
				}
			}
		}
		$cashColumns = array_merge(Study::CASHFLOW_CASH_IN_COLUMNS, Study::CASHFLOW_CASH_OUT_COLUMNS, ['securitization_reverse_collection', 'securitization_reverse_loan_payment']);
		$taxColumns = array_merge(Study::TAX_REVENUE_COLUMNS, Study::TAX_EXPENSE_COLUMNS);

		return array_values(array_merge(
			array_map(fn ($column) => 'cash flow: '.$column, array_filter($cashColumns, fn ($column) => ! isset($covered['cashflow'][$column]))),
			array_map(fn ($column) => 'income statement: '.$column, array_filter($taxColumns, fn ($column) => ! isset($covered['income'][$column]))),
		));
	}

	/**
	 * the Cash In/Out lines (getCashInOutFlowViewVars) and the columns recalculateCashflowStatement adds up for them.
	 * A stream's column is only there when the Net Cash adds it up (a consumer-finance disbursement has no column, so its
	 * page line shows as a difference).
	 */
	private static function cashRules(): array
	{
		$in = fn (string $column) => in_array($column, Study::CASHFLOW_CASH_IN_COLUMNS, true);
		$out = fn (string $column) => in_array($column, Study::CASHFLOW_CASH_OUT_COLUMNS, true);
		$streams = fn (string $suffix, callable $isAddedUp) => array_values(array_map(fn ($column) => ['cashflow', $column, 1], array_filter(array_map(fn ($stream) => $stream.'_'.$suffix, self::STREAMS), $isAddedUp)));
		$streamLines = fn (string $suffix) => array_map(fn ($stream) => str_to_upper($stream).' '.$suffix, self::STREAMS);
		$one = fn (string $column, string $source = 'cashflow') => [[$source, $column, 1]];

		return [
			// cash in
			self::rule('Existing outstanding collection', [0], [__('Existing Outstanding Collection')], $one('existing_portfolio_collection')),
			self::rule('Existing portfolio corridor changes (gain)', [0], ['existing-portfolio-corridor-changes-interest'], $one('interest_corridor_changes')),
			self::rule('Loans collection', [0], $streamLines('Collection'), array_merge($streams('collection', $in), [['cashflow', 'securitization_reverse_collection', -1]])),
			self::rule('Bank loans received', [0], $streamLines('Loan Withdrawal Amount'), $streams('loan_withdrawal_amount', $in)),
			self::rule('ODAs withdrawal', [0], [__('ODAs Withdrawal Amount')], $one('oda_withdrawals')),
			self::rule('Cash surplus interest', [0], [__('Cash Surplus Interest')], $one('interest_cash_surplus', 'income')),
			self::rule('Securitization net present value', [0], [__('Securitization Net Present Value')], $one('securitization_npv')),
			self::rule('Securitization collection revenues', [0], [__('Securitization Collection Revenues')], $one('securitization_collection_revenues')),
			self::rule('Admin fees', [0], ['monthly-admin-fees'], $one('total_admin_fees')),
			self::rule('Other debtors collection', [0], [], $one('total_existing_other_debtors_collection'), prefix: 'other_debtors_opening_balances'),
			self::rule('Other long term assets collection', [0], [], $one('total_other_long_term_asset_collections'), prefix: 'other_long_term_assets_opening_balances'),
			self::rule('Fixed asset loan withdrawals', [0], [__('Fixed Asset Loan Withdrawals')], $one('ffe_loan_withdrawal')),
			self::rule('Equity injection', [0], [__('Equity Injection')], $one('manual_equity_injection')),
			// cash out
			self::rule('Existing portfolio loans payments', [1], ['existing_portfolio_loans_payments'], $one('existing_portfolio_loans_payment')),
			self::rule('Existing portfolio corridor changes (loss)', [1], [__('Existing Portfolio Corridor Changes ( (Gain) / Loss )')], $one('loans_interest_corridor_changes')),
			self::rule('New portfolio disbursements', [1], $streamLines('New Portfolio Disbursement'), $streams('disbursements', $out)),
			self::rule('Bank loans payments', [1], array_merge($streamLines('Bank Loan Payments'), [str_to_upper(Study::DIRECT_FACTORING).' Loan Payments']), array_merge($streams('payment', $out), [['cashflow', 'direct-factoring_bank_interest', 1], ['cashflow', 'securitization_reverse_loan_payment', -1]])),
			self::rule('Securitization bank loan settlements', [1], [__('Securitization Bank Loan Settlements')], $one('securitization_bank_settlement')),
			self::rule('Securitization bank early settlement expense', [1], [__('Securitization Bank Early Settlement Expense')], $one('securitization_early_settlement_expense')),
			self::rule('Securitization expenses', [1], [__('Securitization Expenses')], $one('securitization_expense')),
			self::rule('Expenses payments', [1], [], $one('total_expense_payments'), numeric: true),
			self::rule('Credit withhold taxes payments', [1], ['credit-withhold-payments'], $one('withhold_payments')),
			self::rule('Salaries payments', [1], [__('Salaries Payments')], $one('salary_payments')),
			self::rule('Salary taxes & social insurance', [1], [__('Salary Taxes & Social Insurance')], $one('salary_tax_social_insurance_payments')),
			self::rule('Corporate taxes payment', [1], [__('Corporate Taxes Payment')], $one('corporate_taxes_payments')),
			self::rule('Existing branches rent payment', [1], [__('Existing Branches Right Of Use Rent Payment')], $one('rent_payment')),
			self::rule('New branches rent payment', [1], [__('New Branches Right Of Use Rent Payment')], $one('new_branches_rent_payments')),
			self::rule('Dividend payment', [1], [__('Dividend Payment')], [['cashflow', 'opening_dividend_payments', 1], ['cashflow', 'profit_distribution_payments', 1]]),
			self::rule('Fixed asset payments', [1], [__('Fixed Asset Payments')], $one('fixed_asset_payments')),
			self::rule('Fixed asset replacement payments', [1], [__('Fixed Asset Replacement Payments')], $one('total_fixed_asset_replacement_costs')),
			self::rule('Fixed asset loan payments', [1], [__('Fixed Asset Loan Payments')], $one('fixed_asset_loan_schedule_payments')),
			self::rule('Other creditors payments', [1], [], $one('total_existing_other_creditors_payment'), prefix: 'other_credits_opening_balances'),
			self::rule('Existing long term loans payments', [1], [], $one('total_existing_long_term_loans_payment'), prefix: 'long_term_loan_opening_balances'),
			self::rule('Other long term liabilities payments', [1], [], $one('total_existing_other_long_term_liabilities_payment'), prefix: 'other_long_term_liabilities_opening_balances'),
			self::rule('ODAs settlements', [1], [__('ODAs Settlements')], $one('oda_settlements')),
		];
	}

	/** the Income Statement lines (IncomeStatementController::index) and the columns the tax adds up for them */
	private static function incomeRules(): array
	{
		$loanStreams = array_values(array_diff(self::STREAMS, [Study::DIRECT_FACTORING]));
		$income = fn (array $columns, int $sign = 1) => array_map(fn ($column) => ['income', $column, $sign], $columns);
		$expenseTabs = array_keys(self::EXPENSE_TABS);
		$rules = [
			// revenue
			self::rule('Existing portfolio interest', [0], ['cash-and-banks-opening-interest'], $income(['existing_interests_revenues'])),
			self::rule('Existing portfolio corridor changes (gain)', [0], ['existing-portfolio-corridor-changes-interest'], $income(['interest_corridor_changes'])),
			self::rule('Loans interest revenue', [0], $loanStreams, array_merge($income(array_map(fn ($stream) => $stream.'_revenue', $loanStreams)), $income(['securitization_reverse_interest_revenues']))),
			self::rule('Direct factoring revenue', [0], [Study::DIRECT_FACTORING], $income(['direct-factoring_revenue'])),
			self::rule('Securitization gain / (loss)', [0], ['securitization-gain-or-loss'], $income(['securitization_gain_or_loss'])),
			self::rule('Securitization collection revenues', [0], ['securitization-collection-revenues'], $income(['securitization_collection_revenues'])),
			self::rule('Admin fees', [0], ['monthly-admin-fees'], $income(['total_admin_fees'])),
			// cost of service
			self::rule('Existing portfolio interest expense', [1], [__('Existing Portfolio Interest Expense')], $income(['existing_interests_expense'])),
			self::rule('Existing portfolio corridor changes (loss)', [1], [__('Existing Portfolio Corridor Changes ( (Gain) / Loss )')], $income(['loans_interest_corridor_changes'])),
			self::rule('New portfolio interest expense', [1], ['New Portfolio Interest Expense'], array_merge($income(array_map(fn ($stream) => $stream.'_bank_interest', self::STREAMS)), $income(['securitization_reverse_loan_interest_expense']))),
			self::rule('ODAs interest expense', [1], [__('ODAs Interest Expense'), 'ODAs Interest Expense'], $income(['oda_interests'])),
			self::rule('Securitization bank early settlement expense', [1], [__('Securitization Bank Early Settlement Expense')], $income(['securitization_early_settlement_expense'])),
			self::rule('Securitization expenses', [1], [__('Securitization Expenses')], $income(['securitization_expense'])),
			self::rule('Manpower salaries', $expenseTabs, ['Manpower Salaries'], $income(['total_manpower_expenses'])),
			// ECL, depreciation and amortization
			self::rule('ECL expense', [8], [__('ECL Expense')], $income(['ecl_expenses', 'existing_ecl_expenses', 'non_performing_existing_ecl_expenses'])),
			self::rule('Depreciation expense', [8], ['total-depreciation'], $income(['depreciation_expenses', 'opening_depreciation_expenses'])),
			self::rule('Existing branches right of use amortization', [8], ['Existing Branches Right Of Use Amortization'], $income(['right_of_user_amortization'])),
			self::rule('New branches right of use amortization', [8], ['New Branches Right Of Use Amortization'], $income(['new_branches_rent_amortization'])),
			// net finance cost (the surplus cash interest is an income, so it is negative there)
			self::rule('Opening balance loans interests', [10], [__('Opening Balance Loans Interests')], $income(['existing_loans_interests_expense'])),
			self::rule('Fixed assets loans interests', [10], [__('Fixed Assets Loans Interests')], $income(['fixed_asset_loan_interest_expenses'])),
			self::rule('Existing branches rent liability interest', [10], [__('Existing Branches Rent Liability Interest')], $income(['rent_interest'])),
			self::rule('New branches rent liability interest', [10], [__('New Branches Rent Liability Interest')], $income(['new_branches_rent_interest'])),
			self::rule('Cash surplus interest', [10], [__('Cash Surplus Interest')], $income(['interest_cash_surplus'], -1)),
		];
		// every other line of an expense tab is one of the Expenses page's rows, added up in its category's total
		foreach (self::EXPENSE_TABS as $tab => $column) {
			$rules[] = self::rule('Expenses: '.$column, [$tab], [], $income([$column]), rest: true);
		}

		return $rules;
	}

	private static function rule(string $line, array $tabs, array $ids, array $stored, ?string $prefix = null, bool $numeric = false, bool $rest = false): array
	{
		return compact('line', 'tabs', 'ids', 'stored', 'prefix', 'numeric', 'rest');
	}

	private static function matches(array $rule, int $tab, int|string $id): bool
	{
		if (! in_array($tab, $rule['tabs'], true)) {
			return false;
		}

		return in_array((string) $id, array_map('strval', $rule['ids']), true)
			|| ($rule['prefix'] !== null && str_starts_with((string) $id, $rule['prefix']))
			|| ($rule['numeric'] && is_int($id))
			|| $rule['rest'];
	}

	private static function compareLines(string $check, string $report, array $tables, array $tabs, array $rules, array $stored, array $months): array
	{
		$page = array_fill_keys(array_keys($rules), []);
		$findings = [];
		foreach ($tabs as $tab) {
			foreach ($tables[$tab]['sub_items'] ?? [] as $id => $item) {
				// a specific rule first, the "rest of the tab" ones last
				$ruleIndex = null;
				foreach ([false, true] as $restRules) {
					foreach ($rules as $index => $rule) {
						if ($ruleIndex === null && $rule['rest'] === $restRules && self::matches($rule, $tab, $id)) {
							$ruleIndex = $index;
						}
					}
				}
				if ($ruleIndex === null) {
					$findings[] = self::finding('coverage', $report.': '.$id, null, null, null, 'error', 'a page line that no stored column is compared with');

					continue;
				}
				foreach ($months as $month) {
					$page[$ruleIndex][$month] = ($page[$ruleIndex][$month] ?? 0) + self::at((array) ($item['data'] ?? []), $month);
				}
			}
		}
		foreach ($rules as $index => $rule) {
			$storedSeries = [];
			foreach ($months as $month) {
				$storedSeries[$month] = 0.0;
				foreach ($rule['stored'] as [$source, $column, $sign]) {
					$storedSeries[$month] += $sign * self::at(self::storedColumn($stored, $source, $column), $month);
				}
			}
			$findings = array_merge($findings, self::compare($check, $rule['line'], $page[$index], $storedSeries, $months));
		}

		return $findings;
	}

	/** a stored series; the ODA settlements and the manual equity are kept as recalculateCashflowStatement uses them */
	private static function storedColumn(array $stored, string $source, string $column): array
	{
		$cashflow = (array) ($stored['cashflow'] ?? []);
		if ($source === 'cashflow' && $column === 'oda_settlements') {
			return (array) ($cashflow['oda_statements']['settlements'] ?? []);
		}
		if ($source === 'cashflow' && $column === 'manual_equity_injection') {
			return ! empty($cashflow['has_manual_equity_injection']) ? (array) ($cashflow['manual_equity_injection'] ?? []) : [];
		}

		return (array) ($stored[$source][$column] ?? []);
	}

	private static function compare(string $check, string $line, array $page, array $stored, array $months): array
	{
		$findings = [];
		foreach ($months as $month) {
			$pageValue = self::at($page, $month);
			$storedValue = self::at($stored, $month);
			if (abs($pageValue - $storedValue) > self::TOLERANCE) {
				$findings[] = self::finding($check, $line, $month, $pageValue, $storedValue);
			}
		}

		return $findings;
	}

	private static function at(array $series, int|string $month): float
	{
		$value = $series[$month] ?? 0;

		return is_numeric($value) ? (float) $value : 0.0;
	}

	private static function finding(string $check, string $line, ?int $month, ?float $page, ?float $stored, string $severity = 'error', ?string $note = null): array
	{
		$difference = $page === null ? null : $page - ($stored ?? 0.0);

		return compact('check', 'line', 'month', 'page', 'stored', 'difference', 'severity', 'note');
	}
}
