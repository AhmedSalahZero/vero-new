<?php

namespace Tests\Feature\NonBanking;

use App\Models\NonBankingService\RevenueContract;
use App\Models\NonBankingService\Study;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * * حفظ صفحة إيرادات بيمسح القروض القديمة وبعدها يحسب الجديدة. لو الحساب وقع في النص (هنا: وهو بيكتب
 * * العقود) كانت الدراسة بتفضل من غير قروض ، مع البنود الجديدة. دلوقتي إما كله يتحفظ أو مفيش حاجة تتغير.
 * * و spread ممسوح في بند جديد بيتحفظ صفر بدل خطأ 500. ومن غير tenor الحفظ بيترفض برسالة: كان بيطلع 500 ، أو بيتحفظ
 * * والقروض بتتمسح في السكوت.
 */
class RevenuePagesSaveAllOrNothingTest extends NonBankingTestCase
{
	use SavesRevenuePages;

	private const MONTHS = [8, 9, 10, 11];

	public static function pages(): array
	{
		return array_map(fn (string $page) => [$page], array_combine(array_keys(self::PAGES), array_keys(self::PAGES)));
	}

	public static function emptyNumbers(): array
	{
		$cases = [];
		foreach (array_keys(self::PAGES) as $page) {
			$cases["{$page} margin_rate"] = [$page, 'margin_rate'];
		}

		return $cases + ['leasing grace_period' => ['leasing', 'grace_period']];
	}

	private function withOneRow(Study $study, string $page, array $model, array $row = [], float $amount = 1000000): array
	{
		if ($page === 'leasing') {
			$categoryId = $this->nb()->table('leasing_categories')->where('company_id', $study->company_id)->value('id');
			$model['leasingRevenueStreamBreakdown']['sub_items'][0] = array_merge($model['leasingRevenueStreamBreakdown']['sub_items'][0], ['category_id' => $categoryId, 'margin_rate' => 3], $row);
			foreach (array_keys($model['loan_amounts']['sub_items']) as $id) {
				$model['loan_amounts']['sub_items'][$id] = array_fill_keys(self::MONTHS, $amount);
			}

			return $model;
		}
		if ($page === 'portfolio mortgage') {
			$model['portfolioMortgageRevenueProjectionByCategories'][0] = array_merge($model['portfolioMortgageRevenueProjectionByCategories'][0], [
				'margin_rate' => 3, 'portfolio_mortgage_transactions_projections' => array_fill_keys(self::MONTHS, $amount),
			], $row);

			return $model;
		}
		['rows' => $rows, 'projection' => $projection, 'column' => $column] = self::PAGES[$page];
		$model[$rows][0] = array_merge($model[$rows][0], $page === 'direct factoring' ? [] : ['tenor' => 12], ['margin_rate' => 3, 'percentage_payload' => array_fill_keys(self::MONTHS, 100)], $row);
		$model[$projection][$column] = array_fill_keys(self::MONTHS, $amount);

		return $model;
	}

	private function savedStudy(string $page): Study
	{
		$study = $this->signedInStudy();
		foreach ([1, 2] as $time) {   // leasing needs the row saved before its amounts
			$this->savePage($study, $page, $this->withOneRow($study, $page, $this->openPage($study, $page)), $page === 'leasing' && $time === 1 ? 'save-categories' : 'save')->assertOk();
		}

		return $study;
	}

	#[DataProvider('pages')]
	public function test_a_save_that_fails_midway_changes_nothing_and_can_be_sent_again(string $page): void
	{
		$study = $this->savedStudy($page);
		$before = $this->savedState($study, $page);
		$this->assertNotEmpty($before['contracts']);
		$model = $this->withOneRow($study, $page, $this->openPage($study, $page), ['margin_rate' => 4], 2000000);
		$fails = true;
		RevenueContract::creating(function () use (&$fails) {
			if ($fails) {
				throw new \RuntimeException('the calculation failed midway');
			}
		});

		$this->savePage($study, $page, $model)->assertStatus(500);
		$this->assertEquals($before, $this->savedState($study, $page));

		$fails = false;
		$this->savePage($study, $page, $model)->assertOk();
		$rows = $this->storedRows($study, $page);
		$this->assertCount(1, $rows);
		$this->assertEquals(4, $rows[0]->margin_rate);
		$amounts = $page === 'portfolio mortgage' ? $rows[0]->portfolio_mortgage_transactions_projections : $rows[0]->loan_amounts;
		$this->assertEquals(array_fill_keys(self::MONTHS, 2000000), json_decode($amounts, true));
	}

	#[DataProvider('emptyNumbers')]
	public function test_an_empty_number_of_a_new_row_is_saved_as_zero(string $page, string $field): void
	{
		$study = $this->signedInStudy();
		$model = $this->withOneRow($study, $page, $this->openPage($study, $page), [$field => null]);

		$this->savePage($study, $page, $model, $page === 'leasing' ? 'save-categories' : 'save')->assertOk();

		$this->assertEquals(0, $this->storedRows($study, $page)[0]->{$field});
	}

	public static function rowsWithoutTenor(): array
	{
		$cases = [];
		foreach (['leasing', 'ijara', 'reverse factoring'] as $page) {
			$cases["{$page} empty"] = [$page, null];
			$cases["{$page} zero"] = [$page, 0];
		}

		return $cases;
	}

	#[DataProvider('rowsWithoutTenor')]
	public function test_a_row_without_a_tenor_is_refused_and_the_loans_stay(string $page, ?int $tenor): void
	{
		$study = $this->savedStudy($page);
		$before = $this->savedState($study, $page);
		$model = $this->withOneRow($study, $page, $this->openPage($study, $page), ['tenor' => $tenor]);

		$this->savePage($study, $page, $model)->assertStatus(422)->assertJson(['message' => 'Please enter a tenor of at least 1 month for every row.']);

		$this->assertEquals($before, $this->savedState($study, $page));
	}

	public static function splits(): array
	{
		return [
			'rounded from the amounts' => [[25.000000085714287, 25.000000085714287, 50.000000171428574], null],
			'a third typed three times' => [[33.333, 33.333, 33.333], 'The percentages for Oct 2026 must add up to 100%. They add up to 99.999% now.'],
			'less than 100' => [[33.33, 33.33, 33.33], "The percentages for Oct 2026 must add up to 100%. They add up to 99.99% now."],
			'more than 100' => [[50, 30, 30], "The percentages for Oct 2026 must add up to 100%. They add up to 110% now."],
		];
	}

	#[DataProvider('splits')]
	public function test_the_percentages_must_add_up_to_100_as_shown(array $october, ?string $message): void
	{
		$study = $this->signedInStudy();
		$model = $this->openPage($study, 'ijara');
		$empty = $model['ijaraMortgageBreakdowns'][0];
		foreach ($october as $index => $percentage) {
			$model['ijaraMortgageBreakdowns'][$index] = array_merge($empty, ['tenor' => 12, 'percentage_payload' => [8 => $index ? 0 : 100, 9 => $percentage, 10 => $index ? 0 : 100, 11 => $index ? 0 : 100]]);
		}
		$model['ijaraMortgageRevenueProjectionByCategory']['ijara_mortgage_transactions_projections'] = array_fill_keys(self::MONTHS, 291666667);

		$response = $this->savePage($study, 'ijara', $model);

		$message ? $response->assertStatus(422)->assertJson(['message' => $message]) : $response->assertOk();
	}

	/** the month is no longer in the study, so the page does not show it and the message had no month */
	public function test_a_percentage_of_a_month_outside_the_study_does_not_stop_the_save(): void
	{
		$study = $this->signedInStudy();
		$model = $this->withOneRow($study, 'ijara', $this->openPage($study, 'ijara'));
		$model['ijaraMortgageBreakdowns'][0]['percentage_payload'][40] = 60;

		$this->savePage($study, 'ijara', $model)->assertOk();
	}

	public static function pagesWithPercentages(): array
	{
		return ['ijara' => ['ijara'], 'reverse factoring' => ['reverse factoring'], 'direct factoring' => ['direct factoring']];
	}

	/** every page opens with one default row, and a company that does not sell this type leaves it as it is */
	#[DataProvider('pagesWithPercentages')]
	public function test_a_page_left_as_it_opened_goes_to_the_next_page_and_stores_no_row(string $page): void
	{
		$study = $this->signedInStudy();

		$url = $this->savePage($study, $page, $this->openPage($study, $page), 'save-and-go-to-next-value')->assertOk()->json('redirectTo');

		$this->assertNotSame($this->pageUrl($study, $page), $url);
		$this->assertCount(0, $this->storedRows($study, $page));
		$this->assertCount(1, $this->openPage($study, $page)[self::PAGES[$page]['rows']]);
	}

	private function defaultRow(Study $study, string $page): array
	{
		$url = preg_replace('#/revenue-streams-breakdown/[^/]+$#', '/'.self::PAGES[$page]['fetch'], $this->pageUrl($study, $page));

		return $this->getJson($url)->json('empty_rows.'.self::PAGES[$page]['rows']);
	}

	/** the month is no longer in the study, so the page shows zeros only */
	#[DataProvider('pagesWithPercentages')]
	public function test_an_amount_of_a_month_outside_the_study_does_not_stop_an_untouched_page(string $page): void
	{
		$study = $this->signedInStudy();
		$model = $this->openPage($study, $page);
		$model[self::PAGES[$page]['projection']][self::PAGES[$page]['column']][40] = 500;

		$this->savePage($study, $page, $model)->assertOk();

		$this->assertCount(0, $this->storedRows($study, $page));
	}

	/** the admin fees were calculated on these amounts although no loan was left */
	#[DataProvider('pagesWithPercentages')]
	public function test_amounts_are_refused_when_every_row_was_deleted(string $page): void
	{
		$study = $this->savedStudy($page);
		$before = $this->savedState($study, $page);
		$model = $this->openPage($study, $page);
		$model[self::PAGES[$page]['rows']] = [];

		$this->savePage($study, $page, $model)->assertStatus(422)->assertJson(['message' => 'The percentages for Sep 2026 must add up to 100%. They add up to 0% now.']);

		$this->assertEquals($before, $this->savedState($study, $page));
	}

	private function adminFees(Study $study): array
	{
		return array_map(fn (string $table) => array_sum((array) json_decode($this->nb()->table($table)->where('study_id', $study->id)->value('total_admin_fees'), true)), ['income' => 'income_statement_reports', 'cash' => 'cashflow_statement_reports']);
	}

	private function saveWithFees(Study $study, string $page): void
	{
		$model = $this->withOneRow($study, $page, $this->openPage($study, $page));
		$model['admin_fees_rates'] = array_fill_keys(self::MONTHS, 2);
		$this->savePage($study, $page, $model)->assertOk();
		$this->assertGreaterThan(0, $this->adminFees($study)['income']);
		$this->assertGreaterThan(0, $this->adminFees($study)['cash']);
	}

	#[DataProvider('pages')]
	public function test_deleting_every_row_clears_the_admin_fees_and_the_bank_loan(string $page): void
	{
		$study = $this->savedStudy($page);
		$this->saveWithFees($study, $page);
		$withdrawal = fn () => array_sum((array) json_decode((string) $this->nb()->table('cashflow_statement_reports')->where('study_id', $study->id)->value(self::PAGES[$page]['type'].'_loan_withdrawal_amount'), true));

		$model = $this->openPage($study, $page);
		if ($page === 'leasing') {
			$model['leasingRevenueStreamBreakdown']['sub_items'] = [];
			$model['loan_amounts']['sub_items'] = [];
		} elseif ($page === 'portfolio mortgage') {
			$model['portfolioMortgageRevenueProjectionByCategories'] = [];
		} else {
			$model[self::PAGES[$page]['rows']] = [];
			$model[self::PAGES[$page]['projection']][self::PAGES[$page]['column']] = array_fill_keys(self::MONTHS, 0);
		}
		// the page calculates the bank loan from the amounts
		$model['new_loans_funding_values'] = array_fill_keys(self::MONTHS, 0);
		$this->savePage($study, $page, $model)->assertOk();

		$this->assertCount(0, $this->storedRows($study, $page));
		$this->assertEquals(['income' => 0, 'cash' => 0], $this->adminFees($study));
		$this->assertEquals(0, $withdrawal());
	}

	public static function portfolioRows(): array
	{
		return [
			'one row' => [[[8 => 1000000]], [8 => 20000, 9 => 0, 10 => 0, 11 => 0]],
			'two rows in the same month' => [[[8 => 1000000], [8 => 2000000]], [8 => 60000, 9 => 0, 10 => 0, 11 => 0]],
			'two rows in different months' => [[[8 => 1000000], [10 => 2000000]], [8 => 20000, 9 => 0, 10 => 40000, 11 => 0]],
			'the same rows the other way round' => [[[10 => 2000000], [8 => 1000000]], [8 => 20000, 9 => 0, 10 => 40000, 11 => 0]],
			'the last row without amounts' => [[[8 => 1000000], []], [8 => 20000, 9 => 0, 10 => 0, 11 => 0]],
		];
	}

	/** only the months of the last row had fees */
	#[DataProvider('portfolioRows')]
	public function test_every_portfolio_row_has_its_admin_fees(array $rows, array $expectedFees): void
	{
		$study = $this->signedInStudy();
		$key = 'portfolioMortgageRevenueProjectionByCategories';
		$model = $this->openPage($study, 'portfolio mortgage');
		$model[$key] = array_map(fn (array $amounts, int $index) => array_merge($model[$key][0], [
			'portfolio_mortgage_duration' => 5 + $index, 'margin_rate' => 3,
			'portfolio_mortgage_transactions_projections' => $amounts + array_fill_keys(self::MONTHS, 0),
		]), $rows, array_keys($rows));
		$model['admin_fees_rates'] = array_fill_keys(self::MONTHS, 2);

		$this->savePage($study, 'portfolio mortgage', $model)->assertOk();

		foreach (['income_statement_reports', 'cashflow_statement_reports'] as $table) {
			$fees = json_decode($this->nb()->table($table)->where('study_id', $study->id)->value('total_admin_fees'), true);
			$this->assertEquals($expectedFees, array_intersect_key($fees, $expectedFees), $table);
		}
	}

	public function test_recalculating_a_study_without_portfolio_adds_no_portfolio_rates(): void
	{
		$study = $this->signedInStudy();
		$state = fn () => [$this->nb()->table('ecl_and_new_portfolio_funding_rates')->where('study_id', $study->id)->where('revenue_stream_type', Study::PORTFOLIO_MORTGAGE)->count(),
			$this->nb()->table('cashflow_statement_reports')->where('study_id', $study->id)->value('portfolio-mortgage_loan_withdrawal_amount')];
		$before = $state();
		$this->assertSame(0, $before[0]);

		Study::find($study->id)->recalculatePortfolioMortgage(new \Illuminate\Http\Request);

		$this->assertSame($before, $state());
	}

	/** a study saved this way before the fix is corrected by its next calculation */
	#[DataProvider('pagesWithPercentages')]
	public function test_amounts_stored_without_rows_have_no_admin_fees(string $page): void
	{
		$study = $this->savedStudy($page);
		$this->saveWithFees($study, $page);
		$this->nb()->table(self::PAGES[$page]['table'])->where('study_id', $study->id)->delete();

		Study::find($study->id)->storeAdminFeesAndFundingStructureFor(new \Illuminate\Http\Request, self::PAGES[$page]['type']);

		$this->assertEquals(['income' => 0, 'cash' => 0], $this->adminFees($study));
	}

	#[DataProvider('pagesWithPercentages')]
	public function test_amounts_without_a_filled_row_are_still_refused(string $page): void
	{
		$study = $this->savedStudy($page);
		$before = $this->savedState($study, $page);
		$model = $this->openPage($study, $page);
		$model[self::PAGES[$page]['rows']] = [$this->defaultRow($study, $page)];

		$this->savePage($study, $page, $model)->assertStatus(422);

		$this->assertEquals($before, $this->savedState($study, $page));
	}

	#[DataProvider('pagesWithPercentages')]
	public function test_a_row_the_user_started_is_still_refused_without_amounts(string $page): void
	{
		$study = $this->signedInStudy();
		$model = $this->openPage($study, $page);
		$model[self::PAGES[$page]['rows']][0]['margin_rate'] = 3;

		$this->savePage($study, $page, $model)->assertStatus(422);
	}

	/** with Back the browser showed the amounts from its cache, and a save wrote them over the new ones */
	public function test_the_browser_does_not_keep_the_old_amounts_for_the_back_button(): void
	{
		$study = $this->signedInStudy();
		$base = preg_replace('#/revenue-streams-breakdown/[^/]+$#', '/', $this->pageUrl($study, 'leasing'));
		foreach (['leasing-fetch', 'ijara-mortgage-fetch', 'reverse-factoring-fetch', 'direct-factoring-fetch', 'portfolio-mortgage-fetch', 'expenses-fetch', 'fixed-assets', 'manpower-expenses-fetch', 'general-and-reserve-assumption'] as $page) {
			$response = $this->getJson("{$base}{$page}-old-data")->assertOk();
			$this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'), $page);
		}
	}

	/** the property pages have no test database, so their routes are checked instead of their answers */
	public function test_no_page_of_the_property_system_is_kept_by_the_browser(): void
	{
		$pages = collect(Route::getRoutes()->getRoutes())->filter(fn ($route) => str_contains($route->uri(), 'property-managements') && str_contains($route->uri(), 'old-data') && !str_contains($route->uri(), 'dashboard'));

		$this->assertCount(11, $pages);
		// the properties list has no fetch: its data is inside the page
		$pages->push(Route::getRoutes()->getByName('property.management.view.properties'));
		foreach ($pages as $route) {
			$this->assertContains('cache.headers:no_store', $route->gatherMiddleware(), $route->uri());
		}
	}
}
