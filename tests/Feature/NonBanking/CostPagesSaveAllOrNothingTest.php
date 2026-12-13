<?php

namespace Tests\Feature\NonBanking;

use App\Models\NonBankingService\Expense;
use App\Models\NonBankingService\FixedAsset;
use App\Models\NonBankingService\Study;

/**
 * * صفحات Expenses و Fixed Assets و Manpower كانت بتمسح القديم وبعدها تكتب الجديد من غير transaction. تاريخ واحد بره
 * * الدراسة في صفحة Expenses كان بيطلع 500 ويمسح كل المصروفات الشهرية (51 بند في نسخة من دراسة 184).
 */
class CostPagesSaveAllOrNothingTest extends NonBankingTestCase
{
	use SavesRevenuePages;

	private const POSITION_ID = 61;   // the study's only position (HR Director)

	private const TAB = 'fixed_monthly_repeating_amount';

	private function url(Study $study, string $path): string
	{
		return preg_replace('#/revenue-streams-breakdown/[^/]+$#', '/'.$path, $this->pageUrl($study, 'leasing'));
	}

	private function costState(Study $study): array
	{
		$state = [];
		foreach (['expenses', 'fixed_assets', 'manpowers', 'fixed_assets_loan_schedule_payments', 'income_statement_reports', 'cashflow_statement_reports'] as $table) {
			$state[$table] = $this->nb()->table($table)->where('study_id', $study->id)->get()->toArray();
		}

		return $state;
	}

	private function expensesModel(Study $study, array $rows, string $tab = self::TAB): array
	{
		$model = $this->getJson($this->url($study, 'expenses-fetch-old-data'))->assertOk()->json('model');
		$model['submit_button'] = 'save';
		$model[$tab]['sub_items'] = array_map(fn (array $row) => array_merge($model[$tab]['empty_row'], [
			'expense_category' => 'general-expense', 'expense_name_id' => $this->nb()->table('expense_names')->value('id'),
		], $row), $rows);

		return $model;
	}

	private function saveExpenses(Study $study, array $model)
	{
		return $this->postJson($this->url($study, 'expenses'), $model);
	}

	private function studyWithExpenses(): Study
	{
		$study = $this->signedInStudy();
		$this->saveExpenses($study, $this->expensesModel($study, [['amount' => 50000], ['amount' => 20000]]))->assertOk();
		$this->assertSame(['50000', '20000'], $this->amounts($study));

		return $study;
	}

	private function amounts(Study $study): array
	{
		return $this->nb()->table('expenses')->where('study_id', $study->id)->where('expense_type', 'Expense')->where('relation_name', self::TAB)->orderBy('id')->pluck('amount')->all();
	}

	public static function refusedRows(): array
	{
		$dates = 'Fixed Monthly Amount, row 2: please choose dates between 01/2026 and 12/2026.';

		return [
			'end date after the study' => [['end_date' => ['year' => 2028, 'month' => 11]], $dates],
			'start date before the study' => [['start_date' => ['year' => 2025, 'month' => 11]], $dates],
			'end date in the first year after the study' => [['end_date' => ['year' => 2027, 'month' => 0]], $dates],
			'no end date' => [['end_date' => null], 'Fixed Monthly Amount, row 2: please choose the start and end dates.'],
			'no start date' => [['start_date' => null], 'Fixed Monthly Amount, row 2: please choose the start and end dates.'],
			'start after the end' => [['start_date' => ['year' => 2026, 'month' => 10], 'end_date' => ['year' => 2026, 'month' => 8]], 'Fixed Monthly Amount, row 2: the start date must not be after the end date.'],
			'no category' => [['expense_category' => null], 'Fixed Monthly Amount, row 2: please choose the expense category.'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('refusedRows')]
	public function test_an_expense_that_cannot_be_calculated_is_refused_and_the_saved_expenses_stay(array $badRow, string $message): void
	{
		$study = $this->studyWithExpenses();
		$before = $this->costState($study);

		$this->saveExpenses($study, $this->expensesModel($study, [['amount' => 70000], ['amount' => 20000] + $badRow]))
			->assertStatus(422)->assertJsonPath('message', $message);

		$this->assertEquals($before, $this->costState($study));
	}

	public static function refusedRowsOfOtherTabs(): array
	{
		$months = 'One Time Expense, row 1: please enter at least 1 amortization month.';

		return [
			'one time, two years after the study' => ['one_time_expense', ['start_date' => ['year' => 2028, 'month' => 0]], 'One Time Expense, row 1: please choose dates between 01/2026 and 12/2026.'],
			'one time, the year after the study' => ['one_time_expense', ['start_date' => ['year' => 2027, 'month' => 5]], 'One Time Expense, row 1: please choose dates between 01/2026 and 12/2026.'],
			'one time without a date' => ['one_time_expense', ['start_date' => null], 'One Time Expense, row 1: please choose the date.'],
			'amortization months empty' => ['one_time_expense', ['amortization_months' => null], $months],
			'amortization months zero' => ['one_time_expense', ['amortization_months' => 0], $months],
			'percentage of nothing' => ['percentage_of_sales', ['percentage_of' => null], 'Expense As Percentage, row 1: please choose what the percentage is taken of.'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('refusedRowsOfOtherTabs')]
	public function test_a_row_of_another_tab_that_cannot_be_calculated_is_refused(string $tab, array $row, string $message): void
	{
		$study = $this->studyWithExpenses();

		$this->saveExpenses($study, $this->expensesModel($study, [['amount' => 5000] + $row], $tab))
			->assertStatus(422)->assertJsonPath('message', $message);
		$this->assertSame(['50000', '20000'], $this->amounts($study));
	}

	public static function amountsOfTabs(): array
	{
		return [
			'fixed' => [self::TAB, 'amount', 'Fixed Monthly Amount'], 'percentage' => ['percentage_of_sales', 'monthly_percentage', 'Expense As Percentage'], 'per contract' => ['cost_per_unit', 'monthly_cost_of_unit', 'Cost Per Contract'],
			'one time' => ['one_time_expense', 'amount', 'One Time Expense'], 'per employee' => ['expense_per_employee', 'monthly_cost_of_unit', 'Expense Per Employee'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('amountsOfTabs')]
	public function test_an_amount_without_an_expense_name_is_refused(string $tab, string $column, string $title): void
	{
		$study = $this->studyWithExpenses();

		// the page empties the name when the category changes
		$this->saveExpenses($study, $this->expensesModel($study, [[$column => 1000, 'expense_category' => 'cost-of-service', 'expense_name_id' => null]], $tab))
			->assertStatus(422)->assertJsonPath('message', $title.', row 1: please choose the expense name.');

		$this->assertSame(['50000', '20000'], $this->amounts($study));
	}

	public function test_a_row_without_a_name_and_amount_is_left_out(): void
	{
		$study = $this->studyWithExpenses();

		$this->saveExpenses($study, $this->expensesModel($study, [['amount' => 70000], ['amount' => 0, 'expense_name_id' => null], ['amount' => null, 'expense_name_id' => null]]))->assertOk();

		$this->assertSame(['70000'], $this->amounts($study));
	}

	public function test_an_expense_ending_in_the_year_after_a_shortened_study_opens_at_the_study_end(): void
	{
		$study = $this->studyWithExpenses();
		$this->nb()->table('expenses')->where('study_id', $study->id)->where('expense_type', 'Expense')->update(['end_date' => 17]);

		$model = $this->getJson($this->url($study, 'expenses-fetch-old-data'))->assertOk()->json('model');

		$this->assertEquals(['year' => 2026, 'month' => 11], $model[self::TAB]['sub_items'][0]['end_date']);
		$this->saveExpenses($study, $model)->assertOk();
		$this->assertSame(['50000', '20000'], $this->amounts($study));
	}

	public function test_two_wrong_tabs_give_one_message_at_a_time(): void
	{
		$study = $this->signedInStudy();
		$model = $this->expensesModel($study, [['expense_category' => null]]);
		$model['one_time_expense'] = $this->expensesModel($study, [['expense_category' => null]], 'one_time_expense')['one_time_expense'];

		$this->saveExpenses($study, $model)->assertStatus(422)->assertJsonPath('message', 'Fixed Monthly Amount, row 1: please choose the expense category.');
	}

	public static function tabs(): array
	{
		return array_map(fn (string $tab) => [$tab], ['fixed' => self::TAB, 'percentage' => 'percentage_of_sales', 'per contract' => 'cost_per_unit', 'one time' => 'one_time_expense', 'per employee' => 'expense_per_employee']);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('tabs')]
	public function test_empty_tax_rates_are_saved_as_zero(string $tab): void
	{
		$study = $this->signedInStudy();

		$this->saveExpenses($study, $this->expensesModel($study, [['amount' => 1000, 'percentage_of' => 'revenue', 'vat_rate' => null, 'withhold_tax_rate' => null]], $tab))->assertOk();

		$row = $this->nb()->table('expenses')->where('study_id', $study->id)->where('expense_type', 'Expense')->where('relation_name', $tab)->sole(['vat_rate', 'withhold_tax_rate']);
		$this->assertEquals([0, 0], [$row->vat_rate, $row->withhold_tax_rate]);
		$this->assertNotNull($row->vat_rate);
	}

	public function test_the_first_and_last_months_are_accepted_and_calculated(): void
	{
		$study = $this->signedInStudy();

		$this->saveExpenses($study, $this->expensesModel($study, [
			['amount' => 1000, 'start_date' => ['year' => 2026, 'month' => 0], 'end_date' => ['year' => 2026, 'month' => 11]],
			['amount' => 2000, 'start_date' => ['year' => 2026, 'month' => 11], 'end_date' => ['year' => 2026, 'month' => 11]],
		]))->assertOk();

		$sums = $this->nb()->table('expenses')->where('study_id', $study->id)->where('expense_type', 'Expense')->where('relation_name', self::TAB)->orderBy('id')->pluck('monthly_repeating_amounts')
			->map(fn (string $amounts) => array_sum(array_intersect_key(json_decode($amounts, true), range(0, 11))))->all();
		$this->assertEquals([12000, 2000], $sums);
	}

	public function test_the_page_gets_the_study_end_date_for_its_date_boxes(): void
	{
		$study = $this->signedInStudy();

		$this->getJson($this->url($study, 'expenses-fetch-old-data'))->assertOk()->assertJsonPath('studyEndDate', '2026-12-01');
	}

	public function test_an_expenses_save_that_fails_midway_changes_nothing_and_can_be_sent_again(): void
	{
		$study = $this->studyWithExpenses();
		$model = $this->expensesModel($study, [['amount' => 70000], ['amount' => 90000]]);
		$before = $this->costState($study);
		$fails = true;
		Expense::creating(function (Expense $expense) use (&$fails) {
			if ($fails && $expense->amount == 90000) {
				throw new \RuntimeException('the save failed midway');
			}
		});

		$this->saveExpenses($study, $model)->assertStatus(500);
		$this->assertEquals($before, $this->costState($study));

		$fails = false;
		$this->saveExpenses($study, $model)->assertOk();
		$this->assertSame(['70000', '90000'], $this->amounts($study));
	}

	public function test_a_fixed_assets_save_that_fails_midway_changes_nothing_and_can_be_sent_again(): void
	{
		$study = $this->signedInStudy();
		$nameId = $this->nb()->table('fixed_asset_names')->value('id');
		$save = function (array $costs) use ($study, $nameId) {
			$model = $this->getJson($this->url($study, 'fixed-assets-old-data'))->assertOk()->json('model');
			$model['ffe'] = array_map(fn (int $cost) => array_merge($model['ffe'][0], [
				'id' => 0, 'name_id' => $nameId, 'ffe_item_cost' => $cost, 'depreciation_duration' => 5, 'ffe_counts' => [8 => 1],
			]), $costs);

			return $this->postJson($this->url($study, 'fixed-assets/ffe'), ['submit_button' => 'save'] + $model);
		};
		$costs = fn () => $this->nb()->table('fixed_assets')->where('study_id', $study->id)->where('type', 'ffe')->orderBy('id')->pluck('ffe_item_cost')->all();
		$save([100000, 60000])->assertOk();
		$this->assertSame(['100000', '60000'], $costs());
		$before = $this->costState($study);
		$fails = true;
		FixedAsset::updating(function (FixedAsset $asset) use (&$fails) {
			if ($fails && $asset->ffe_item_cost == 60000) {
				throw new \RuntimeException('the calculation failed midway');
			}
		});

		$save([300000, 60000])->assertStatus(500);
		$this->assertEquals($before, $this->costState($study));

		$fails = false;
		$save([300000, 60000])->assertOk();
		$this->assertSame(['300000', '60000'], $costs());
	}

	public function test_a_manpower_save_with_a_position_deleted_meanwhile_changes_nothing(): void
	{
		$study = $this->signedInStudy();
		$row = fn (int $salary) => ['existing_count' => 2, 'monthly_net_salary' => $salary, 'hiring_counts' => array_fill_keys([8, 9, 10, 11], 0)];
		$save = fn (array $manpowers) => $this->postJson($this->url($study, 'departments'), ['submit_button' => 'save', 'manpowers' => $manpowers]);
		$salary = fn () => $this->nb()->table('manpowers')->where('study_id', $study->id)->value('monthly_net_salary');
		$save([self::POSITION_ID => $row(10000)])->assertOk();
		$this->assertSame('10000.00', $salary());
		$before = $this->costState($study);

		$save([self::POSITION_ID => $row(30000), 99999999 => $row(5000)])->assertStatus(500);
		$this->assertEquals($before, $this->costState($study));

		$save([self::POSITION_ID => $row(30000)])->assertOk();
		$this->assertSame('30000.00', $salary());
	}
}
