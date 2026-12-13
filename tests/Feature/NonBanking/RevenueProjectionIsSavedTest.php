<?php

namespace Tests\Feature\NonBanking;

use App\Models\NonBankingService\Study;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * * شكوى العميل على دراستين 183 و 184 (ديسمبر 2026): جدول المبالغ (الـ projection) في Ijara و Reverse Factoring مكانش
 * * بيتحفظ ، فالصفحة كانت بترجع أصفار أو خطة قديمة ، وتاني حفظ كان بيكتبها فوق الصح. والـ Admin Fees بتتحسب منه.
 * * مثال: 291,666,667 في الشهر بنسبة 1.75% = 5,104,166.67 ، وكانت بتتحسب من 326,666,667 بتاعة الخطة القديمة.
 * *
 * * الدراسة: 140 ، شهور التشغيل من سبتمبر 2026 (8) لحد ديسمبر 2026 (11).
 */
class RevenueProjectionIsSavedTest extends NonBankingTestCase
{
	use SavesRevenuePages;

	private const MONTHS = [8, 9, 10, 11];

	public static function pages(): array
	{
		return ['ijara' => ['ijara'], 'reverse factoring' => ['reverse factoring']];
	}

	private function filled(array $model, string $page, float $amount, array $percentages = [100]): array
	{
		['rows' => $rows, 'projection' => $projection, 'column' => $column] = self::PAGES[$page];
		$empty = $model[$rows][0];
		foreach ($percentages as $index => $percentage) {
			$model[$rows][$index] = array_merge($model[$rows][$index] ?? $empty, ['tenor' => 12, 'margin_rate' => 3, 'percentage_payload' => array_fill_keys(self::MONTHS, $percentage)]);
		}
		$model[$projection][$column] = array_fill_keys(self::MONTHS, $amount);
		$model['admin_fees_rates'] = array_fill_keys(self::MONTHS, 1.75);

		return $model;
	}

	private function projectionOf(array $model, string $page): array
	{
		return $model[self::PAGES[$page]['projection']][self::PAGES[$page]['column']];
	}

	#[DataProvider('pages')]
	public function test_the_amounts_come_back_as_typed_and_a_second_save_keeps_them(string $page): void
	{
		$study = $this->signedInStudy();
		$this->savePage($study, $page, $this->filled($this->openPage($study, $page), $page, 291666667))->assertOk();

		$again = $this->openPage($study, $page);
		$this->assertEquals(array_fill_keys(self::MONTHS, 291666667), $this->projectionOf($again, $page));
		$this->savePage($study, $page, $again)->assertOk();

		$rows = $this->storedRows($study, $page);
		$this->assertCount(1, $rows);
		$this->assertEquals(array_fill_keys(self::MONTHS, 291666667), json_decode($rows[0]->loan_amounts, true));
	}

	#[DataProvider('pages')]
	public function test_a_changed_amount_replaces_the_old_plan_and_the_admin_fees_follow_it(string $page): void
	{
		$study = $this->signedInStudy();
		$feesBefore = json_decode((string) $this->nb()->table('income_statement_reports')->where('study_id', $study->id)->value('total_admin_fees'), true) ?: [];
		$this->savePage($study, $page, $this->filled($this->openPage($study, $page), $page, 326666667))->assertOk();
		$this->savePage($study, $page, $this->filled($this->openPage($study, $page), $page, 291666667))->assertOk();

		$this->assertEquals(array_fill_keys(self::MONTHS, 291666667), $this->projectionOf($this->openPage($study, $page), $page));
		$fees = json_decode($this->nb()->table('ecl_and_new_portfolio_funding_rates')->where('study_id', $study->id)->where('revenue_stream_type', self::PAGES[$page]['type'])->value('monthly_admin_fees_amounts'), true);
		foreach (self::MONTHS as $month) {
			$this->assertEqualsWithDelta(5104166.67, $fees[$month], 0.01);
		}
		foreach (['income_statement_reports', 'cashflow_statement_reports'] as $report) {
			$total = json_decode($this->nb()->table($report)->where('study_id', $study->id)->value('total_admin_fees'), true);
			$this->assertEqualsWithDelta(5104166.67 + ($feesBefore[8] ?? 0), $total[8], 0.01, $report);
		}
	}

	#[DataProvider('pages')]
	public function test_the_amounts_are_split_between_the_rows(string $page): void
	{
		$study = $this->signedInStudy();
		$this->savePage($study, $page, $this->filled($this->openPage($study, $page), $page, 1000000, [30, 30, 40]))->assertOk();

		$this->assertEquals([300000, 300000, 400000], $this->storedRows($study, $page)->map(fn ($row) => json_decode($row->loan_amounts, true)[8])->all());
		$this->assertEquals(array_fill_keys(self::MONTHS, 1000000), $this->projectionOf($this->openPage($study, $page), $page));
	}

	#[DataProvider('pages')]
	public function test_an_empty_amount_is_saved_as_zero_and_a_request_without_the_table_keeps_it(string $page): void
	{
		$study = $this->signedInStudy();
		$model = $this->filled($this->openPage($study, $page), $page, 1000000);
		$model[self::PAGES[$page]['projection']][self::PAGES[$page]['column']][11] = null;
		$this->savePage($study, $page, $model)->assertOk();
		$expected = [8 => 1000000, 9 => 1000000, 10 => 1000000, 11 => 0];
		$this->assertSame($expected, $this->projectionOf($this->openPage($study, $page), $page));

		unset($model[self::PAGES[$page]['projection']]);
		$this->savePage($study, $page, $model)->assertOk();
		$this->assertSame($expected, $this->projectionOf($this->openPage($study, $page), $page));
	}

	#[DataProvider('pages')]
	public function test_save_stays_on_the_page_and_save_and_next_leaves_it(string $page): void
	{
		$study = $this->signedInStudy();
		$model = $this->filled($this->openPage($study, $page), $page, 1000000);

		$this->savePage($study, $page, $model, 'save')->assertOk()->assertJson(['redirectTo' => $this->pageUrl($study, $page)]);
		$next = $this->savePage($study, $page, $model, 'save-and-go-to-next-value')->assertOk()->json('redirectTo');
		$this->assertNotSame($this->pageUrl($study, $page), $next);
	}

	#[DataProvider('pages')]
	public function test_a_copied_study_shows_the_amounts_of_the_study_it_was_copied_from(string $page): void
	{
		$study = $this->signedInStudy();
		$this->savePage($study, $page, $this->filled($this->openPage($study, $page), $page, 291666667))->assertOk();
		$this->post(route('non.banking.copy.study', ['company' => $study->company_id, 'study' => $study->id]), ['name' => 'Copy'])->assertRedirect();
		$copy = Study::where('company_id', $study->company_id)->where('name', 'Copy')->firstOrFail();

		$this->savePage($copy, $page, $this->filled($this->openPage($copy, $page), $page, 208333333))->assertOk();

		$this->assertEquals(array_fill_keys(self::MONTHS, 208333333), $this->projectionOf($this->openPage($copy, $page), $page));
		$this->assertEquals(array_fill_keys(self::MONTHS, 291666667), $this->projectionOf($this->openPage($study, $page), $page));
	}
}
