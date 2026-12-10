<?php

namespace Tests\Feature\LetterOfCredit;

use App\Http\Controllers\LetterOfCreditIssuanceController;
use App\Http\Requests\StoreNewSettlementWithLcIssuanceRequest;
use App\Models\LetterOfCreditIssuance;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\LetterOfGuarantee\LgCommissionTestCase;

/**
 * LC buttons that reach the server twice (two tabs, a page left open): "Back To Running" on an LC
 * that is already running, and "Mark As Paid" from a page read before the first payment.
 *
 * Built on the LG test base only for its company, bank, current account, partner and user.
 */
class LcStatusTwiceTest extends LgCommissionTestCase
{
    private const CASH_COVER = LetterOfCreditIssuance::HUNDRED_PERCENTAGE_CASH_COVER;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-10 10:00:00');
        DB::table('companies')->where('id', $this->company->id)->update(['odoo_db_url' => null, 'odoo_db_name' => null]);
        $this->company->refresh();
        DB::table('current_account_bank_statements')->insert([
            'financial_institution_account_id' => $this->account->id,
            'company_id' => $this->company->id,
            'date' => '2026-11-01',
            'full_date' => '2026-11-01 00:00:00',
            'is_beginning_balance' => 1,
            'beginning_balance' => 0,
            'debit' => 500000,
            'end_balance' => 500000,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_back_to_running_on_a_running_lc_is_refused(): void
    {
        $lc = $this->cashCoveredLc();
        $this->markAsPaid($lc)->assertSessionHas('success');

        $this->backToRunning($lc)->assertSessionHas('success');
        $second = $this->backToRunning($lc);

        $this->assertSame(LetterOfCreditIssuance::RUNNING, $lc->fresh()->status);
        $second->assertSessionHas('fail', __('This letter of credit is already running.'));
    }

    public function test_back_to_running_from_a_page_read_while_paid_is_refused_once_it_is_running(): void
    {
        $lc = $this->cashCoveredLc();
        $this->markAsPaid($lc)->assertSessionHas('success');
        $readWhilePaid = LetterOfCreditIssuance::with(['letterOfCreditStatements', 'letterOfCreditCashCoverStatements'])->findOrFail($lc->id);
        $this->backToRunning($lc)->assertSessionHas('success');

        $second = $this->callController(function (Request $request) use ($readWhilePaid) {
            return app(LetterOfCreditIssuanceController::class)->backToRunningStatus($this->company, $request, $readWhilePaid, self::CASH_COVER);
        }, ['lc_type' => 'sight-lc']);

        $this->assertSame(LetterOfCreditIssuance::RUNNING, $lc->fresh()->status);
        $this->assertSame(__('This letter of credit is already running.'), $second->getSession()->get('fail'));
    }

    public function test_mark_as_paid_from_a_page_read_before_the_first_payment_leaves_one_payment(): void
    {
        $lc = $this->cashCoveredLc();
        $readBefore = LetterOfCreditIssuance::with(['letterOfCreditStatements', 'letterOfCreditCashCoverStatements', 'lcOverdraftBankStatements', 'settlements'])->findOrFail($lc->id);
        $invoiceId = $this->supplierInvoice();

        $this->markAsPaid($lc, $invoiceId)->assertSessionHas('success');
        $this->callController(function (Request $request) use ($readBefore) {
            return app(LetterOfCreditIssuanceController::class)->markAsPaid($this->company, StoreNewSettlementWithLcIssuanceRequest::createFrom($request), $readBefore, self::CASH_COVER);
        }, $this->paidPayload($invoiceId));

        $this->assertSame(1, $this->paidRows($lc));
        $this->assertSame(1, DB::table('letter_of_credit_cash_cover_statements')->where('letter_of_credit_issuance_id', $lc->id)->where('type', LetterOfCreditIssuance::FOR_PAID)->count());
    }

    public function test_paying_an_lc_again_still_replaces_the_first_payment(): void
    {
        $lc = $this->cashCoveredLc();

        $this->markAsPaid($lc)->assertSessionHas('success');
        $this->markAsPaid($lc)->assertSessionHas('success');

        $this->assertSame(1, $this->paidRows($lc));
    }

    private function paidRows(LetterOfCreditIssuance $lc): int
    {
        return DB::table('letter_of_credit_statements')->where('letter_of_credit_issuance_id', $lc->id)->where('type', LetterOfCreditIssuance::FOR_PAID)->count();
    }

    private function cashCoveredLc(): LetterOfCreditIssuance
    {
        $id = (int) DB::table('letter_of_credit_issuances')->insertGetId([
            'company_id' => $this->company->id,
            'financial_institution_id' => $this->bankId,
            'partner_id' => $this->partnerId,
            'source' => self::CASH_COVER,
            'lc_type' => 'sight-lc',
            'lc_code' => 'LC-'.uniqid(),
            'transaction_name' => 'LC Twice',
            'category_name' => 'new-issuance',
            'status' => LetterOfCreditIssuance::RUNNING,
            'lc_amount' => 100000,
            'lc_currency' => 'EGP',
            'cash_cover_rate' => 100,
            'cash_cover_amount' => 100000,
            'lc_cash_cover_currency' => 'EGP',
            'cash_cover_deducted_from_account_type' => 27,
            'cash_cover_deducted_from_account_id' => $this->account->id,
            'lc_fees_and_commission_account_id' => $this->account->id,
            'issuance_date' => '2026-11-01',
            'transaction_date' => '2026-11-01',
            'due_date' => '2027-01-30',
            'financed_by_bank_or_self' => 'self',
        ]);

        return LetterOfCreditIssuance::findOrFail($id);
    }

    private function supplierInvoice(): int
    {
        return (int) DB::table('supplier_invoices')->insertGetId([
            'company_id' => $this->company->id,
            'supplier_id' => $this->partnerId,
            'invoice_number' => 'SI-'.uniqid(),
            'invoice_date' => '2026-11-01',
            'invoice_due_date' => '2026-12-01',
            'currency' => 'EGP',
            'invoice_amount' => 100000,
            'net_invoice_amount' => 100000,
            'exchange_rate' => 1,
        ]);
    }

    private function markAsPaid(LetterOfCreditIssuance $lc, ?int $invoiceId = null): TestResponse
    {
        $invoiceId ??= $this->supplierInvoice();

        return $this->from('/')->post(route('make.letter.of.credit.issuance.as.paid', [
            'company' => $this->company->id, 'letterOfCreditIssuance' => $lc->id, 'source' => self::CASH_COVER,
        ]), $this->paidPayload($invoiceId));
    }

    private function paidPayload(int $invoiceId): array
    {
        return [
            'supplier_invoice_id' => $invoiceId,
            'payment_date' => '2026-12-01',
            'lc_type' => 'sight-lc',
            'lc_remaining_amount' => 0,
        ];
    }

    private function backToRunning(LetterOfCreditIssuance $lc): TestResponse
    {
        return $this->from('/')->post(route('back.to.running.letter.of.credit.issuance', [
            'company' => $this->company->id, 'letterOfCreditIssuance' => $lc->id, 'source' => self::CASH_COVER,
        ]), ['lc_type' => 'sight-lc']);
    }

    private function callController(callable $call, array $data = [])
    {
        $request = Request::create('/en/'.$this->company->id.'/letter-of-credit', 'POST', $data);
        $request->setLaravelSession($this->app['session.store']);
        $request->setUserResolver(fn () => $this->user);
        $this->app->instance('request', $request);

        return $call($request);
    }
}
