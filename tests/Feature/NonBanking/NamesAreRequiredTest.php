<?php

namespace Tests\Feature\NonBanking;

use App\Models\NonBankingService\Study;

/**
 * * اسم فاضي كان بيطلع رسالة SQL للمستخدم في الإضافة ، وفي التعديل كان بيتحفظ فاضي (قسم ، مصروف ، منتج ، فرع ، دراسة).
 */
class NamesAreRequiredTest extends NonBankingTestCase
{
	use SavesRevenuePages;

	public static function lists(): array
	{
		return [
			'leasing products' => ['store.leasing.categories', 'leasingCategories', 'title', 'leasing_categories'],
			'branches' => ['store.existing.branches', 'existingBranches', 'title', 'existing_branches'],
			'microfinance products' => ['store.microfinance.products', 'microfinanceProducts', 'title', 'microfinance_products'],
			'consumer finance products' => ['store.consumerfinance.products', 'consumerfinanceProducts', 'title', 'consumerfinance_products'],
			'expense names' => ['non.banking.store.expense.names', 'expenseNames', 'name', 'expense_names'],
			'fixed asset names' => ['non.banking.store.fixed.asset.names', 'fixedAssetNames', 'name', 'fixed_asset_names'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('lists')]
	public function test_a_list_row_without_a_name_is_refused(string $route, string $list, string $column, string $table): void
	{
		$study = $this->signedInStudy();
		$names = fn () => $this->nb()->table($table)->where('company_id', $study->company_id)->pluck($column)->all();
		$before = $names();
		$url = route($route, ['company' => $study->company_id]);

		$this->postJson($url, ['expense_type' => 'general-expense', $list => [['id' => 0, $column => 'First'], ['id' => 0, $column => null]]])
			->assertStatus(422)->assertJsonPath('message', 'Row 2: please enter the name.');

		$this->assertSame($before, $names());
	}

	public function test_a_saved_name_cannot_be_emptied(): void
	{
		$study = $this->signedInStudy();
		$url = route('store.leasing.categories', ['company' => $study->company_id]);
		$id = $this->nb()->table('leasing_categories')->insertGetId(['company_id' => $study->company_id, 'title' => 'Trucks']);

		$this->postJson($url, ['leasingCategories' => [['id' => $id, 'title' => '']]])->assertStatus(422);

		$this->assertSame('Trucks', $this->nb()->table('leasing_categories')->where('id', $id)->value('title'));
	}

	public function test_expense_names_cannot_be_emptied_on_their_edit_page(): void
	{
		$study = $this->signedInStudy();
		$id = $this->nb()->table('expense_names')->insertGetId(['company_id' => $study->company_id, 'expense_type' => 'general-expense', 'name' => 'Rent', 'is_employee_expense' => 0, 'is_branch_expense' => 0]);

		$this->putJson(route('non.banking.update.expense.names', ['company' => $study->company_id, 'expenseType' => 'general-expense']), ['expense_type' => 'general-expense', 'expenseNames' => [['id' => $id, 'name' => null]]])
			->assertStatus(422)->assertJsonPath('message', 'Row 1: please enter the name.');

		$this->assertSame('Rent', $this->nb()->table('expense_names')->where('id', $id)->value('name'));
	}

	public function test_a_fixed_asset_name_cannot_be_emptied_on_its_edit_page(): void
	{
		$study = $this->signedInStudy();
		$id = $this->nb()->table('fixed_asset_names')->insertGetId(['company_id' => $study->company_id, 'name' => 'Laptops']);
		$url = route('non.banking.update.fixed.asset.names', ['company' => $study->company_id, 'fixedAssetName' => $id]);

		$this->putJson($url, ['fixedAssetNames' => [['name' => '']]])->assertStatus(422)->assertJsonPath('message', 'Row 1: please enter the name.');
		$this->assertSame('Laptops', $this->nb()->table('fixed_asset_names')->where('id', $id)->value('name'));

		$this->putJson($url, ['fixedAssetNames' => [['name' => 'Computers']]])->assertOk();
		$this->assertSame('Computers', $this->nb()->table('fixed_asset_names')->where('id', $id)->value('name'));
	}

	public function test_a_department_and_its_positions_need_a_name(): void
	{
		$study = $this->signedInStudy();
		$departments = fn () => $this->nb()->table('departments')->where('company_id', $study->company_id)->pluck('name', 'id')->all();
		$before = $departments();
		$store = route('non.banking.store.departments', ['company' => $study->company_id, 'type' => 'general']);

		$this->postJson($store, ['name' => null, 'expense_type' => 'general-expense', 'positions' => [['id' => 0, 'name' => 'Manager']]])
			->assertStatus(422)->assertJsonPath('message', 'Please enter the department name.');
		$this->postJson($store, ['name' => 'Legal', 'expense_type' => 'general-expense', 'positions' => [['id' => 0, 'name' => null]]])
			->assertStatus(422)->assertJsonPath('message', 'Row 1: please enter the position name.');
		$id = (int) array_key_first($before);
		$this->putJson(route('non.banking.update.departments', ['company' => $study->company_id, 'department' => $id, 'type' => 'general']), ['name' => '', 'expense_type' => 'general-expense'])
			->assertStatus(422);

		$this->assertSame($before, $departments());
	}

	public function test_a_study_needs_a_name_and_its_empty_rates_are_zero(): void
	{
		$study = $this->signedInStudy();
		$count = $this->nb()->table('studies')->count();
		$data = ['name' => null, 'company_id' => $study->company_id, 'creator_id' => auth()->id(), 'company_nature' => 'new', 'main_functional_currency' => 'EGP',
			'study_start_date' => '2027-01', 'operation_start_date' => '2027-01', 'study_end_date' => '2027-12-01', 'duration_in_years' => 1, 'financial_year_start_month' => 'january',
			'corporate_taxes_rate' => null, 'salary_taxes_rate' => '', 'social_insurance_rate' => null, 'revenue_multiplier' => null, 'ebitda_multiplier' => null,
			'shareholder_equity_multiplier' => null, 'cost_of_equity_rate' => null, 'perpetual_growth_rate' => null, 'has_leasing' => 1];
		$url = route('store.non.banking.services', ['company' => $study->company_id]);

		$this->postJson($url, $data)->assertStatus(422)->assertJsonPath('message', 'Please enter the study name.');
		$this->assertSame($count, $this->nb()->table('studies')->count());

		$this->postJson($url, ['name' => 'Plan 2027'] + $data)->assertOk();
		$saved = Study::where('name', 'Plan 2027')->sole();
		$this->assertEquals([0, 0, 0], [$saved->corporate_taxes_rate, $saved->salary_taxes_rate, $saved->social_insurance_rate]);

		$this->putJson(route('non.banking.update.study', ['company' => $study->company_id, 'study' => $saved->id]), ['name' => ' '] + $data)->assertStatus(422);
		$this->assertSame('Plan 2027', $saved->fresh()->name);
	}

	public function test_a_copy_of_a_study_needs_a_name(): void
	{
		$study = $this->signedInStudy();
		$count = fn () => $this->nb()->table('studies')->count();
		$before = $count();
		$url = route('non.banking.copy.study', ['company' => $study->company_id, 'study' => $study->id]);

		$this->post($url, ['name' => ' '])->assertSessionHasErrors(['name' => 'Please enter the study name.']);
		$this->assertSame($before, $count());

		$this->post($url, ['name' => 'Copy of the plan'])->assertSessionHasNoErrors();
		$this->assertSame($before + 1, $count());
	}
}
