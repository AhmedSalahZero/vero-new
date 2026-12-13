<?php

namespace Tests\Feature\NonBanking;

use App\Models\NonBankingService\Expense;
use App\Models\NonBankingService\Study;
use App\Providers\NonBankingServiceProvider;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\Event;
use RuntimeException;

/**
 * * تقصير الدراسة (3 سنين → سنتين): الحفظ كان بيطلع 500 بعد ما التواريخ اتغيرت ، وصفحة Expenses ماكانتش بتفتح بعدها.
 * * الشهور اللي بعد النهاية الجديدة بتفضل محفوظة ومابتتحسبش ، فلو الدراسة رجعت لطولها الأول ترجع زي ما كانت.
 * * الدراسة المستخدمة: Vero 163 (يناير 2027 – ديسمبر 2029).
 */
class StudyShorteningTest extends NonBankingTestCase
{
	use SavesRevenuePages;

	private string $start = '2027-01';

	private function changeYears(Study $study, int $years)
	{
		$flags = array_fill_keys(['has_leasing', 'has_direct_factoring', 'has_reverse_factoring', 'has_ijara_mortgage', 'has_portfolio_mortgage', 'has_micro_finance', 'has_securitization', 'has_consumer_finance'], 0);
		$response = $this->putJson(route('non.banking.update.study', ['company' => $study->company_id, 'study' => $study->id]), [
			'name' => $study->name,
			'study_start_date' => $this->start,
			'operation_start_date' => max($this->start, substr($study->operation_start_date, 0, 7)),
			// the page ends a study in the December of its last year
			'study_end_date' => (2026 + $years + (int) ($this->start !== '2027-01')).'-12-01',
			'duration_in_years' => $years,
		] + array_intersect_key($study->fresh()->getAttributes(), $flags));
		NonBankingServiceProvider::bindStudyDates($study->fresh());

		return $response;
	}

	private function url(Study $study, string $path): string
	{
		return preg_replace('#/revenue-streams-breakdown/[^/]+$#', '/'.$path, $this->pageUrl($study, 'leasing'));
	}

	private function results(Study $study, int $months): array
	{
		$results = [];
		foreach (['income_statement_reports', 'cashflow_statement_reports'] as $table) {
			foreach ((array) $this->nb()->table($table)->where('study_id', $study->id)->first() as $column => $value) {
				$series = is_string($value) ? json_decode($value, true) : null;
				if (is_array($series) && array_is_list($series)) {
					$results[$column] = array_map(fn ($amount) => is_numeric($amount) ? round((float) $amount, 2) : $amount, array_slice($series, 0, $months));
				}
			}
		}

		return array_filter($results, fn (array $series) => array_filter($series));
	}

	public static function years(): array
	{
		return ['two years' => [2], 'one year' => [1]];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('years')]
	public function test_a_shortened_study_is_calculated_and_its_expenses_open_and_save(int $years): void
	{
		$study = $this->signedInStudy('study_163');
		$this->changeYears($study, 3);
		$this->artisan('non-banking:recalculate', ['--study' => [$study->id]])->assertSuccessful();
		$revenue = fn () => array_map(fn ($amount) => round((float) $amount, 2), array_slice(json_decode($this->nb()->table('income_statement_reports')->where('study_id', $study->id)->value('microfinance_revenue'), true), 0, 12 * $years));
		$before = $revenue();
		$this->assertGreaterThan(0, array_sum($before));

		$this->changeYears($study, $years)->assertOk();

		$this->assertSame($before, $revenue(), 'the revenue of the months that stay');
		$model = $this->getJson($this->url($study, 'expenses-fetch-old-data'))->assertOk()->json('model');
		$ends = collect($model)->only($model['tableIds'])->flatMap(fn (array $tab) => array_column($tab['sub_items'], 'end_date'));
		$this->assertNotEmpty($ends->filter());
		$this->assertSame(2026 + $years, $ends->filter()->max('year'), 'no end date is after the new end');
		$this->postJson($this->url($study, 'expenses'), $model + ['submit_button' => 'save'])->assertOk();
	}

	public function test_an_expense_that_starts_after_the_new_end_is_shown_with_its_own_date(): void
	{
		$study = $this->signedInStudy('study_163');
		$row = Expense::where('study_id', $study->id)->where('expense_type', 'Expense')->where('relation_name', 'fixed_monthly_repeating_amount')->firstOrFail();
		$this->nb()->table('expenses')->where('id', $row->id)->update(['start_date' => 30, 'end_date' => 35]);

		$this->changeYears($study, 2)->assertOk();

		$rows = $this->getJson($this->url($study, 'expenses-fetch-old-data'))->assertOk()->json('model.fixed_monthly_repeating_amount.sub_items');
		$shown = collect($rows)->firstWhere('id', $row->id);
		$this->assertEquals(['year' => 2029, 'month' => 6], $shown['start_date']);
		$this->assertEquals(0, array_sum(json_decode($row->fresh()->getRawOriginal('monthly_repeating_amounts'), true)), 'nothing of it is counted');
	}

	public function test_a_study_made_shorter_and_long_again_has_its_first_results(): void
	{
		$study = $this->signedInStudy('study_163');
		$this->artisan('non-banking:recalculate', ['--study' => [$study->id]])->assertSuccessful();
		$before = $this->results($study, 36);
		$this->assertNotEmpty($before);

		$this->changeYears($study, 1)->assertOk();
		$this->changeYears($study, 3)->assertOk();

		$this->assertEquals($before, $this->results($study, 36));
	}

	public function test_one_year_made_two_is_calculated_again(): void
	{
		// both store the same 24 months, only the end date differs
		$study = $this->signedInStudy('study_163');
		$this->changeYears($study, 2)->assertOk();
		$twoYears = $this->results($study, 24);

		$this->changeYears($study, 1)->assertOk();
		$this->assertNotEquals($twoYears, $this->results($study, 24));
		$this->changeYears($study, 2)->assertOk();

		$this->assertEquals($twoYears, $this->results($study, 24));
	}

	public function test_the_pages_with_months_after_the_new_end_open_with_these_months(): void
	{
		$study = $this->signedInStudy('study_163');
		$this->nb()->table('new_branch_microfinance_opening_projections')->where('study_id', $study->id)->update(['start_date' => 30, 'operation_date' => 31, 'counts' => 2]);
		$this->assertSame(35, (int) $this->nb()->table('securitizations')->where('study_id', $study->id)->max('securitization_date'));

		$this->changeYears($study, 2)->assertOk();

		$this->get($this->url($study, 'securitization'))->assertOk()->assertSee('2029-12');
		$this->get($this->url($study, 'microfinance/new-branches'))->assertOk()->assertSee('2029-07');
		$this->get($this->url($study, 'balance-sheet'))->assertOk();
	}

	public function test_an_expense_keeps_its_end_when_the_page_is_saved_while_the_study_is_short(): void
	{
		$study = $this->signedInStudy('study_163');
		$end = fn () => Expense::where('study_id', $study->id)->where('expense_type', 'Expense')->where('relation_name', 'fixed_monthly_repeating_amount')->orderBy('expense_name_id')->pluck('end_date')->map(fn ($month) => (int) $month)->all();
		$before = $end();
		$this->assertSame(35, max($before));
		$this->changeYears($study, 2)->assertOk();
		$model = $this->getJson($this->url($study, 'expenses-fetch-old-data'))->assertOk()->json('model');

		// the page stays open after a save and sends the same rows again
		$this->postJson($this->url($study, 'expenses'), $model + ['submit_button' => 'save'])->assertOk();
		$this->postJson($this->url($study, 'expenses'), $model + ['submit_button' => 'save'])->assertOk();
		$this->assertSame($before, $end());

		$model['fixed_monthly_repeating_amount']['sub_items'] = array_map(fn (array $row) => ['end_date' => ['year' => 2028, 'month' => 5]] + $row, $model['fixed_monthly_repeating_amount']['sub_items']);
		$this->postJson($this->url($study, 'expenses'), $model + ['submit_button' => 'save'])->assertOk();
		$this->assertSame([17], array_values(array_unique($end())), 'the user chose June 2028');
	}

	public function test_an_expense_that_starts_after_the_new_end_is_saved_untouched(): void
	{
		$study = $this->signedInStudy('study_163');
		$row = Expense::where('study_id', $study->id)->where('expense_type', 'Expense')->where('relation_name', 'fixed_monthly_repeating_amount')->firstOrFail();
		$this->nb()->table('expenses')->where('id', $row->id)->update(['start_date' => 30, 'end_date' => 35]);
		$this->changeYears($study, 2)->assertOk();
		$model = $this->getJson($this->url($study, 'expenses-fetch-old-data'))->assertOk()->json('model');

		$this->postJson($this->url($study, 'expenses'), $model + ['submit_button' => 'save'])->assertOk();
		$this->assertTrue(Expense::where('study_id', $study->id)->where('start_date', 30)->where('end_date', 35)->exists());

		$items = &$model['fixed_monthly_repeating_amount']['sub_items'];
		$items[collect($items)->search(fn (array $item) => $item['id'] === $row->id)]['start_date'] = ['year' => 2029, 'month' => 0];
		$this->postJson($this->url($study, 'expenses'), $model + ['submit_button' => 'save'])->assertStatus(422);
	}

	public function test_a_longer_study_has_the_admin_fees_and_the_overdraft_of_its_new_months(): void
	{
		$study = $this->signedInStudy('study_163');
		$ids = $this->nb()->table('microfinance_product_sales_projects')->where('study_id', $study->id)->orderBy('id')->pluck('id');
		$this->nb()->table('microfinance_product_sales_projects')->where('id', $ids->first())->update(['funded_by' => 'by-odas']);
		$this->nb()->table('ecl_and_new_portfolio_funding_rates')->where('study_id', $study->id)->where('revenue_stream_type', 'microfinance')->update([
			'admin_fees_rates' => json_encode(array_fill(0, 36, 4)), 'equity_funding_rates' => json_encode(['by-mtls' => array_fill(0, 36, 20), 'by-odas' => array_fill(0, 36, 10)]),
		]);

		$this->changeYears($study, 4)->assertOk();

		$loans = ['by-odas' => 0, 'by-mtls' => 0];
		foreach ($this->nb()->table('microfinance_product_sales_projects')->where('study_id', $study->id)->get() as $product) {
			$loans[$product->funded_by] += json_decode($product->monthly_loan_amounts, true)[36] ?? 0;
		}
		$this->assertGreaterThan(0, $loans['by-odas']);
		$rates = $this->nb()->table('ecl_and_new_portfolio_funding_rates')->where('study_id', $study->id)->where('revenue_stream_type', 'microfinance')->first();
		$this->assertEqualsWithDelta(array_sum($loans) * 0.04, json_decode($rates->monthly_admin_fees_amounts, true)[36] ?? 0, 0.01);
		$this->assertEqualsWithDelta($loans['by-odas'] * 0.9, json_decode($rates->monthly_new_odas_funding_values, true)[36] ?? 0, 0.01);
		$this->assertEqualsWithDelta($loans['by-mtls'] * 0.8, json_decode($rates->monthly_new_loans_funding_values, true)[36] ?? 0, 0.01);
	}

	public function test_a_branch_expense_to_the_study_end_runs_to_every_new_end(): void
	{
		$study = $this->signedInStudy('study_163');
		$row = Expense::where('study_id', $study->id)->whereIn('expense_type', Study::BRANCH_EXPENSE_TYPES)->where('end_date', 35)->firstOrFail();

		$this->changeYears($study, 2)->assertOk();
		$this->changeYears($study, 5)->assertOk();

		$this->assertSame(59, (int) $row->fresh()->end_date);
	}

	private function branchExpense(Study $study, int $end): Expense
	{
		$row = Expense::where('study_id', $study->id)->whereIn('expense_type', Study::BRANCH_EXPENSE_TYPES)->firstOrFail();
		$this->nb()->table('expenses')->where('id', $row->id)->update(['end_date' => $end]);

		return $row;
	}

	public function test_a_branch_expense_that_ended_before_the_study_keeps_its_end(): void
	{
		$study = $this->signedInStudy('study_163');
		$row = $this->branchExpense($study, 23);   // December 2028, the study ends in December 2029

		$this->changeYears($study, 1)->assertOk();
		$this->changeYears($study, 3)->assertOk();

		$this->assertSame(23, (int) $row->fresh()->end_date);
	}

	public function test_a_branch_expense_to_the_study_end_is_extended_step_by_step(): void
	{
		$study = $this->signedInStudy('study_163');
		$row = $this->branchExpense($study, 35);

		$this->changeYears($study, 1)->assertOk();
		$this->changeYears($study, 2)->assertOk();
		$this->changeYears($study, 3)->assertOk();

		$this->assertSame(35, (int) $row->fresh()->end_date);
	}

	public function test_a_branch_expense_is_extended_in_a_study_that_starts_in_march(): void
	{
		$study = $this->signedInStudy('study_163');
		$this->start = '2027-03';
		$this->changeYears($study, 3)->assertOk();
		$row = $this->branchExpense($study, $study->fresh()->getStudyEndDateAsIndex());

		$this->changeYears($study, 2)->assertOk();
		$this->changeYears($study, 5)->assertOk();

		$this->assertSame(69, $study->fresh()->getStudyEndDateAsIndex());
		$this->assertSame(69, (int) $row->fresh()->end_date);
	}

	public function test_a_one_time_expense_after_the_new_end_is_kept_and_not_counted(): void
	{
		$study = $this->signedInStudy('study_163');
		$model = $this->getJson($this->url($study, 'expenses-fetch-old-data'))->assertOk()->json('model');
		$item = ['id' => 0, 'amount' => 12000, 'amortization_months' => 12, 'start_date' => ['year' => 2029, 'month' => 6]] + $model['fixed_monthly_repeating_amount']['sub_items'][0];
		unset($item['end_date']);
		$model['one_time_expense']['sub_items'] = [$item];
		$this->postJson($this->url($study, 'expenses'), $model + ['submit_button' => 'save'])->assertOk();
		$row = fn () => $this->nb()->table('expenses')->where('study_id', $study->id)->where('relation_name', 'one_time_expense')->first(['start_date', 'amount', 'payload', 'payment_amounts']);
		$before = $row();
		$amortized = fn () => json_decode($row()->payload, true)['monthly_one_time'];
		$this->assertEquals(1000, $amortized()[30]);

		$this->changeYears($study, 2)->assertOk();
		$this->assertSame([30, 12000], [(int) $row()->start_date, (int) $row()->amount]);
		$this->assertEquals(0, array_sum($amortized()));
		$this->assertEquals(0, array_sum(json_decode($row()->payment_amounts, true)));

		$this->changeYears($study, 3)->assertOk();
		$this->assertEquals($before, $row());
	}

	public function test_a_change_of_years_waits_for_the_other_save_before_it_reads(): void
	{
		$study = $this->signedInStudy('study_163');
		$first = null;
		$started = false;
		Event::listen(TransactionBeginning::class, function () use (&$started) {
			$started = true;
		});
		$this->nb()->listen(function ($query) use (&$first, &$started) {
			if ($started) {
				$first ??= $query->sql;
			}
		});

		$this->changeYears($study, 4)->assertOk();

		// what is read before the lock stays old for the whole transaction
		$this->assertStringContainsString('for update', (string) $first);
	}

	public function test_the_securitization_page_saves_rows_kept_for_the_longer_study(): void
	{
		$study = $this->signedInStudy('study_163');
		$this->changeYears($study, 1)->assertOk();
		$rows = fn () => $this->nb()->table('securitizations')->where('study_id', $study->id)->orderBy('id')->get(['id', 'revenue_stream_type', 'disbursement_date', 'securitization_date', 'discount_rate'])->map(fn ($row) => (array) $row)->all();
		$before = $rows();
		$month = fn (int $index) => sprintf('%d-%02d', 2027 + intdiv($index, 12), $index % 12 + 1);
		$sent = array_map(fn (array $row) => ['disbursement_date' => $month($row['disbursement_date']), 'securitization_date' => $month($row['securitization_date'])] + $row, $before);

		$this->postJson($this->url($study, 'securitization'), ['securitizations' => $sent])->assertOk();
		$this->assertSame($before, $rows());

		// a new or a changed month must be in the study: 2028 is not, although the study stores its months
		$sent[1]['securitization_date'] = '2028-03';
		$this->postJson($this->url($study, 'securitization'), ['securitizations' => $sent])->assertStatus(422)
			->assertJsonPath('message', 'Row 2: please choose dates between 01/2027 and 12/2027.');
		$this->assertSame($before, $rows());
	}

	public function test_the_tax_of_a_longer_study_is_the_same_when_it_is_calculated_again(): void
	{
		$study = $this->signedInStudy('study_163');
		$this->changeYears($study, 1)->assertOk();
		// the credit losses of the portfolio mortgage are calculated with the income statement, after the tax
		$model = $this->openPage($study, 'portfolio mortgage');
		$row = &$model['portfolioMortgageRevenueProjectionByCategories'][0];
		$row['portfolio_mortgage_duration'] = 4;
		$row['margin_rate'] = 3;
		$row['portfolio_mortgage_transactions_projections'] = [3 => 500000000] + array_fill_keys(range(0, 11), 0);
		$model['ecl_rates'] = array_fill_keys(range(0, 11), 5);
		$this->savePage($study, 'portfolio mortgage', $model)->assertOk();
		$this->changeYears($study, 5)->assertOk();
		$taxes = fn () => array_map(fn ($tax) => round((float) $tax, 2), json_decode($this->nb()->table('income_statement_reports')->where('study_id', $study->id)->value('corporate_taxes'), true));
		$before = $taxes();

		$this->artisan('non-banking:recalculate', ['--study' => [$study->id]])->assertSuccessful();

		$this->assertSame($before, $taxes());
	}

	public function test_a_change_of_years_that_fails_midway_leaves_the_study_as_it_was(): void
	{
		$study = $this->signedInStudy('study_163');
		$before = $this->nb()->table('studies')->where('id', $study->id)->first(['study_end_date', 'duration_in_years', 'study_dates']);
		Expense::saving(fn () => throw new RuntimeException('stopped midway'));

		$this->changeYears($study, 2)->assertStatus(500);

		Expense::flushEventListeners();
		$this->assertEquals($before, $this->nb()->table('studies')->where('id', $study->id)->first(['study_end_date', 'duration_in_years', 'study_dates']));
	}
}
