<?php

namespace Tests\Feature\Reports;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * The consolidated cash flow Excel names each period the way the table on
 * screen does.
 *
 * The workbook is built in the browser from the JSON the page carries
 * (#ccf-export-json). Its column titles came from weekLabels, which held
 * the week number only, so a report running into a new year had two
 * columns called "1" and no way to tell 2026 from 2027.
 */
class ConsolidatedExportLabelsTest extends SecurityTestCase
{
	private function exportJson(string $interval): array
	{
		$company = $this->makeCompany('Consolidated');
		DB::table('companies')->where('id', $company->id)->update(['main_functional_currency' => 'EGP']);
		$user = $this->makeUser(User::USER, [$company->fresh()]);

		$html = $this->actAs($user)->get(route('reports.consolidated-cash-flow.result', [
			'company' => $company->id,
			'start_date' => now()->subDays(7)->format('Y-m-d'),
			'end_date' => now()->addMonths(3)->format('Y-m-d'),
			'report_interval' => $interval,
		]))->assertOk()->getContent();

		preg_match('#<script type="application/json" id="ccf-export-json">(.*?)</script>#s', (string) $html, $m);
		$this->assertNotEmpty($m, 'the page carries the export JSON');

		return json_decode($m[1], true, 512, JSON_THROW_ON_ERROR);
	}

	public function test_a_week_carries_its_year_and_dates_like_the_screen(): void
	{
		$this->travelTo(\Carbon\Carbon::parse('2026-12-15 10:00:00'));
		$payload = $this->exportJson('weekly');

		$labels = array_map(fn ($key) => $payload['weekLabels'][$key] ?? $key, $payload['weekKeys']);

		$this->assertMatchesRegularExpression('/^Week \d+ \[2026\] \(.+ – .+\)$/', $labels[0]);
		$this->assertContains(1, array_map(fn ($l) => preg_match('/^Week 1 \[2027\] \(.+ – .+\)$/', $l), $labels));
		$this->assertSame(count($labels), count(array_unique($labels)), 'no two columns share a name');
	}

	public function test_a_month_carries_its_year_like_the_screen(): void
	{
		$this->travelTo(\Carbon\Carbon::parse('2026-12-15 10:00:00'));
		$payload = $this->exportJson('monthly');

		$labels = array_map(fn ($key) => $payload['weekLabels'][$key] ?? $key, $payload['weekKeys']);

		$this->assertSame('12-2026', $labels[0]);
		$this->assertContains('01-2027', $labels);
	}
}
