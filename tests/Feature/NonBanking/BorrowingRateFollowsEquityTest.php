<?php

namespace Tests\Feature\NonBanking;

use App\Models\NonBankingService\Study;

/**
 * * صفحتين Microfinance Loans و Consumer Finance فيهم جدولين تمويل (قرض MTL وسحب على المكشوف ODA). نسبة القرض في كل جدول
 * * = 100 - نسبة التمويل الذاتي بتاعته هو. الصفحة كانت بتبعت نسبة جدول للتاني ، أو 100 من غير ما تتغير ، وبيها بيتحسب السحب.
 */
class BorrowingRateFollowsEquityTest extends NonBankingTestCase
{
	use SavesRevenuePages;

	private function url(Study $study, string $path): string
	{
		return preg_replace('#/revenue-streams-breakdown/[^/]+$#', '/'.$path, $this->pageUrl($study, 'leasing'));
	}

	private function assertWithdrawals(Study $study, string $stream, float $expected): void
	{
		$rates = $this->nb()->table('ecl_and_new_portfolio_funding_rates')->where('study_id', $study->id)->where('revenue_stream_type', $stream)->first();
		$this->assertEquals(60, json_decode($rates->new_loans_funding_rates, true)['by-mtls'][10], 'MTL');
		$this->assertEquals(100, json_decode($rates->new_loans_funding_rates, true)['by-odas'][10], 'ODA');
		$withdrawals = json_decode($this->nb()->table('cashflow_statement_reports')->where('study_id', $study->id)->value($stream.'_oda_withdrawals'), true);
		$this->assertEquals($expected, $withdrawals[10]);
	}

	private function rates(float $sentOdaRate): array
	{
		$all = fn (float $rate) => array_fill(0, 12, $rate);

		return [
			'admin_fees_rates' => $all(0), 'ecl_rates' => $all(0),
			'equity_funding_rates' => ['by-mtls' => $all(40), 'by-odas' => $all(0)],
			'new_loans_funding_rates' => ['by-mtls' => $all(60), 'by-odas' => $all($sentOdaRate)],
		];
	}

	public function test_microfinance_loans(): void
	{
		$study = $this->signedInStudy();
		$this->nb()->table('microfinance_product_sales_projects')->where('study_id', $study->id)->orderBy('id')->limit(1)
			->update(['funded_by' => 'by-odas', 'monthly_loan_amounts' => json_encode([8 => 0, 9 => 0, 10 => 1000000, 11 => 0])]);
		$this->nb()->table('microfinance_product_sales_projects')->where('study_id', $study->id)->where('funded_by', 'by-odas')->whereRaw('id > (select * from (select min(id) from microfinance_product_sales_projects where study_id = ?) first)', [$study->id])
			->update(['funded_by' => 'by-mtls']);

		$this->post($this->url($study, 'microfinance/loans'), $this->rates(60), ['Accept' => 'application/json'])->assertOk();

		$this->assertWithdrawals($study, 'microfinance', 1000000);
	}

	public function test_consumer_finance(): void
	{
		$study = $this->signedInStudy();
		$product = fn (string $title) => $this->nb()->table('consumerfinance_products')->insertGetId(['title' => $title, 'is_active' => 1, 'company_id' => $study->company_id]);
		$row = fn (string $title, string $fundedBy) => ['id' => 0, 'consumerfinance_product_id' => $product($title), 'company_id' => $study->company_id, 'study_id' => $study->id, 'tenor' => 12, 'avg_amount' => 1000,
			'funded_by' => $fundedBy, 'flat_rates' => array_fill(0, 12, 20), 'increase_rates' => [0], 'loan_amounts' => [10 => 1000000] + array_fill(0, 12, 0)];

		$this->post($this->url($study, 'consumer-finance'), ['consumerfinanceProductSalesProjects' => [$row('Mobile', 'by-odas'), $row('Car', 'by-mtls')]] + $this->rates(60), ['Accept' => 'application/json'])->assertOk();

		$this->assertWithdrawals($study, 'consumer-finance', 1000000);
	}
}
