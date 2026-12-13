<?php

namespace Tests\Feature\NonBanking;

use App\Models\NonBankingService\Study;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * * صفحة Leasing فيها زرارين حفظ: اللي فوق (save-categories) للبنود ، واللي تحت للمبالغ.
 * * - 13 ديسمبر 2026 ، دراسة 183: البند 212 اتسجل ، وبعدها بـ 3 ثواني الزرار اللي تحت اتداس من نفس الصفحة القديمة
 * *   (مفيهاش البند) ، فوقع بـ 500: Undefined array key 212.
 * * - بند جديد أو متعدل كان بيضيع لو اتحفظ من تحت ، والصفحة بتقول "Your data has been saved".
 * * - والزرار اللي فوق كان بيغيّر الـ spread من غير ما يعيد حساب القروض ، وبيرمي المبالغ المكتوبة تحت.
 * *
 * * الدراسة: 140 ، شهور التشغيل من سبتمبر 2026 (8) لحد ديسمبر 2026 (11).
 */
class LeasingPageSaveTest extends NonBankingTestCase
{
	use SavesRevenuePages;

	private const MONTHS = [8, 9, 10, 11];
	private const STALE = 'The leasing data changed after you opened this page, so nothing was saved. Please refresh the page and enter your changes again.';

	public static function buttons(): array
	{
		return ['the top Save' => ['save-categories'], 'the bottom Save' => ['save'], 'Save & Go To Next' => ['save-and-go-to-next-value']];
	}

	private function categoryId(Study $study): int
	{
		return (int) $this->nb()->table('leasing_categories')->where('company_id', $study->company_id)->value('id');
	}

	private function row(Study $study, array $model, array $overrides = []): array
	{
		return array_merge($model['leasingRevenueStreamBreakdown']['empty_row'], ['category_id' => $this->categoryId($study), 'margin_rate' => 2.75], $overrides);
	}

	private function save(Study $study, array $model, string $button = 'save')
	{
		return $this->savePage($study, 'leasing', $model, $button);
	}

	/** a study with one leasing row of a million a month, saved as the client does: the top Save, then the bottom one */
	private function studyWithOneRow(): Study
	{
		$study = $this->signedInStudy();
		$model = $this->openPage($study, 'leasing');
		$model['leasingRevenueStreamBreakdown']['sub_items'] = [$this->row($study, $model)];
		$this->save($study, $model, 'save-categories')->assertOk();
		$model = $this->openPage($study, 'leasing');
		$id = $this->storedRows($study, 'leasing')[0]->id;
		$model['loan_amounts']['sub_items'][$id] = array_fill_keys(self::MONTHS, 1000000);
		$this->save($study, $model)->assertOk();

		return $study;
	}

	private function loans(Study $study): array
	{
		return $this->savedState($study, 'leasing')['loans'];
	}

	public function test_the_usual_way_saves_the_row_its_amounts_and_its_loans(): void
	{
		$study = $this->studyWithOneRow();

		$rows = $this->storedRows($study, 'leasing');
		$this->assertCount(1, $rows);
		$this->assertEquals(array_fill_keys(self::MONTHS, 1000000), json_decode($rows[0]->loan_amounts, true));
		$this->assertCount(8, $this->loans($study), 'a client loan and a bank loan for each of the 4 months');
	}

	#[DataProvider('buttons')]
	public function test_a_page_opened_before_the_first_rows_were_saved_is_refused(string $button): void
	{
		$study = $this->signedInStudy();
		$old = $this->openPage($study, 'leasing');
		$old['leasingRevenueStreamBreakdown']['sub_items'] = [$this->row($study, $old)];
		$this->save($study, $old, 'save-categories')->assertOk();
		$before = $this->savedState($study, 'leasing');

		$this->save($study, $old, $button)->assertStatus(422)->assertJson(['message' => self::STALE]);

		$this->assertEquals($before, $this->savedState($study, 'leasing'));
	}

	#[DataProvider('buttons')]
	public function test_a_page_opened_before_another_tab_changed_a_row_is_refused(string $button): void
	{
		$study = $this->studyWithOneRow();
		$old = $this->openPage($study, 'leasing');
		$other = $old;
		$other['leasingRevenueStreamBreakdown']['sub_items'][0]['margin_rate'] = 3;
		$this->save($study, $other)->assertOk();
		$before = $this->savedState($study, 'leasing');

		$this->save($study, $old, $button)->assertStatus(422)->assertJson(['message' => self::STALE]);

		$this->assertEquals($before, $this->savedState($study, 'leasing'));
	}

	#[DataProvider('buttons')]
	public function test_a_page_opened_before_another_tab_deleted_a_row_is_refused(string $button): void
	{
		$study = $this->studyWithOneRow();
		$old = $this->openPage($study, 'leasing');
		$other = $old;
		$other['leasingRevenueStreamBreakdown']['sub_items'] = [];
		$this->save($study, $other)->assertOk();

		$this->save($study, $old, $button)->assertStatus(422);

		$this->assertCount(0, $this->storedRows($study, 'leasing'));
	}

	public function test_a_request_without_the_version_is_refused(): void
	{
		$study = $this->studyWithOneRow();
		$model = $this->openPage($study, 'leasing');
		unset($model['rows_version']);

		$this->save($study, $model)->assertStatus(422)->assertJson(['message' => self::STALE]);
	}

	public function test_a_page_stays_valid_when_the_study_is_recalculated_meanwhile(): void
	{
		$study = $this->studyWithOneRow();
		$model = $this->openPage($study, 'leasing');
		Study::find($study->id)->storeFixedLoans(new \Illuminate\Http\Request(), Study::LEASING, 'leasingRevenueStreamBreakdown');

		$this->save($study, $model)->assertOk();
	}

	#[DataProvider('buttons')]
	public function test_every_button_saves_a_new_row_and_stays_on_the_page_for_its_amounts(string $button): void
	{
		$study = $this->studyWithOneRow();
		$id = $this->storedRows($study, 'leasing')[0]->id;
		$model = $this->openPage($study, 'leasing');
		$model['leasingRevenueStreamBreakdown']['sub_items'][] = $this->row($study, $model, ['tenor' => 24]);
		$model['loan_amounts']['sub_items'][$id][11] = 2000000;

		$this->save($study, $model, $button)->assertOk()->assertJson(['redirectTo' => $this->pageUrl($study, 'leasing')]);

		$rows = $this->storedRows($study, 'leasing');
		$this->assertSame([12, 24], $rows->pluck('tenor')->map(fn ($t) => (int) $t)->all());
		$this->assertSame($id, $rows[0]->id);
		$this->assertEquals([8 => 1000000, 9 => 1000000, 10 => 1000000, 11 => 2000000], json_decode($rows[0]->loan_amounts, true), 'the amount typed in the other table');
		$this->assertEquals(array_fill_keys(self::MONTHS, 0), json_decode($rows[1]->loan_amounts, true));
	}

	public function test_the_bottom_save_of_the_first_row_saves_it(): void
	{
		$study = $this->signedInStudy();
		$model = $this->openPage($study, 'leasing');
		$model['leasingRevenueStreamBreakdown']['sub_items'] = [$this->row($study, $model)];

		$this->save($study, $model)->assertOk();

		$this->assertCount(1, $this->storedRows($study, 'leasing'));
	}

	#[DataProvider('buttons')]
	public function test_every_button_saves_a_changed_row_and_recalculates_its_loans(string $button): void
	{
		$study = $this->studyWithOneRow();
		$before = $this->loans($study);
		$model = $this->openPage($study, 'leasing');
		$model['leasingRevenueStreamBreakdown']['sub_items'][0]['margin_rate'] = 9;

		$this->save($study, $model, $button)->assertOk();

		$rows = $this->storedRows($study, 'leasing');
		$this->assertEquals(9, $rows[0]->margin_rate);
		$this->assertEquals(array_fill_keys(self::MONTHS, 1000000), json_decode($rows[0]->loan_amounts, true));
		$after = $this->loans($study);
		$this->assertCount(count($before), $after);
		$this->assertGreaterThan(array_sum(json_decode($before[0]->interestAmount, true)), array_sum(json_decode($after[0]->interestAmount, true)), 'a higher spread, more interest');
	}

	#[DataProvider('buttons')]
	public function test_every_button_deletes_the_last_row_with_its_loans(string $button): void
	{
		$study = $this->studyWithOneRow();
		$model = $this->openPage($study, 'leasing');
		$model['leasingRevenueStreamBreakdown']['sub_items'] = [];

		$this->save($study, $model, $button)->assertOk();

		$state = $this->savedState($study, 'leasing');
		$this->assertSame([[], [], []], [$state['rows'], $state['loans'], $state['contracts']]);
	}

	#[DataProvider('buttons')]
	public function test_a_row_without_a_category_is_refused(string $button): void
	{
		$study = $this->studyWithOneRow();
		$before = $this->savedState($study, 'leasing');
		$model = $this->openPage($study, 'leasing');
		$model['leasingRevenueStreamBreakdown']['sub_items'][] = $this->row($study, $model, ['category_id' => '', 'tenor' => 24]);

		$this->save($study, $model, $button)->assertStatus(422)->assertJson(['message' => 'Please Choose Leasing Category']);

		$this->assertEquals($before, $this->savedState($study, 'leasing'));
	}

	public function test_the_empty_row_of_a_study_without_leasing_rows_does_not_stop_the_next_page(): void
	{
		$study = $this->signedInStudy();
		$next = $this->save($study, $this->openPage($study, 'leasing'), 'save-and-go-to-next-value')->assertOk()->json('redirectTo');

		$this->assertNotSame($this->pageUrl($study, 'leasing'), $next);
		$this->assertCount(0, $this->storedRows($study, 'leasing'));
	}

	public function test_the_first_rows_can_be_saved_before_the_general_assumptions(): void
	{
		$study = $this->signedInStudy();
		$this->nb()->table('general_and_reserve_assumptions')->where('study_id', $study->id)->delete();
		$model = $this->openPage($study, 'leasing');
		$model['leasingRevenueStreamBreakdown']['sub_items'] = [$this->row($study, $model)];

		$this->save($study, $model, 'save-categories')->assertOk();

		$this->assertCount(1, $this->storedRows($study, 'leasing'));
	}

	public function test_the_rows_can_be_changed_again_before_the_general_assumptions(): void
	{
		$study = $this->signedInStudy();
		$this->nb()->table('general_and_reserve_assumptions')->where('study_id', $study->id)->delete();
		$model = $this->openPage($study, 'leasing');
		$model['leasingRevenueStreamBreakdown']['sub_items'] = [$this->row($study, $model)];
		$this->save($study, $model, 'save-categories')->assertOk();
		$model = $this->openPage($study, 'leasing');
		$model['leasingRevenueStreamBreakdown']['sub_items'][0]['margin_rate'] = 5;

		$this->save($study, $model, 'save-categories')->assertOk();

		$this->assertEquals(5, $this->storedRows($study, 'leasing')[0]->margin_rate);
	}

	public function test_the_amounts_are_refused_until_the_general_assumptions_are_filled(): void
	{
		$study = $this->signedInStudy();
		$this->nb()->table('general_and_reserve_assumptions')->where('study_id', $study->id)->delete();
		$model = $this->openPage($study, 'leasing');
		$model['leasingRevenueStreamBreakdown']['sub_items'] = [$this->row($study, $model)];
		$this->save($study, $model, 'save-categories')->assertOk();

		$this->save($study, $this->openPage($study, 'leasing'))->assertStatus(422)->assertJson(['message' => 'Please fill in the General Assumptions first.']);
	}

	public function test_a_study_that_starts_with_its_first_month_keeps_the_month_order(): void
	{
		$study = $this->signedInStudy('study_163');
		$model = $this->openPage($study, 'leasing');
		$model['leasingRevenueStreamBreakdown']['sub_items'] = [$this->row($study, $model)];
		$this->save($study, $model, 'save-categories')->assertOk();
		$model = $this->openPage($study, 'leasing');
		$id = $this->storedRows($study, 'leasing')[0]->id;
		$this->assertCount(36, $model['loan_amounts']['sub_items'][$id]);
		$amounts = array_map(fn (int $month) => 1000000 + $month, range(0, 35));
		$model['loan_amounts']['sub_items'][$id] = $amounts;

		$this->save($study, $model)->assertOk();

		$this->assertSame($amounts, $this->openPage($study, 'leasing')['loan_amounts']['sub_items'][$id]);
	}
}
