<?php

namespace Tests\Feature\Reports;

use App\Models\CustomerInvoice;
use App\Models\User;
use Tests\Feature\Security\SecurityTestCase;

/**
 * Reports that build a model class from the URL or from the posted form.
 *
 * The aging routes took any {modelType} and the effectiveness result took
 * any posted model_type, then ran `new App\Models\<value>`: a wrong value
 * ended on an error page instead of a 404. The effectiveness result also
 * looped over the posted clients without checking they were sent.
 */
class ReportInputGuardsTest extends SecurityTestCase
{
	private function user()
	{
		$company = $this->makeCompany('Reports');

		return [$this->makeUser(User::USER, [$company]), $company];
	}

	private function effectivenessFilters(array $overrides = []): array
	{
		return array_merge([
			'start_date' => '2026-01-01',
			'end_date' => '2026-06-30',
			'report_type' => 'whole_interval',
			'currency' => 'EGP',
			'model_type' => 'CustomerInvoice',
			'clients' => ['Nobody Yet'],
		], $overrides);
	}

	public function test_the_aging_pages_open_only_for_customer_or_supplier_invoices(): void
	{
		[$user, $company] = $this->user();

		$this->actAs($user)->get(route('view.aging.analysis', ['company' => $company->id, 'modelType' => 'CustomerInvoice']))->assertOk();

		$this->actAs($user)->get("/en/{$company->id}/aging-analysis/User")->assertNotFound();
		$this->actAs($user)->post("/en/{$company->id}/aging-analysis/User", [])->assertNotFound();
		$this->actAs($user)->get("/en/{$company->id}/get-customers-from-currencies/User")->assertNotFound();
	}

	public function test_the_collection_effectiveness_route_always_builds_the_collection_report(): void
	{
		[$user, $company] = $this->user();
		\Illuminate\Support\Facades\DB::table('partners')->insert(['company_id' => $company->id, 'name' => 'Nile Trading', 'is_customer' => 1, 'is_supplier' => 0]);
		$url = route('result.collections.effectiveness.index', ['company' => $company->id]);

		foreach (['CustomerInvoice', 'SupplierInvoice', 'User'] as $postedType) {
			$response = $this->actAs($user)->post($url, $this->effectivenessFilters(['model_type' => $postedType, 'clients' => ['Nile Trading']]));

			$response->assertOk();
			$this->assertSame((new CustomerInvoice)->getEffectivenessText(), $response->viewData('reportName'), "posted {$postedType}");
		}
	}

	public function test_an_effectiveness_report_without_clients_goes_back_with_a_message(): void
	{
		[$user, $company] = $this->user();
		$form = route('view.collections.effectiveness.index', ['company' => $company->id]);

		$this->actAs($user)
			->from($form)
			->post(route('result.collections.effectiveness.index', ['company' => $company->id]), $this->effectivenessFilters(['clients' => null]))
			->assertRedirect($form)
			->assertSessionHas('fail');
	}
}
