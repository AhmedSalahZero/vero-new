<?php

namespace Tests\Feature\NonBanking;

use App\Models\NonBankingService\Study;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/**
 * * بيفتح صفحات الإيرادات ويحفظها زي المتصفح بالظبط: البيانات بتيجي من الـ fetch-old-data ، وبترجع كلها مع الزرار
 * * اللي اتداس. مبلغ كل بند في Ijara و Reverse Factoring بتحسبه الصفحة: النسبة × الـ projection.
 */
trait SavesRevenuePages
{
	protected const PAGES = [
		'leasing' => [
			'route' => 'leasing.revenue.stream.breakdown', 'fetch' => 'leasing-fetch-old-data', 'type' => Study::LEASING,
			'table' => 'leasing_revenue_stream_breakdowns',
		],
		'ijara' => [
			'route' => 'ijara.mortgage.revenue.stream.breakdown', 'fetch' => 'ijara-mortgage-fetch-old-data', 'type' => Study::IJARA,
			'table' => 'ijara_mortgage_breakdowns', 'rows' => 'ijaraMortgageBreakdowns',
			'projection' => 'ijaraMortgageRevenueProjectionByCategory', 'column' => 'ijara_mortgage_transactions_projections',
		],
		'reverse factoring' => [
			'route' => 'reverse.factoring.revenue.stream.breakdown', 'fetch' => 'reverse-factoring-fetch-old-data', 'type' => Study::REVERSE_FACTORING,
			'table' => 'reverse_factoring_breakdowns', 'rows' => 'reverseFactoringBreakdowns',
			'projection' => 'reverseFactoringRevenueProjectionByCategory', 'column' => 'reverse_factoring_transactions_projections',
		],
		'direct factoring' => [
			'route' => 'direct.factoring.revenue.stream.breakdown', 'fetch' => 'direct-factoring-fetch-old-data', 'type' => Study::DIRECT_FACTORING,
			'table' => 'direct_factoring_breakdowns', 'rows' => 'directFactoringBreakdowns',
			'projection' => 'directFactoringRevenueProjectionByCategory', 'column' => 'direct_factoring_transactions_projections',
		],
		'portfolio mortgage' => [
			'route' => 'portfolio.mortgage.revenue.stream.breakdown', 'fetch' => 'portfolio-mortgage-fetch-old-data', 'type' => Study::PORTFOLIO_MORTGAGE,
			'table' => 'portfolio_mortgage_revenue_projection_by_categories',
		],
	];

	protected function nb()
	{
		return DB::connection(NON_BANKING_SERVICE_CONNECTION_NAME);
	}

	protected function signedInStudy(string $fixture = 'study_140'): Study
	{
		$study = $this->loadStudyFixture($fixture);
		$this->actAs($this->makeUser(User::SUPER_ADMIN, [$this->companyOf($study)]));

		return $study;
	}

	protected function pageUrl(Study $study, string $page, string $action = 'create'): string
	{
		return route($action.'.'.self::PAGES[$page]['route'], ['company' => $study->company_id, 'study' => $study->id]);
	}

	protected function openPage(Study $study, string $page): array
	{
		$url = preg_replace('#/revenue-streams-breakdown/[^/]+$#', '/'.self::PAGES[$page]['fetch'], $this->pageUrl($study, $page));

		return $this->getJson($url)->assertOk()->json('model');
	}

	protected function savePage(Study $study, string $page, array $model, string $button = 'save'): TestResponse
	{
		if (isset(self::PAGES[$page]['projection'])) {
			['rows' => $rows, 'projection' => $projection, 'column' => $column] = self::PAGES[$page];
			foreach ($model[$rows] as $index => $row) {
				foreach ($model[$projection][$column] ?? [] as $month => $amount) {
					$model[$rows][$index]['loan_amounts'][$month] = ($row['percentage_payload'][$month] ?? 0) / 100 * $amount;
				}
			}
		}

		return $this->postJson($this->pageUrl($study, $page, 'store'), ['submit_button' => $button] + $model);
	}

	protected function storedRows(Study $study, string $page): Collection
	{
		return $this->nb()->table(self::PAGES[$page]['table'])->where('study_id', $study->id)->orderBy('id')->get();
	}

	/** every loan, contract, rate and result the page's save writes, to compare before and after */
	protected function savedState(Study $study, string $page): array
	{
		$type = self::PAGES[$page]['type'];

		return [
			'rows' => $this->storedRows($study, $page)->toArray(),
			'loans' => $this->nb()->table('loan_schedule_payments')->where('study_id', $study->id)->where('revenue_stream_type', $type)->orderBy('id')->get()->toArray(),
			'contracts' => $this->nb()->table('revenue_contracts')->where('study_id', $study->id)->where('revenue_type', $type)->orderBy('id')->get()->toArray(),
			'rates' => $this->nb()->table('ecl_and_new_portfolio_funding_rates')->where('study_id', $study->id)->where('revenue_stream_type', $type)->get()->toArray(),
			'income' => $this->nb()->table('income_statement_reports')->where('study_id', $study->id)->get()->toArray(),
			'projection' => isset(self::PAGES[$page]['projection']) ? Study::find($study->id)->{self::PAGES[$page]['projection']}?->toArray() : null,
		];
	}
}
