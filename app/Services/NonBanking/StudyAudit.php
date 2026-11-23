<?php

namespace App\Services\NonBanking;

use App\Http\Controllers\NonBankingServices\IncomeStatementController;
use App\Models\Company;
use App\Models\NonBankingService\Study;
use App\Providers\NonBankingServiceProvider;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * * فحص دراسة واحدة (أمر non-banking:audit): بيفتح الصفحات زي اليوزر ، ويقارن كل سطر بالأرقام المتخزنة اللي الحسابات
 * * ماشية بيها (StatementChecks) ، وبعدين بيرجّع كل حاجة: كل ده جوه transaction على الـ connection-ين وبيترجع ، فمفيش
 * * حاجة بتتحفظ حتى لو الصفحات بتكتب وهي بتتفتح.
 * *
 * * الـ modes:
 * *   stored:      Cash In/Out و ODA والميزانية بالأرقام المتخزنة زي ما هي = اللي العميل شايفه دلوقتي (قائمة الدخل مبتتفتحش ،
 * *                لأنها بتعيد الحساب أول ما تتفتح ، ففحوصاتها مش في الـ mode ده)
 * *   pages:       قائمة الدخل الأول (بتعيد حساب التدفقات والضريبة) وبعدين الباقي = اللي العميل هيشوفه بعد ما يفتح الصفحات
 * *   recalculate: كل الصفحات تتحفظ الأول (StudyRecalculation) وبعدين زي pages
 */
final class StudyAudit
{
	public const MODES = ['stored', 'pages', 'recalculate'];

	/** @return array{status: string, note: ?string, findings: list<array>} status: OK, FAIL or skipped */
	public static function run(Study $study, Company $company, string $mode): array
	{
		if (! in_array($mode, self::MODES, true)) {
			throw new InvalidArgumentException("Unknown audit mode {$mode} (".implode(', ', self::MODES).').');
		}
		if (! $study->generalAndReserveAssumption) {
			return ['status' => 'skipped', 'note' => 'no general assumptions yet', 'findings' => []];
		}
		if (! $study->cashflowStatementReport || ! $study->incomeStatementReport) {
			return ['status' => 'skipped', 'note' => 'its statements were never calculated', 'findings' => []];
		}

		$connections = [DB::connection(NON_BANKING_SERVICE_CONNECTION_NAME), DB::connection()];
		foreach ($connections as $connection) {
			$connection->beginTransaction();
		}
		try {
			$findings = self::audit((int) $study->id, $company, $mode);
		} finally {
			foreach ($connections as $connection) {
				$connection->rollBack();
			}
		}
		$errors = array_filter($findings, fn (array $finding) => $finding['severity'] === 'error');

		return ['status' => $errors ? 'FAIL' : 'OK', 'note' => null, 'findings' => $findings];
	}

	private static function audit(int $studyId, Company $company, string $mode): array
	{
		NonBankingServiceProvider::bindStudyDates(Study::findOrFail($studyId));
		if ($mode === 'recalculate') {
			StudyRecalculation::run($studyId, $company);
		}
		$incomeStatement = $mode === 'stored' ? null : (new IncomeStatementController())->index($company, Study::findOrFail($studyId), true)['tableDataFormatted'];
		// the Cash In/Out page, with its ODA statement, then the balance sheet (CashInOutFlowController::view and the tests)
		$study = Study::findOrFail($studyId);
		$cashFlowVars = $study->getCashInOutFlowViewVars();
		$study->cashFlowForOdas($cashFlowVars['netCashBeforeWorking']);
		$cashFlow = $cashFlowVars['tableDataFormatted'];
		$balanceSheet = Study::findOrFail($studyId)->getBalanceSheetViewVars(true)['tableDataFormatted'];

		$study = Study::findOrFail($studyId);
		$months = array_keys(array_slice($study->getStudyDates(), 0, $study->getViewStudyEndDateAsIndex() + 1));
		$yearWithItsMonths = $study->getYearIndexWithItsMonths();
		$cashflowReport = $study->cashflowStatementReport;
		$stored = [
			'cashflow' => self::attributes($cashflowReport) + ['profit_distribution_payments' => $cashflowReport->getProfitDistribution('payments')],
			'income' => self::attributes($study->incomeStatementReport),
		];

		$findings = array_merge(
			StatementChecks::balanceSheet($balanceSheet, $months),
			StatementChecks::netCash($cashFlow, $stored['cashflow'], $months),
			StatementChecks::cashLines($cashFlow, $stored, $months),
			StatementChecks::odaStatement($stored['cashflow'], $months),
			StatementChecks::cashChain($stored['cashflow'], $months),
			StatementChecks::yearTotals('cash flow', $cashFlow, $yearWithItsMonths),
			StatementChecks::yearTotals('balance sheet', $balanceSheet, $yearWithItsMonths),
		);
		if ($incomeStatement !== null) {
			$findings = array_merge(
				$findings,
				StatementChecks::incomeLines($incomeStatement, $stored, $months),
				StatementChecks::taxBase($incomeStatement, $stored['income'], $months),
				StatementChecks::yearTotals('income statement', $incomeStatement, $yearWithItsMonths),
			);
		}

		return $findings;
	}

	/** every column as the statements read it: through the model, so with its array casts */
	private static function attributes(Model $row): array
	{
		$attributes = [];
		foreach (array_keys($row->getAttributes()) as $column) {
			$attributes[$column] = $row->getAttribute($column);
		}

		return $attributes;
	}
}
