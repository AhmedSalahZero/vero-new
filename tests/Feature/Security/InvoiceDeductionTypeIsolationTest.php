<?php

namespace Tests\Feature\Security;

use App\Models\Company;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Customer and supplier invoices count their ids apart, so a customer invoice and a supplier
 * invoice can have the same id, in one company or in two. invoice_deductions keeps the
 * deductions of both, told apart by invoice_type. Saving the deductions of one invoice replaces
 * its own rows only and leaves the other invoice's deductions alone.
 */
class InvoiceDeductionTypeIsolationTest extends SecurityTestCase
{
	public function test_saving_a_supplier_invoice_keeps_the_deductions_of_another_companys_customer_invoice(): void
	{
		$this->checkSavingTheSupplierInvoiceKeepsTheCustomerDeductions($this->makeCompany('Deductions A'), $this->makeCompany('Deductions B'));
	}

	public function test_saving_a_supplier_invoice_keeps_the_deductions_of_a_customer_invoice_of_the_same_company(): void
	{
		$company = $this->makeCompany('Deductions');

		$this->checkSavingTheSupplierInvoiceKeepsTheCustomerDeductions($company, $company);
	}

	private function checkSavingTheSupplierInvoiceKeepsTheCustomerDeductions(Company $customerCompany, Company $supplierCompany): void
	{
		$sharedId = max((int) DB::table('customer_invoices')->max('id'), (int) DB::table('supplier_invoices')->max('id')) + 1;

		$customerId = DB::table('partners')->insertGetId(['company_id' => $customerCompany->id, 'name' => 'Customer']);
		DB::table('customer_invoices')->insert([
			'id' => $sharedId, 'company_id' => $customerCompany->id, 'customer_id' => $customerId, 'currency' => 'EGP',
			'invoice_amount' => 10000, 'net_invoice_amount' => 10000, 'invoice_date' => '2024-01-01',
		]);
		$this->deduct($customerCompany, 'CustomerInvoice', $sharedId, $this->deductionType($customerCompany, 'Retention'), 500);
		$customerBefore = DB::table('customer_invoices')->where('id', $sharedId)->first(['total_deductions', 'net_balance']);
		$this->assertEqualsWithDelta(500, (float) $customerBefore->total_deductions, 0.01);

		$supplierId = DB::table('partners')->insertGetId(['company_id' => $supplierCompany->id, 'name' => 'Supplier']);
		DB::table('supplier_invoices')->insert([
			'id' => $sharedId, 'company_id' => $supplierCompany->id, 'supplier_id' => $supplierId, 'currency' => 'EGP',
			'invoice_amount' => 5000, 'net_invoice_amount' => 5000, 'invoice_date' => '2024-01-01',
		]);
		$penalty = $this->deductionType($supplierCompany, 'Late Delivery Penalty');
		$this->deduct($supplierCompany, 'SupplierInvoice', $sharedId, $penalty, 100);

		$user = $this->makeUser(User::COMPANY_ADMIN, [$supplierCompany]);
		$this->actAs($user)->patchJson(route('update.invoice.deductions', [
			'company' => $supplierCompany->id, 'modelId' => $sharedId, 'modelType' => 'SupplierInvoice',
		]), ['deductions' => [['deduction_id' => $penalty, 'date' => '2024-01-10', 'amount' => 200]]])
			->assertOk()->assertJson(['reloadCurrentPage' => true]);

		$this->assertSame([200.0], $this->amountsOf('SupplierInvoice', $sharedId), 'the supplier invoice keeps only the new deduction: the old 100 is replaced');
		$this->assertSame([500.0], $this->amountsOf('CustomerInvoice', $sharedId), 'the customer invoice with the same id keeps its deduction');
		$customerAfter = DB::table('customer_invoices')->where('id', $sharedId)->first(['total_deductions', 'net_balance']);
		$this->assertEquals($customerBefore, $customerAfter, 'the customer invoice totals and balance stay as they were');
	}

	private function deductionType(Company $company, string $name): int
	{
		return DB::table('deductions')->insertGetId(['company_id' => $company->id, 'name' => $name, 'created_at' => now(), 'updated_at' => now()]);
	}

	private function deduct(Company $company, string $invoiceType, int $invoiceId, int $deductionId, float $amount): void
	{
		DB::table('invoice_deductions')->insert([
			'company_id' => $company->id, 'invoice_type' => $invoiceType, 'invoice_id' => $invoiceId, 'deduction_id' => $deductionId,
			'amount' => $amount, 'date' => '2024-01-05', 'created_at' => now(), 'updated_at' => now(),
		]);
	}

	/** @return list<float> */
	private function amountsOf(string $invoiceType, int $invoiceId): array
	{
		return DB::table('invoice_deductions')->where('invoice_type', $invoiceType)->where('invoice_id', $invoiceId)
			->orderBy('id')->pluck('amount')->map(fn ($amount) => (float) $amount)->all();
	}
}
