<?php

namespace Tests\Feature\LetterOfGuarantee;

use App\Http\Controllers\LetterOfGuaranteeIssuanceRenewalDateController;
use App\Http\Requests\StoreLgRenewalDateRequest;
use App\Models\LetterOfGuaranteeIssuance;
use App\Models\LgRenewalDateHistory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Renewing an LG from a page opened before another tab renewed it sent the same renewal again: a
 * second history row, the renewal fee taken from the account twice and a second set of commission
 * rows. The page posts the expiry date it showed, so the check has to read the LG itself.
 */
class LgRenewalTwiceTest extends LgCommissionTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DB::table('companies')->where('id', $this->company->id)->update(['odoo_db_url' => null, 'odoo_db_name' => null]);
        $this->company->refresh();
    }

    private function expiredLg(): LetterOfGuaranteeIssuance
    {
        $lg = $this->makeLg([
            'issuance_date' => now()->subMonths(14)->format('Y-m-d'),
            'renewal_date' => now()->subMonths(2)->format('Y-m-d'),
        ]);
        $this->storeCommissionRows($lg);

        return $lg;
    }

    /** The page sends the expiry date it showed when it was opened. */
    private function renew(LetterOfGuaranteeIssuance $lg, int $monthsFromNow, string $expiryShownOnThePage)
    {
        return $this->from('/')->post(route('store.letter.of.issuance.renewal.date', [
            'company' => $this->company->id,
            'letterOfGuaranteeIssuance' => $lg->id,
        ]), [
            'renewal_date' => now()->addMonths($monthsFromNow)->format('m/d/Y'),
            'fees_amount' => '500',
            'expiry_date' => $expiryShownOnThePage,
        ]);
    }

    private function renewals(LetterOfGuaranteeIssuance $lg): int
    {
        return LgRenewalDateHistory::where('letter_of_guarantee_issuance_id', $lg->id)->where('fees_amount', '>', 0)->count();
    }

    private function renewalFees(LetterOfGuaranteeIssuance $lg): float
    {
        return (float) DB::table('current_account_bank_statements')
            ->where('letter_of_guarantee_issuance_id', $lg->id)
            ->where('comment_en', 'like', 'Renewal Fees%')
            ->sum('credit');
    }

    public function test_the_same_renewal_from_an_old_page_is_refused_and_the_fee_is_taken_once(): void
    {
        $lg = $this->expiredLg();
        $expiryOnThePage = $lg->renewal_date;

        $this->renew($lg, 10, $expiryOnThePage)->assertSessionHasNoErrors();
        $commissionRows = $this->commissionRows($lg)->count();
        $second = $this->renew($lg, 10, $expiryOnThePage);

        $this->assertSame(1, $this->renewals($lg));
        $this->assertEqualsWithDelta(500, $this->renewalFees($lg), 0.001);
        $this->assertSame($commissionRows, $this->commissionRows($lg)->count());
        $second->assertSessionHas('fail', __('This letter of guarantee is already renewed to this date or a later one.'));
    }

    public function test_the_same_renewal_from_an_lg_read_before_the_first_one_is_refused(): void
    {
        $lg = $this->expiredLg();
        $readBefore = LetterOfGuaranteeIssuance::with('renewalDateHistories')->findOrFail($lg->id);
        $payload = [
            'renewal_date' => now()->addMonths(10)->format('m/d/Y'),
            'fees_amount' => '500',
            'expiry_date' => $lg->renewal_date,
        ];

        $this->from('/')->post(route('store.letter.of.issuance.renewal.date', [
            'company' => $this->company->id,
            'letterOfGuaranteeIssuance' => $lg->id,
        ]), $payload)->assertSessionHasNoErrors();

        $request = Request::create('/en/'.$this->company->id.'/letter-of-guarantee', 'POST', $payload);
        $request->setLaravelSession($this->app['session.store']);
        $request->setUserResolver(fn () => $this->user);
        $this->app->instance('request', $request);
        $second = app(LetterOfGuaranteeIssuanceRenewalDateController::class)->store(StoreLgRenewalDateRequest::createFrom($request), $this->company, $readBefore);

        $this->assertSame(1, $this->renewals($lg));
        $this->assertEqualsWithDelta(500, $this->renewalFees($lg), 0.001);
        $this->assertSame(__('This letter of guarantee is already renewed to this date or a later one.'), $second->getSession()->get('fail'));
    }

    public function test_a_renewal_to_an_earlier_date_from_an_old_page_is_refused(): void
    {
        $lg = $this->expiredLg();
        $expiryOnThePage = $lg->renewal_date;

        $this->renew($lg, 10, $expiryOnThePage)->assertSessionHasNoErrors();
        $this->renew($lg, 6, $expiryOnThePage)->assertSessionHas('fail');

        $this->assertSame(1, $this->renewals($lg));
        $this->assertSame(now()->addMonths(10)->format('Y-m-d'), $lg->fresh()->getRenewalDate());
    }

    public function test_a_later_renewal_from_the_refreshed_page_still_works(): void
    {
        $lg = $this->expiredLg();

        $this->renew($lg, 10, $lg->renewal_date)->assertSessionHasNoErrors();
        $this->renew($lg, 22, $lg->fresh()->renewal_date)->assertSessionHasNoErrors()->assertSessionMissing('fail');

        $this->assertSame(2, $this->renewals($lg));
        $this->assertEqualsWithDelta(1000, $this->renewalFees($lg), 0.001);
    }
}
