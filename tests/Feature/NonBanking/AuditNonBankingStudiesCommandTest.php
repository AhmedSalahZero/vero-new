<?php

namespace Tests\Feature\NonBanking;

use Illuminate\Support\Facades\DB;

/**
 * * أمر non-banking:audit: بيفحص الدراسات من غير ما يحفظ حاجة (transaction بيترجع) ، ويطلّع كل فرق بين الصفحات والأرقام
 * * المتخزنة أو في الميزانية.
 * * مثال حقيقي: fixture دراسة 163 متخزن بالكود القديم (NPV التوريق كله على شهر 35): بالأرقام المتخزنة (mode stored) الـ
 * * Net Cash ناقص من شهر 11 والميزانية مش متزنة ، وبعد ما قائمة الدخل تتفتح (mode pages) الفرق ده بيختفي.
 */
class AuditNonBankingStudiesCommandTest extends NonBankingTestCase
{
	private string $report;

	protected function setUp(): void
	{
		parent::setUp();
		$this->report = (string) tempnam(sys_get_temp_dir(), 'nb-audit-');
	}

	protected function tearDown(): void
	{
		@unlink($this->report);
		parent::tearDown();
	}

	private function nb()
	{
		return DB::connection(NON_BANKING_SERVICE_CONNECTION_NAME);
	}

	/** @return list<array> the findings of one study and mode in the JSON report */
	private function findings(int $studyId, string $mode): array
	{
		$report = json_decode((string) file_get_contents($this->report), true, 512, JSON_THROW_ON_ERROR);
		foreach ($report['studies'] as $study) {
			if ($study['study'] === $studyId && $study['mode'] === $mode) {
				return $study['findings'];
			}
		}
		$this->fail("no result for study {$studyId} in mode {$mode}");
	}

	private function of(array $findings, string $check, ?string $line = null): array
	{
		return array_values(array_filter($findings, fn (array $f) => $f['check'] === $check && ($line === null || $f['line'] === $line)));
	}

	/** every row of the study the statements write, to compare before and after */
	private function snapshot(int $studyId): array
	{
		$rows = [];
		foreach (['cashflow_statement_reports', 'income_statement_reports', 'income_statements', 'loan_schedule_payments', 'securitization_loan_schedules', 'ecl_and_new_portfolio_funding_rates'] as $table) {
			$rows[$table] = $this->nb()->table($table)->where('study_id', $studyId)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
		}

		return $rows;
	}

	public function test_the_securitization_error_shows_in_the_stored_statements_and_not_once_the_income_statement_is_opened(): void
	{
		$study = $this->loadStudyFixture('study_163');

		$this->artisan('non-banking:audit', ['--study' => [$study->id], '--mode' => ['stored', 'pages'], '--json' => $this->report])->assertFailed();

		// as stored: the NPV of December 2027 (513,198,001.78) is not in the Net Cash, so the balance sheet is out from then
		$stored = $this->findings($study->id, 'stored');
		$this->assertSame(11, $this->of($stored, 'net_cash')[0]['month']);
		$this->assertSame(11, $this->of($stored, 'balance_sheet')[0]['month']);
		$npv = $this->of($stored, 'cash_line', 'Securitization net present value');
		$this->assertSame(11, $npv[0]['month']);
		$this->assertEqualsWithDelta(513198001.78, $npv[0]['page'], 0.01);
		$this->assertEqualsWithDelta(0, $npv[0]['stored'], 0.01);

		// once the income statement is opened the statements are calculated again: the securitization adds up
		$pages = $this->findings($study->id, 'pages');
		$this->assertSame([], $this->of($pages, 'balance_sheet'));
		$this->assertSame([], $this->of($pages, 'net_cash'));
		foreach (['Securitization net present value', 'Securitization bank loan settlements', 'Securitization expenses'] as $line) {
			$this->assertSame([], $this->of($pages, 'cash_line', $line), $line);
		}
		$this->assertSame([], $this->of($pages, 'income_line', 'Securitization gain / (loss)'));
	}

	public function test_the_audit_saves_nothing(): void
	{
		$study = $this->loadStudyFixture('study_163');
		$before = $this->snapshot($study->id);

		$this->artisan('non-banking:audit', ['--study' => [$study->id], '--mode' => ['pages', 'recalculate'], '--json' => $this->report]);

		$this->assertSame($before, $this->snapshot($study->id));
	}

	public function test_a_study_with_no_general_assumptions_is_skipped(): void
	{
		$study = $this->loadStudyFixture('study_140');
		$this->nb()->table('general_and_reserve_assumptions')->where('study_id', $study->id)->delete();

		$this->artisan('non-banking:audit', ['--study' => [$study->id], '--json' => $this->report])
			->expectsOutputToContain('skipped: no general assumptions yet')
			->assertSuccessful();
	}
}
